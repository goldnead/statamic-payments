<?php

namespace Goldnead\StatamicPayments\Contracts;

use Goldnead\StatamicPayments\Support\ProviderUnavailable;

/** A provider that can end a hosted checkout before it lapses by itself. */
interface ClosesCheckout
{
    /**
     * Ask the provider to take no money for this payment any more.
     *
     * Returns nothing on purpose. A refusal can mean "already paid", "already
     * over" or "not with this payment method", and only
     * {@see PaymentGateway::fetch()} says which.
     *
     * @throws ProviderUnavailable when the provider could not be asked
     */
    public function closeCheckout(string $providerId): void;
}
