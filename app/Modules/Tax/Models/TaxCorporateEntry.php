<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Koreksi fiskal atau kredit pajak yang diisi sendiri untuk satu tahun. */
class TaxCorporateEntry extends Model
{
    public const CORRECTION = 'correction';

    public const CREDIT = 'credit';

    protected $connection = 'tenant';

    protected $table = 'tax_corporate_entries';

    protected $fillable = ['year', 'kind', 'code', 'description', 'amount', 'account_id', 'proof_number', 'created_by'];

    protected $casts = ['year' => 'integer', 'amount' => 'float', 'account_id' => 'integer'];
}
