<?php

namespace App\Modules\Tax\Services;

use App\Modules\Journal\Services\SystemJournalBuilder;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Tax\Models\TaxPayment;
use App\Shared\Exceptions\ApiException;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionPolicyResult;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use Illuminate\Support\Collection;

/** Setoran pajak ke kas negara, untuk semua jenis pajak. Pemanggil mengunci masa pajaknya lebih dulu. */
class TaxPaymentService
{
    private const JOURNAL = 'tax_payment';

    public function __construct(
        private readonly SystemJournalBuilder $journals,
        private readonly TransactionDateGuardService $dateGuard,
        private readonly TransactionVoidEffectService $voidEffects,
        private readonly TaxAccounts $accounts,
    ) {}

    /** @return Collection<int,TaxPayment> */
    public function of(string $taxType, string $period): Collection
    {
        return TaxPayment::query()->with('cashBankAccount')->where('tax_type', $taxType)->where('status', 'posted')->where('period', 'like', $period.'%')
            ->orderBy('payment_date')->orderBy('id')->get();
    }

    /** @return list<array<string,mixed>> setoran semua jenis pajak untuk masa pajak dalam satu tahun */
    public function year(int $year): array
    {
        return TaxPayment::query()->with('cashBankAccount')->where('status', 'posted')->where('period', 'like', $year.'-%')->orderByDesc('payment_date')->orderByDesc('id')->get()
            ->map(fn (TaxPayment $payment): array => ['tax_type' => $payment->tax_type, 'period' => $payment->period, ...$this->payload($payment)])->all();
    }

    /** @return array<string,mixed> */
    public function payload(TaxPayment $payment): array
    {
        return [
            'id' => $payment->id, 'payment_date' => $payment->payment_date->toDateString(), 'amount' => $payment->amount,
            'cash_bank_account_name' => $payment->cashBankAccount?->account_name, 'billing_code' => $payment->billing_code, 'ntpn' => $payment->ntpn,
            'note' => $payment->note, 'journal_entry_id' => $payment->journal_entry_id,
        ];
    }

    /** @param  array{payment_date:string,amount:float,cash_bank_account_id:int,billing_code:?string,ntpn:?string,note:?string}  $data */
    public function pay(string $taxType, string $period, float $remaining, string $label, string $payableKey, array $data): TaxPayment
    {
        if ($data['amount'] > $remaining + 0.004) {
            throw ApiException::make('TAX_PAYMENT_TOO_LARGE', $remaining > 0
                ? 'Jumlah setoran melebihi sisa utang pajak bulan ini.'
                : 'Pajak bulan ini sudah lunas.', 422, ['amount' => ['Jumlah melebihi sisa yang belum disetor.']]);
        }
        $this->guard($this->dateGuard->check($data['payment_date'], 'post', 'tax'));
        $cash = ChartOfAccount::query()->whereKey($data['cash_bank_account_id'])->where('is_cash_bank', true)->where('is_active', true)->whereDoesntHave('children')->first()
            ?? throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Pilih akun kas atau bank yang aktif.', 422, ['cash_bank_account_id' => ['Pilih akun kas atau bank yang aktif.']]);

        $payment = TaxPayment::query()->create([...$data, 'tax_type' => $taxType, 'period' => $period, 'created_by' => auth()->id()]);
        $description = "Setoran {$label} {$period}";
        $payment->update(['journal_entry_id' => $this->journals->create(
            ['source_type' => self::JOURNAL, 'source_id' => $payment->id, 'source_number' => $payment->ntpn, 'source_module' => 'tax', 'journal_date' => $data['payment_date'], 'description' => $description],
            [
                ['account_id' => $this->accounts->id($payableKey), 'description' => $description, 'debit' => $data['amount'], 'credit' => 0, 'line_order' => 1],
                ['account_id' => (int) $cash->id, 'description' => $description, 'debit' => 0, 'credit' => $data['amount'], 'line_order' => 2],
            ],
        )->id]);

        return $payment;
    }

    public function void(TaxPayment $payment, string $reason): void
    {
        $payment->refresh();
        if ($payment->status === 'void') {
            throw ApiException::make('TRANSACTION_ALREADY_VOID', 'Setoran ini sudah dibatalkan.', 409);
        }
        $this->guard($this->dateGuard->check($payment->payment_date->toDateString(), 'void', 'tax'));
        $this->voidEffects->voidJournalById($payment->journal_entry_id, $reason);
        $payment->update(['status' => 'void', 'void_reason' => $reason]);
    }

    private function guard(TransactionPolicyResult $result): void
    {
        if ($result->denied()) {
            $denial = $result->toArray();
            throw ApiException::make((string) $denial['code'], (string) $denial['message'], 422, (array) $denial['reasons'], (array) $denial['meta']);
        }
    }
}
