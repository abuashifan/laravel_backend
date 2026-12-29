<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Profil pajak perusahaan, satu baris per tenant. NPWP tetap di profil perusahaan. */
class TaxProfile extends Model
{
    /** Orang pribadi, PT perorangan, koperasi, CV/firma, PT, lainnya. */
    public const ENTITY_TYPES = ['individual', 'sole_company', 'cooperative', 'partnership', 'company', 'other'];

    public const SCHEMES = ['final', 'general'];

    protected $connection = 'tenant';

    protected $table = 'tax_profiles';

    protected $fillable = [
        'entity_type', 'registered_year', 'income_tax_scheme', 'nitku',
        'signer_name', 'signer_position', 'signer_tax_number',
    ];

    protected $casts = ['registered_year' => 'integer'];
}
