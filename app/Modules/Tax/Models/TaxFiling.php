<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** SPT yang sudah dilaporkan pengguna di Coretax, dicatat di sini supaya tenggatnya tidak diingatkan lagi. */
class TaxFiling extends Model
{
    public const UNIFIED = 'spt_unifikasi';

    public const PAYROLL = 'spt_21';

    public const VAT = 'ppn';

    public const ANNUAL = 'spt_tahunan';

    public const KINDS = [self::UNIFIED, self::PAYROLL, self::VAT, self::ANNUAL];

    protected $connection = 'tenant';

    protected $table = 'tax_filings';

    protected $fillable = ['kind', 'period', 'filed_on', 'receipt_number', 'note', 'amount', 'created_by'];

    protected $casts = ['filed_on' => 'date:Y-m-d', 'amount' => 'float'];
}
