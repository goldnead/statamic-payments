<?php

namespace Goldnead\StatamicPayments\Http\Controllers\Cp;

use Goldnead\StatamicPayments\Http\Requests\RefundRequest;
use Goldnead\StatamicPayments\Http\Resources\Cp\PaymentDetail;
use Goldnead\StatamicPayments\Http\Resources\Cp\PaymentsCollection;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Brands;
use Goldnead\StatamicPayments\Support\PurchaseSubject;
use Goldnead\StatamicPayments\Support\RefundLines;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Statamic\Facades\Scope;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Http\Requests\FilteredRequest;
use Statamic\Query\Scopes\Filters\Concerns\QueriesFilters;
use Statamic\Statamic;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The payments screen in the Control Panel.
 *
 * The Inertia response carries no rows. The Listing fetches them itself, which
 * is what core's own listings do; sending them along as well would query the
 * same list twice on every page load.
 */
class PaymentsController extends CpController
{
    use QueriesFilters;

    /** The key filters are registered and looked up under. */
    public const SCOPE = 'statamic-payments-payments';

    public function index(FilteredRequest $request)
    {
        // The utility route already carries `can:access payments utility`.
        // This is the second lock, for the day someone points a route of their
        // own at this action.
        // Through the Gate, which is where `Utility::register` puts the
        // permission and what the route's `can:` middleware consults. Asking
        // the user object instead means asking whichever guard happens to be
        // the default, and on a site with its own guard that answers null.
        abort_unless(Gate::allows('access payments utility'), 403);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return $this->json($request);
        }

        // `composer require` puts this screen in the nav; `php artisan migrate`
        // puts the table in the database, and there is a gap between the two. A
        // query in that gap is an HTTP 500 on somebody's first five minutes
        // with the addon, so the screen asks first, says so in the log, and
        // renders its empty state with the missing piece named.
        $ready = Schema::hasTable((new Payment)->getTable());

        if (! $ready) {
            Log::warning('statamic-payments: the payments screen was opened before `php artisan migrate` ran; the `payments` table does not exist.');
        }

        return Inertia::render('statamic-payments::Payments/Index', [
            'listingUrl' => cp_route('utilities.payments'),
            'filters' => Scope::filters(self::SCOPE),
            'sortColumn' => 'created_at',
            // Newest first. On a payments screen the most recent order is the
            // one being asked about, and ascending would bury it on the last
            // page.
            'sortDirection' => 'desc',
            // Whether anything exists at all, which is a different question
            // from whether this search found anything. Driven off the filtered
            // result, a fruitless search claimed the webhook was misconfigured.
            //
            // The table is checked first. Between `composer require` and
            // `php artisan migrate` this screen is reachable from the nav, and
            // without the guard it answers 500 — an error page instead of the
            // one sentence that says what is missing.
            'hasAny' => $ready && Payment::query()->exists(),
            'ready' => $ready,
        ]);
    }

    /**
     * Eine Zahlung, ganz — mit Positionen, Käufer, Herkunft, Verknüpfungen und
     * dem Kommunikationsprotokoll.
     *
     * Dasselbe Recht wie das Listing: wer die Liste sehen darf, darf die Zeile
     * sehen. Auf einer Mehrmarken-Installation mit gesetzter Marke ist eine
     * fremde Zahlung eine 404, keine 403 — „gibt es nicht" verrät weniger als
     * „gibt es, aber nicht für dich".
     */
    public function show(string $payPayment)
    {
        abort_unless(Gate::allows('access payments utility'), 403);

        $payment = Payment::query()
            ->with(['items', 'parent', 'children', 'subscription', 'withdrawals'])
            ->whereKey((int) $payPayment)
            ->first();

        abort_if($payment === null, 404);
        abort_if($this->belongsToAnotherBrand($payment), 404);

        $refund = null;
        $requests = app(RefundRequests::class);
        if (Gate::allows('refund payments') && $requests->ownsPayment($payment) && $requests->enabled($payment)) {
            $refund = [
                'url' => cp_route('utilities.payments.refund', ['payPayment' => $payment->id]),
                'items' => app(RefundLines::class)->available($payment),
                'pending' => $requests->pending($payment),
                'preview' => session("payments.preview.$payment->id"),
            ];
        }

        return Inertia::render('statamic-payments::Payments/Show', [
            'refund' => $refund,
            'payment' => (new PaymentDetail($payment))->resolve(),
            'listingUrl' => cp_route('utilities.payments'),
        ]);
    }

    public function refund(RefundRequest $request, RefundRequests $requests, string $payPayment)
    {
        $payment = Payment::query()->findOrFail((int) $payPayment);
        abort_unless($requests->ownsPayment($payment), 404);
        $data = $request->validated();

        try {
            abort_unless($requests->enabled($payment) && ! $requests->pending($payment), 409);

            if (isset($data['token'])) {
                $requests->confirm($payment, $data['token']);

                return back()->with('success', __('statamic-payments::messages.refund_submitted'));
            }

            return back()->with("payments.preview.$payment->id", $requests->preview($payment, $data['lines']));
        } catch (HttpExceptionInterface $e) {
            if (! $request->header('X-Inertia') || ! in_array($e->getStatusCode(), [409, 422, 502], true)) {
                throw $e;
            }

            return back()->withErrors(['refund' => $e->getStatusCode() === 422
                ? __('statamic-payments::messages.refund_invalid')
                : __('statamic-payments::messages.refund_check')]);
        }
    }

    /**
     * Auf einer Mehrmarken-Installation mit gesetzter Marke: nur die eigene.
     *
     * Ohne gesetzte Marke gilt, was für das Listing gilt — alles. Eine Zahlung
     * **ohne** Marke (`brand_id` 0: vor der Mehrmarken-Umstellung geschrieben,
     * oder aus einem Webhook ohne Kontext) gehört keiner fremden Marke und
     * bleibt sichtbar; das Listing zeigt sie schließlich auch. Nur eine
     * Zahlung, die ausdrücklich einer anderen Marke gehört, gibt es hier nicht.
     */
    protected function belongsToAnotherBrand(Payment $payment): bool
    {
        if (! Brands::multiBrand()) {
            return false;
        }

        $reader = Brands::readerId();
        $owner = (int) $payment->brand_id;

        return $reader !== null && $owner !== Brands::NONE && $owner !== $reader;
    }

    protected function json(FilteredRequest $request)
    {
        $query = Payment::query();

        if ($search = $this->search($request)) {
            $this->applySearch($query, $search);
        }

        $activeFilterBadges = $this->queryFilters($query, $request->filters, ['scope' => self::SCOPE]);

        [$column, $direction] = $this->order($request);
        $query->orderBy($column, $direction);

        $payments = $query->paginate(Statamic::cpPerPage($request->get('perPage')));

        return (new PaymentsCollection($payments))
            ->columnPreferenceKey('statamic-payments.payments.columns')
            ->additional(['meta' => ['activeFilterBadges' => $activeFilterBadges]]);
    }

    protected function search(FilteredRequest $request): ?string
    {
        $term = trim((string) $request->get('search', $request->get('q', '')));

        return $term === '' ? null : $term;
    }

    /**
     * @param  Builder<Payment>  $query
     */
    protected function applySearch(Builder $query, string $term): void
    {
        // `%` and `_` are wildcards in LIKE; unescaped, a search for "50%"
        // matches everything and reads as a filter that does not work.
        //
        // The `ESCAPE` clause has to be spelled out: MySQL and Postgres treat a
        // backslash as an escape by default, **SQLite does not**. Raw SQL only
        // for that clause; the column names come from the list below and the
        // value stays bound.
        $escaped = addcslashes($term, '%_\\');

        $subjects = PurchaseSubject::matching($term);

        $query->where(function (Builder $q) use ($escaped, $subjects) {
            foreach (['email', 'name', 'product', 'provider_id'] as $column) {
                $q->orWhereRaw($column." LIKE ? ESCAPE '\\'", ['%'.$escaped.'%']);
            }

            // Für wen gekauft wurde: ein Team findet sich über seinen Namen,
            // auch wenn die Rechnung auf einen anderen lautet.
            foreach ($subjects as $type => $ids) {
                $q->orWhere(fn (Builder $s) => $s
                    ->where('meta->entitlement_subject->type', $type)
                    ->whereIn('meta->entitlement_subject->id', $ids));
            }
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function order(FilteredRequest $request): array
    {
        // A positive list, not a filter: `sort` arrives from the query string,
        // and passed through it would order by any column in the table.
        // `amount` is what the screen shows; `amount_cent` is what it sorts by,
        // because ordering a formatted string puts 9.00 above 19.00.
        $sortable = [
            'created_at' => 'created_at',
            'paid_at' => 'paid_at',
            'fulfilled_at' => 'fulfilled_at',
            'amount' => 'amount_cent',
            'status' => 'status',
            'product' => 'product',
            'email' => 'email',
        ];

        $requested = (string) $request->get('sort', 'created_at');
        $direction = strtolower((string) $request->get('order', 'desc')) === 'asc' ? 'asc' : 'desc';

        return [$sortable[$requested] ?? 'created_at', $direction];
    }
}
