<?php

namespace Goldnead\StatamicPayments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class RefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('access payments utility') && Gate::allows('refund payments');
    }

    public function rules(): array
    {
        if ($this->has('token')) {
            return ['token' => ['required', 'uuid'], 'confirmed' => ['required', 'accepted']];
        }

        return [
            'confirmed' => ['prohibited'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*' => ['required', 'array:payment_item_id,quantity'],
            'lines.*.payment_item_id' => ['required', 'integer', 'distinct', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
        ];
    }
}
