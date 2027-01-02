<?php

namespace App\Modules\Purchase\Requests;

class UpdateGoodsReceiptRequest extends StoreGoodsReceiptRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['receipt_date'] = ['sometimes', 'date'];
        $rules['vendor_id'] = ['sometimes', 'integer'];
        $rules['lines'] = ['sometimes', 'array', 'min:1'];
        $rules['lines.*.id'] = ['nullable', 'integer'];

        return $rules;
    }
}
