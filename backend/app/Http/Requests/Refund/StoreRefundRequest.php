<?php

namespace App\Http\Requests\Refund;

use App\Support\Tenant;
use Illuminate\Foundation\Http\FormRequest;

class StoreRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        // A tenant database already belongs to one school — its invoices table has
        // no school_id column to scope the existence check by.
        $schoolId = $this->user()?->school_id;

        return [
            'invoice_id' => [
                'required', 'integer',
                Tenant::active() ? 'exists:invoices,id' : "exists:invoices,id,school_id,{$schoolId}",
            ],
            'amount_cents' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:255'],
            'method' => ['required', 'string', 'in:cash,mpesa,bank'],
        ];
    }
}
