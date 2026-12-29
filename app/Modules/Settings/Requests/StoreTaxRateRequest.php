<?php

namespace App\Modules\Settings\Requests;

class StoreTaxRateRequest extends StoreTaxRequest
{
    public function rules(): array
    {
        return array_intersect_key(parent::rules(), array_flip(['rate', 'effective_from']));
    }
}
