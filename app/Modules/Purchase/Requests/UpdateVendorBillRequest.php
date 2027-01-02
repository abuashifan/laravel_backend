<?php

namespace App\Modules\Purchase\Requests;

class UpdateVendorBillRequest extends StoreVendorBillRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['vendor_id'] = ['sometimes', 'exists:tenant.contacts,id'];
        $rules['bill_date'] = ['sometimes', 'date'];
        $rules['lines'] = ['sometimes', 'array', 'min:1'];
        $rules['lines.*.id'] = ['nullable', 'integer'];

        return $rules;
    }
}
