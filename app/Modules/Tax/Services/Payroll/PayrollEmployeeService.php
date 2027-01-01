<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\MasterData\Models\Contact;
use App\Modules\Tax\Models\TaxEmployee;
use App\Modules\Tax\Models\TaxEmployeeYear;
use App\Modules\Tax\Models\TaxPayrollLine;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Permission\PermissionService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Daftar penerima gaji yang dipotong PPh 21. Nama dan NIK-nya tetap milik Kontak. */
class PayrollEmployeeService
{
    public function __construct(
        private readonly PayrollLedger $ledger,
        private readonly PermissionService $permissions,
        private readonly AuditLogService $audit,
    ) {}

    /** @return list<array<string,mixed>> */
    public function list(int $year): array
    {
        $used = TaxPayrollLine::query()->distinct()->pluck('tax_employee_id')->flip();

        return $this->ledger->employees()->map(fn (TaxEmployee $employee): array => $this->payload($employee, $year) + ['has_payroll' => $used->has($employee->id)])->all();
    }

    /** @return array<string,mixed> */
    public function payload(TaxEmployee $employee, int $year): array
    {
        $settings = $employee->forYear($year);

        return [
            'id' => $employee->id, 'contact_id' => $employee->contact_id, 'name' => $employee->contact->name, 'tax_number' => $employee->contact->tax_number,
            ...$employee->only(['kind', 'position', 'start_period', 'last_period', 'tax_borne', 'object_code', 'expense_account_id', 'department_id']),
            'expense_account_name' => $employee->expenseAccount?->account_name, 'department_name' => $employee->department?->name,
            ...$settings->only(['ptkp_status', 'outside_months', 'outside_gross', 'outside_deductions', 'outside_tax', 'prior_net', 'prior_tax', 'annualized']),
            'category' => PayrollRuleSet::category($settings->ptkp_status),
        ];
    }

    /** @param  array<string,mixed>  $data */
    public function save(int $year, array $data, ?int $id = null): void
    {
        DB::connection('tenant')->transaction(function () use ($year, $data, $id): void {
            $employee = $id === null ? new TaxEmployee(['contact_id' => $this->contact($data)->id]) : TaxEmployee::query()->lockForUpdate()->findOrFail($id);
            $last = $data['last_period'];
            if ($id !== null && $last !== null && $this->hasLineAfter($id, $last)) {
                throw ApiException::make('TAX_EMPLOYEE_HAS_LATER_PAYROLL', 'Sudah ada gaji setelah bulan itu. Hapus dulu dari daftar gaji bulannya, atau pilih bulan yang lebih akhir.', 422, ['last_period' => ['Sudah ada gaji setelah bulan ini.']]);
            }
            $employee->fill(Arr::only($data, ['kind', 'position', 'start_period', 'last_period', 'tax_borne', 'object_code', 'expense_account_id', 'department_id']))->save();
            TaxEmployeeYear::query()->updateOrCreate(
                ['tax_employee_id' => $employee->id, 'year' => $year],
                Arr::only($data, ['ptkp_status', 'outside_months', 'outside_gross', 'outside_deductions', 'outside_tax', 'prior_net', 'prior_tax', 'annualized']),
            );
            $this->updateContact($employee, $data, $id === null);
            $this->log($id === null ? 'created' : 'updated', "Data PPh 21 {$employee->contact->name} disimpan.", $employee->id);
        });
    }

    public function delete(int $id): void
    {
        $employee = TaxEmployee::query()->with('contact')->findOrFail($id);
        if (TaxPayrollLine::query()->where('tax_employee_id', $id)->exists()) {
            throw ApiException::make('TAX_EMPLOYEE_IN_USE', 'Karyawan ini sudah punya gaji yang tercatat, jadi tidak bisa dihapus. Isi "Bulan gaji terakhir" bila sudah berhenti.', 409);
        }
        $employee->delete();
        $this->log('deleted', "{$employee->contact->name} dihapus dari daftar PPh 21.", $id);
    }

    /** @param  array<string,mixed>  $data */
    private function contact(array $data): Contact
    {
        if ($data['contact_id'] === null) {
            if (! $this->permissions->can('master_data.contacts.create')) {
                throw ApiException::make('PERMISSION_DENIED', 'Izin menambah Kontak diperlukan. Pilih kontak yang sudah ada, atau minta orang yang berwenang membuatkannya.', 403);
            }

            return Contact::query()->create([
                'name' => $data['name'], 'contact_type' => $data['kind'] === TaxEmployee::NON_EMPLOYEE ? 'supplier' : 'employee',
                'is_supplier' => $data['kind'] === TaxEmployee::NON_EMPLOYEE, 'is_employee' => $data['kind'] !== TaxEmployee::NON_EMPLOYEE, 'is_active' => true,
            ]);
        }
        if (TaxEmployee::query()->where('contact_id', $data['contact_id'])->exists()) {
            throw ApiException::make('TAX_EMPLOYEE_EXISTS', 'Kontak ini sudah ada di daftar karyawan.', 422, ['contact_id' => ['Kontak ini sudah ada di daftar karyawan.']]);
        }

        return Contact::query()->findOrFail($data['contact_id']);
    }

    private function updateContact(TaxEmployee $employee, array $data, bool $isNew): void
    {
        $contact = Contact::query()->findOrFail($employee->contact_id);
        $number = preg_replace('/\D/', '', (string) $data['tax_number']) ?: null;
        // Kontak yang baru dipilih bisa sudah punya NIK, jadi isian kosong tidak menghapusnya.
        if (! ($isNew && $number === null) && $number !== (preg_replace('/\D/', '', (string) $contact->tax_number) ?: null)) {
            $contact->fill(['tax_number' => $number, 'tax_id_type' => $number === null ? null : ($contact->tax_id_type ?? (strlen($number) === 16 ? 'nik' : 'npwp'))]);
        }
        if ($employee->kind !== TaxEmployee::NON_EMPLOYEE) {
            $contact->is_employee = true;
        }
        $contact->save();
        $employee->setRelation('contact', $contact);
    }

    private function hasLineAfter(int $id, string $period): bool
    {
        return DB::connection('tenant')->table('tax_payroll_lines as l')->join('tax_payroll_months as m', 'm.id', '=', 'l.tax_payroll_month_id')
            ->where('l.tax_employee_id', $id)->where('m.period', '>', $period)->exists();
    }

    private function log(string $action, string $message, int $id): void
    {
        $this->audit->logSuccess([
            'event' => 'tax.payroll.employee_'.$action, 'module' => 'tax', 'action' => $action, 'message' => $message,
            'record_type' => 'tax_employee', 'record_id' => (string) $id, 'user_id' => auth()->id(),
        ]);
    }
}
