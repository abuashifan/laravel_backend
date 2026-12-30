<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu bukti potong PPh, yang kita buat (made) atau yang dibuat pelanggan (received). */
class TaxWithholding extends Model
{
    public const MADE = 'made';

    public const RECEIVED = 'received';

    protected $connection = 'tenant';

    protected $table = 'tax_withholdings';

    protected $fillable = [
        'direction', 'tax_type', 'rule_code', 'rule_name', 'contact_id', 'contact_name', 'contact_tax_number',
        'withheld_on', 'period', 'base_amount', 'rate', 'tax_amount', 'source_type', 'source_id', 'source_number',
        'sales_invoice_id', 'description', 'proof_number', 'proof_date', 'status', 'tax_object_code',
    ];

    protected $casts = [
        'withheld_on' => 'date:Y-m-d', 'proof_date' => 'date:Y-m-d', 'base_amount' => 'float', 'rate' => 'float',
        'tax_amount' => 'float', 'contact_id' => 'integer', 'source_id' => 'integer', 'sales_invoice_id' => 'integer',
    ];
}
