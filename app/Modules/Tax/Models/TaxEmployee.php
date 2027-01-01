<?php

namespace App\Modules\Tax\Models;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\Department;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Penerima gaji atau imbalan yang dipotong PPh 21, melekat pada satu Kontak. */
class TaxEmployee extends Model
{
    /** Pegawai tetap, pegawai tidak tetap dibayar bulanan, harian/borongan, dan bukan pegawai. */
    public const PERMANENT = 'permanent';

    public const MONTHLY = 'monthly';

    public const DAILY = 'daily';

    public const NON_EMPLOYEE = 'non_employee';

    public const KINDS = [self::PERMANENT, self::MONTHLY, self::DAILY, self::NON_EMPLOYEE];

    public const PTKP = ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3'];

    public const BY_EMPLOYEE = 'employee';

    public const BY_COMPANY = 'company';

    protected $connection = 'tenant';

    protected $table = 'tax_employees';

    protected $fillable = ['contact_id', 'kind', 'position', 'start_period', 'last_period', 'tax_borne', 'object_code', 'expense_account_id', 'department_id'];

    protected $casts = ['contact_id' => 'integer', 'expense_account_id' => 'integer', 'department_id' => 'integer'];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'expense_account_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function years(): HasMany
    {
        return $this->hasMany(TaxEmployeeYear::class);
    }

    public function worksIn(string $period): bool
    {
        return ($this->start_period === null || $this->start_period <= $period) && ($this->last_period === null || $this->last_period >= $period);
    }

    /** Keadaan untuk satu tahun pajak. Status PTKP diteruskan dari tahun terakhir yang diisi; angka lainnya tidak. */
    public function forYear(int $year): TaxEmployeeYear
    {
        $years = $this->years->sortBy('year');

        return $years->firstWhere('year', $year) ?? new TaxEmployeeYear([
            'year' => $year,
            'ptkp_status' => ($years->where('year', '<', $year)->last() ?? $years->first())?->ptkp_status ?? self::PTKP[0],
        ]);
    }
}
