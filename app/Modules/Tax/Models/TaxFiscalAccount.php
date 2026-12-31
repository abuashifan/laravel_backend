<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Perlakuan pajak satu akun laba rugi: kode koreksi fiskalnya dan bagian yang dikoreksi. */
class TaxFiscalAccount extends Model
{
    protected $connection = 'tenant';

    protected $table = 'tax_fiscal_accounts';

    protected $fillable = ['account_id', 'correction_code', 'percent'];

    protected $casts = ['account_id' => 'integer', 'percent' => 'float'];
}
