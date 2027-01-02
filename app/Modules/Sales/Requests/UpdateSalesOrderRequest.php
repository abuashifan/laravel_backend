<?php

namespace App\Modules\Sales\Requests;

class UpdateSalesOrderRequest extends StoreSalesOrderRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['customer_id'] = ['sometimes', 'exists:tenant.contacts,id'];
        $rules['order_date'] = ['sometimes', 'date'];
        $rules['lines'] = ['sometimes', 'array', 'min:1'];
        $rules['lines.*.id'] = ['nullable', 'integer'];

        return $rules;
    }
}
