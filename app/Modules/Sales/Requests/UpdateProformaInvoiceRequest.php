<?php

namespace App\Modules\Sales\Requests;

class UpdateProformaInvoiceRequest extends StoreProformaInvoiceRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['customer_id'] = ['sometimes', 'exists:tenant.contacts,id'];
        $rules['proforma_date'] = ['sometimes', 'date'];
        $rules['lines'] = ['sometimes', 'array', 'min:1'];
        $rules['lines.*.id'] = ['nullable', 'integer'];

        return $rules;
    }
}
