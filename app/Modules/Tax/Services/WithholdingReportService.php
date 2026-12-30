<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\Contact;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxWithholding;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Daftar bukti potong setahun, yang harus disetor per bulan, dan pencatatan nomor buktinya. */
class WithholdingReportService
{
    private const LABELS = [TaxPayment::PPH_23 => 'PPh 23', TaxPayment::PPH_4_2 => 'PPh 4(2)'];

    private const PAYABLES = [TaxPayment::PPH_23 => AccountMappingKey::TAX_PPH23_PAYABLE, TaxPayment::PPH_4_2 => AccountMappingKey::TAX_PPH42_PAYABLE];

    public function __construct(
        private readonly WithholdingService $withholdings,
        private readonly TaxPaymentService $payments,
        private readonly TaxProfileService $profiles,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $audit,
    ) {}

    /** @return array<string,mixed> */
    public function year(int $year): array
    {
        $rows = $this->slips($year);
        $made = $rows->where('direction', TaxWithholding::MADE);
        $contacts = Contact::query()->whereIn('id', $made->pluck('contact_id')->filter()->unique())->get()->keyBy('id');

        return [
            'year' => $year,
            'obligations' => $this->obligations($year),
            'company_issues' => $made->contains(fn (TaxWithholding $row): bool => blank($row->proof_number)) ? $this->companyIssues() : [],
            'made' => $made->values()->map(fn (TaxWithholding $row): array => $this->item($row) + ['issues' => $this->slipIssues($row, $contacts->get($row->contact_id))])->all(),
            'received' => $rows->where('direction', TaxWithholding::RECEIVED)->values()->map(fn (TaxWithholding $row): array => $this->item($row) + ['issues' => []])->all(),
        ];
    }

    /** @return list<array<string,mixed>> yang harus disetor per bulan dan jenis, terbaru dulu */
    public function obligations(int $year): array
    {
        $deposits = [];
        foreach (array_keys(self::LABELS) as $type) {
            foreach ($this->payments->of($type, (string) $year) as $payment) {
                $deposits["{$payment->period}|{$type}"][] = $payment;
            }
        }
        // Bulan yang setorannya ada tetapi bukti potongnya sudah dibatalkan semua tetap tampil sebagai kelebihan.
        $groups = $this->slips($year)->where('direction', TaxWithholding::MADE)->groupBy(fn (TaxWithholding $row): string => "{$row->period}|{$row->tax_type}");

        return collect(array_keys($deposits))->merge($groups->keys())->unique()->sortDesc()->map(function (string $key) use ($groups, $deposits): array {
            [$period, $type] = explode('|', $key);
            $due = round((float) ($groups->get($key)?->sum('tax_amount') ?? 0), 2);
            $paid = round((float) collect($deposits[$key] ?? [])->sum('amount'), 2);

            return [
                'period' => $period, 'tax_type' => $type,
                'count' => $groups->get($key)?->count() ?? 0,
                'due' => $due, 'paid' => $paid,
                'remaining' => max(0.0, round($due - $paid, 2)),
                'overpaid' => max(0.0, round($paid - $due, 2)),
                'due_date' => $this->withholdings->dueDate($period, $type),
                'payments' => array_map($this->payments->payload(...), $deposits[$key] ?? []),
            ];
        })->values()->all();
    }

    /** @param  array{proof_number:?string,proof_date:?string}  $data */
    public function saveProof(int $id, array $data): int
    {
        return DB::connection('tenant')->transaction(function () use ($id, $data): int {
            // Dikunci supaya nomor tidak menempel di bukti yang dokumennya sedang dibatalkan orang lain.
            $row = TaxWithholding::query()->where('status', 'posted')->lockForUpdate()->findOrFail($id);
            $row->update($data);
            $this->log('proof_updated', "Nomor bukti potong untuk {$row->source_number} diubah.", (string) $row->id, $data);

            return (int) substr($row->period, 0, 4);
        });
    }

    /** @param  array{payment_date:string,amount:float,cash_bank_account_id:int,billing_code:?string,ntpn:?string,note:?string}  $data */
    public function pay(string $period, string $type, array $data): void
    {
        DB::connection('tenant')->transaction(function () use ($period, $type, $data): void {
            $due = (float) $this->locked($period, $type)->sum('tax_amount');
            $remaining = round($due - (float) $this->payments->of($type, $period)->sum('amount'), 2);
            $payment = $this->payments->pay($type, $period, $remaining, self::LABELS[$type], self::PAYABLES[$type], $data);
            $this->log('paid', 'Setoran '.self::LABELS[$type]." {$period} dicatat.", $period, ['amount' => $data['amount'], 'payment_id' => $payment->id]);
        });
    }

    public function voidPayment(int $paymentId, string $reason): int
    {
        $payment = TaxPayment::query()->whereIn('tax_type', array_keys(self::LABELS))->findOrFail($paymentId);
        DB::connection('tenant')->transaction(function () use ($payment, $reason): void {
            TaxPayment::query()->whereKey($payment->id)->lockForUpdate()->first();
            $this->payments->void($payment, $reason);
            $this->log('payment_voided', 'Setoran '.self::LABELS[$payment->tax_type]." {$payment->period} dibatalkan.", $payment->period, ['reason' => $reason, 'payment_id' => $payment->id]);
        });

        return (int) substr($payment->period, 0, 4);
    }

    /** @return Collection<int,TaxWithholding> */
    private function slips(int $year): Collection
    {
        return TaxWithholding::query()->where('status', 'posted')->where('period', 'like', $year.'-%')->orderByDesc('withheld_on')->orderByDesc('id')->get();
    }

    /** @return list<string> data perusahaan yang diminta di setiap bukti potong (PER-11/PJ/2025 Pasal 18 ayat 2 huruf m-n) */
    private function companyIssues(): array
    {
        $profile = $this->profiles->profile();
        $issues = [];
        if ($issue = $this->numberIssue('NPWP perusahaan', $this->tenantContext->company()?->tax_number)) {
            $issues[] = $issue.' Isi di Pengaturan, Perusahaan.';
        }
        if (blank($profile->nitku)) {
            $issues[] = 'NITKU belum diisi. Isi di Profil Pajak.';
        }
        if (blank($profile->signer_name)) {
            $issues[] = 'Nama penanda tangan belum diisi. Isi di Profil Pajak.';
        }

        return $issues;
    }

    /** @return list<string> yang masih kurang sebelum bukti potongnya dibuat di Coretax */
    private function slipIssues(TaxWithholding $row, ?Contact $contact): array
    {
        if (filled($row->proof_number)) {
            return [];
        }
        $issue = $this->numberIssue('NPWP atau NIK penerima', $row->contact_tax_number ?: $contact?->tax_number);
        // Tarif dua kali hanya untuk PPh 23, dan dihitung saat dokumennya diposting.
        $late = $row->tax_type === TaxPayment::PPH_23 && blank($row->contact_tax_number) && filled($contact?->tax_number)
            ? 'Dipotong dengan tarif tanpa NPWP, padahal sekarang NPWP-nya sudah ada di kontak. Periksa tarifnya.' : null;

        return array_values(array_filter([$issue === null ? null : $issue.' Isi di data kontaknya.', $late]));
    }

    private function numberIssue(string $label, ?string $number): ?string
    {
        $digits = strlen((string) preg_replace('/\D/', '', (string) $number));

        return match (true) {
            $digits === 0 => "{$label} belum diisi.",
            $digits !== 16 => "{$label} berisi {$digits} angka, sedangkan Coretax memakai 16 angka.",
            default => null,
        };
    }

    /** Baris bulan itu dikunci supaya dua orang tidak menyetor sisa yang sama. */
    private function locked(string $period, string $type)
    {
        $rows = TaxWithholding::query()->where('direction', TaxWithholding::MADE)->where('period', $period)->where('tax_type', $type)->orderBy('id')->lockForUpdate()->get()->where('status', 'posted');
        if ($rows->isEmpty()) {
            throw ApiException::make('TAX_NOTHING_DUE', 'Tidak ada PPh yang dipotong untuk disetor di bulan ini.', 422);
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    private function item(TaxWithholding $row): array
    {
        return [
            'id' => $row->id, 'tax_type' => $row->tax_type, 'name' => $row->rule_name, 'contact_name' => $row->contact_name, 'contact_tax_number' => $row->contact_tax_number,
            'withheld_on' => $row->withheld_on->toDateString(), 'period' => $row->period, 'base_amount' => $row->base_amount, 'rate' => $row->rate, 'tax_amount' => $row->tax_amount,
            'source_id' => $row->source_id, 'source_number' => $row->source_number, 'sales_invoice_id' => $row->sales_invoice_id, 'description' => $row->description,
            'proof_number' => $row->proof_number, 'proof_date' => $row->proof_date?->toDateString(),
        ];
    }

    /** @param  array<string,mixed>  $values */
    private function log(string $action, string $message, string $record, array $values): void
    {
        $this->audit->logSuccess([
            'event' => 'tax.withholding.'.$action, 'module' => 'tax', 'action' => $action, 'message' => $message,
            'record_type' => 'tax_withholding', 'record_id' => $record, 'record_number' => $record, 'user_id' => auth()->id(), 'new_values' => $values,
        ]);
    }
}
