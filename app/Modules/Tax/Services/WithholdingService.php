<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\Contact;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxRule;
use App\Modules\Tax\Models\TaxWithholding;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Exceptions\ApiException;
use App\Shared\Subscription\PlanPermissionResolver;
use App\Shared\Tenant\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pemotongan PPh yang menempel di dokumen: tarifnya dari katalog aturan menurut tanggal dan NPWP penerima.
 *
 * Dipakai Kas Keluar (kita memotong) dan Penerimaan Penjualan (pelanggan memotong). Kode di baris dokumen adalah
 * kode aturan di katalog, jadi jenis baru cukup ditambah di sana.
 */
class WithholdingService
{
    /** Kolom baris dokumen yang diisi modul ini. */
    public const COLUMNS = ['withholding_code', 'withholding_base', 'withholding_rate', 'withholding_amount'];

    public function __construct(
        private readonly TaxRuleCatalog $catalog,
        private readonly TaxProfileService $profiles,
        private readonly TaxAccounts $accounts,
        private readonly PlanPermissionResolver $planPermissions,
        private readonly TenantContext $tenantContext,
    ) {}

    /** Pilihan jenis pemotongan pada satu tanggal, dan data kontak yang menentukan tarifnya, untuk formulir. */
    public function options(string $date, ?int $contactId = null): array
    {
        $contact = $contactId ? Contact::query()->find($contactId) : null;
        $profile = $this->profiles->profile();
        $rules = $this->rules($date);

        return [
            'active' => $this->isActive(),
            'entity_type' => $profile->entity_type,
            'income_tax_scheme' => $profile->income_tax_scheme,
            'company_has_tax_number' => filled($this->tenantContext->company()?->tax_number),
            'contact' => $contact ? ['id' => (int) $contact->id, 'name' => $contact->name, 'has_tax_number' => filled($contact->tax_number), 'is_individual' => $contact->tax_id_type === 'nik'] : null,
            'options' => $this->withholdable($rules)->map(fn (TaxRule $rule): array => [
                'code' => $rule->code,
                'tax_type' => $rule->category,
                'name' => $rule->name,
                'rate' => $this->rate($rules, $rule, true),
                'rate_without_tax_number' => $this->rate($rules, $rule, false),
                'source' => $rule->source,
            ])->values()->all(),
        ];
    }

    /**
     * Hitung pemotongan di baris Kas Keluar. Dasarnya nilai baris, atau lebih kecil bila pengguna mengisinya
     * (PMK 141/2015 Pasal 1 ayat 3-4). PPN punya baris sendiri, jadi tidak ikut dasar.
     *
     * @param  list<array<string,mixed>>  $lines
     * @return list<array<string,mixed>>
     */
    public function calculateLines(array $lines, string $date, ?int $contactId): array
    {
        $contact = null;
        foreach ($lines as $index => $line) {
            $code = $line['withholding_code'] ?? null;
            if (! $code) {
                $lines[$index] = array_merge($line, ['withholding_code' => null, 'withholding_base' => null, 'withholding_rate' => null, 'withholding_amount' => 0]);

                continue;
            }
            $this->assertActive();
            $contact ??= $this->contact($contactId);
            $base = (float) ($line['withholding_base'] ?? $line['amount']);
            if ($base > (float) $line['amount'] + 0.004) {
                throw ApiException::make('WITHHOLDING_BASE_TOO_LARGE', 'Dasar PPh tidak boleh lebih besar dari jumlah barisnya.', 422, ["lines.{$index}.withholding_base" => ['Dasar PPh melebihi jumlah baris.']]);
            }
            $lines[$index] = array_merge($line, $this->calculate((string) $code, $base, $date, filled($contact->tax_number)));
        }

        return $lines;
    }

    /**
     * PPh yang dipotong pelanggan: jumlahnya mengikuti yang benar-benar dipotong, tarifnya hanya keterangan.
     *
     * @param  list<array<string,mixed>>  $lines
     * @return list<array<string,mixed>>
     */
    public function describeReceived(array $lines, string $date): array
    {
        $hasNumber = filled($this->tenantContext->company()?->tax_number);
        foreach ($lines as $index => $line) {
            $amount = (float) ($line['withholding_amount'] ?? 0);
            if ($amount <= 0) {
                $lines[$index] = array_merge($line, ['withholding_code' => null, 'withholding_base' => null, 'withholding_rate' => null, 'withholding_amount' => 0]);

                continue;
            }
            $this->assertActive();
            $rules = $this->rules($date);
            $rule = $this->find($rules, (string) ($line['withholding_code'] ?? ''));
            $rate = $this->rate($rules, $rule, $hasNumber);
            $lines[$index] = array_merge($line, ['withholding_base' => round($amount * 100 / $rate), 'withholding_rate' => $rate]);
        }

        return $lines;
    }

    /** Tolak posting bila tarifnya sudah berbeda dari saat draf disimpan, mis. NPWP penerima baru diisi. */
    public function assertUnchanged(iterable $lines, string $date, ?int $contactId): void
    {
        foreach ($lines as $line) {
            if (! $line->withholding_code) {
                continue;
            }
            $now = $this->calculate($line->withholding_code, (float) $line->withholding_base, $date, filled($this->contact($contactId)->tax_number));
            if (abs($now['withholding_amount'] - (float) $line->withholding_amount) > 0.004) {
                throw ApiException::make('WITHHOLDING_CHANGED', 'Tarif PPh sudah berbeda sejak draf ini disimpan, karena NPWP penerima atau aturannya berubah. Buka drafnya, simpan ulang, lalu posting.', 409);
            }
        }
    }

    public function payableAccount(string $code): int
    {
        return $this->accounts->id($this->taxType($code) === TaxPayment::PPH_23 ? AccountMappingKey::TAX_PPH23_PAYABLE : AccountMappingKey::TAX_PPH42_PAYABLE);
    }

    /** PPh 23 mengurangi PPh Badan, jadi aset. PPh 4(2) final, jadi langsung beban. */
    public function receivedAccount(string $code): int
    {
        return $this->accounts->id($this->taxType($code) === TaxPayment::PPH_23 ? AccountMappingKey::TAX_PPH23_PREPAID : AccountMappingKey::TAX_PPH_FINAL_EXPENSE);
    }

    /**
     * Catat bukti potong dari dokumen yang baru diposting.
     *
     * @param  array{direction:string,source_type:string,source_id:int,source_number:string,date:string,contact_id:?int}  $source
     * @param  iterable<object>  $lines  baris dokumen dengan kolom withholding_*
     */
    public function record(array $source, iterable $lines): void
    {
        $contact = $source['contact_id'] ? Contact::query()->find($source['contact_id']) : null;
        $rules = $this->rules($source['date'])->keyBy('code');
        foreach ($lines as $line) {
            if (! $line->withholding_code || (float) $line->withholding_amount <= 0) {
                continue;
            }
            TaxWithholding::query()->create([
                'direction' => $source['direction'],
                'tax_type' => $this->taxType($line->withholding_code),
                'rule_code' => $line->withholding_code,
                'rule_name' => $rules->get($line->withholding_code)?->name ?? $line->withholding_code,
                'contact_id' => $contact?->id,
                'contact_name' => $contact?->name ?? '-',
                'contact_tax_number' => $contact?->tax_number,
                'withheld_on' => $source['date'],
                'period' => substr($source['date'], 0, 7),
                'base_amount' => $line->withholding_base,
                'rate' => $line->withholding_rate,
                'tax_amount' => $line->withholding_amount,
                'source_type' => $source['source_type'],
                'source_id' => $source['source_id'],
                'source_number' => $source['source_number'],
                'sales_invoice_id' => $line->sales_invoice_id ?? null,
                'description' => $line->description,
                ...$this->previousProof($source, $line),
            ]);
        }
    }

    /** Batalkan bukti potong dokumen ini. Yang kita buat dan sudah bernomor resmi harus dibatalkan di Coretax dulu. */
    public function cancel(string $sourceType, int $sourceId): void
    {
        $rows = TaxWithholding::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('status', 'posted')->lockForUpdate()->get();
        $issued = $rows->first(fn (TaxWithholding $row): bool => $row->direction === TaxWithholding::MADE && filled($row->proof_number));
        if ($issued) {
            throw ApiException::make('WITHHOLDING_PROOF_ISSUED', "Bukti potong {$issued->proof_number} untuk dokumen ini sudah dibuat di Coretax. Batalkan dulu bukti potongnya di Coretax, lalu kosongkan nomornya di Pajak, Bukti Potong PPh.", 409);
        }
        TaxWithholding::query()->whereIn('id', $rows->pluck('id'))->update(['status' => 'void']);
    }

    /** PPh final 0,5% yang sudah dipotong pelanggan, per bulan. Mengurangi setoran PPh final UMKM. */
    public function receivedFinalByMonth(int $year): Collection
    {
        return TaxWithholding::query()->where('direction', TaxWithholding::RECEIVED)->where('status', 'posted')
            ->where('rule_code', 'pph_4_2.umkm')->where('period', 'like', $year.'-%')
            ->selectRaw('period, SUM(tax_amount) as total')->groupBy('period')->pluck('total', 'period')->map(fn ($total): float => (float) $total);
    }

    public function dueDate(string $period, string $taxType): ?string
    {
        $end = Carbon::parse("{$period}-01")->endOfMonth()->toDateString();
        $day = $this->catalog->on($end)->firstWhere('code', $taxType.'.due_day')?->value;

        return $day === null ? null : $this->catalog->dueDate($period, (int) $day);
    }

    public function isActive(): bool
    {
        $company = $this->tenantContext->company();

        return $company !== null && $this->planPermissions->allows($company, 'tax.withholding.edit');
    }

    /** @return array{withholding_code:string,withholding_base:float,withholding_rate:float,withholding_amount:float} */
    private function calculate(string $code, float $base, string $date, bool $hasTaxNumber): array
    {
        $rules = $this->rules($date);
        $rate = $this->rate($rules, $this->find($rules, $code), $hasTaxNumber);

        // Dasar dan PPh dibulatkan ke rupiah penuh (PER-11/PJ/2025 Pasal 129).
        return ['withholding_code' => $code, 'withholding_base' => round($base), 'withholding_rate' => $rate, 'withholding_amount' => round(round($base) * $rate / 100)];
    }

    /** Tanpa NPWP, hanya PPh 23 yang tarifnya lebih tinggi (UU PPh Pasal 23 ayat 1a). PPh final tidak. */
    private function rate(Collection $rules, TaxRule $rule, bool $hasTaxNumber): float
    {
        $factor = ! $hasTaxNumber && $rule->category === TaxPayment::PPH_23 ? ($rules->firstWhere('code', 'pph_23.no_npwp_factor')?->value ?? 1) : 1;

        return round($rule->value * $factor, 4);
    }

    private function find(Collection $rules, string $code): TaxRule
    {
        return $this->withholdable($rules)->firstWhere('code', $code)
            ?? throw ApiException::make('WITHHOLDING_CODE_INVALID', 'Pilih jenis PPh yang berlaku pada tanggal dokumen ini.', 422);
    }

    /** @return Collection<int,TaxRule> */
    private function rules(string $date): Collection
    {
        return $this->catalog->on(substr($date, 0, 10));
    }

    /** @return Collection<int,TaxRule> */
    private function withholdable(Collection $rules): Collection
    {
        return $rules->filter(fn (TaxRule $rule): bool => $rule->unit === 'percent' && in_array($rule->category, [TaxPayment::PPH_23, TaxPayment::PPH_4_2], true));
    }

    private function taxType(string $code): string
    {
        return explode('.', $code)[0];
    }

    private function contact(?int $contactId): Contact
    {
        return ($contactId ? Contact::query()->find($contactId) : null)
            ?? throw ApiException::make('WITHHOLDING_CONTACT_REQUIRED', 'Pilih kontak penerima dulu. Namanya dipakai di bukti potong, dan tarifnya tergantung punya NPWP atau tidak.', 422, ['contact_id' => ['Pilih kontak penerima untuk pemotongan PPh.']]);
    }

    private function assertActive(): void
    {
        if (! $this->isActive()) {
            throw ApiException::make('TAX_ADDON_INACTIVE', 'Pemotongan PPh memerlukan add-on Pajak yang aktif. Aktifkan dulu, atau hapus pemotongannya dari dokumen ini.', 403);
        }
    }

    /**
     * Nomor bukti dari pelanggan tetap dipakai bila penerimaannya diedit lalu diposting ulang.
     *
     * @param  array<string,mixed>  $source
     * @return array{proof_number?:?string,proof_date?:mixed}
     */
    private function previousProof(array $source, object $line): array
    {
        if ($source['direction'] !== TaxWithholding::RECEIVED) {
            return [];
        }
        $previous = TaxWithholding::query()->where('source_type', $source['source_type'])->where('source_id', $source['source_id'])
            ->where('sales_invoice_id', $line->sales_invoice_id)->where('tax_amount', $line->withholding_amount)->latest('id')->first();

        return $previous ? ['proof_number' => $previous->proof_number, 'proof_date' => $previous->proof_date] : [];
    }
}
