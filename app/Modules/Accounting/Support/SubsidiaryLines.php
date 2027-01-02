<?php

namespace App\Modules\Accounting\Support;

use App\Modules\Accounting\Models\JournalSettlement;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorDepositAllocation;
use App\Modules\Purchase\Models\VendorPayment;
use App\Modules\Sales\Models\CustomerDepositAllocation;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReceipt;
use App\Shared\Exceptions\ApiException;
use App\Shared\TransactionLifecycle\PaymentTermDueDateService;
use App\Shared\TransactionLifecycle\TransactionDependents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Baris Jurnal Umum, Pembayaran Lainnya, dan Penerimaan Lainnya yang memakai akun utang usaha atau piutang usaha.
 *
 * - Menambah utang (kredit) atau piutang (debit): menjadi tagihan/faktur bertanda `from_journal`, sehingga muncul di umur
 *   utang, buku pembantu, dan bisa dipilih di Pembayaran Pembelian atau Penerimaan Penjualan. Jurnalnya tetap satu, yaitu
 *   jurnal asalnya.
 * - Mengurangi utang (debit) atau piutang (kredit): wajib memilih tagihan/faktur, dicatat di `journal_settlements`.
 */
class SubsidiaryLines
{
    private const SOURCE_LABELS = [
        'manual_journal' => 'Jurnal Umum', 'cash_payment' => 'Pembayaran Lainnya', 'cash_receipt' => 'Penerimaan Lainnya',
    ];

    public function __construct(
        private readonly PaymentTermDueDateService $dueDates,
        private readonly TransactionDependents $dependents,
    ) {}

    /**
     * Periksa dan rapikan baris sebelum disimpan atau diposting. Baris akun lain tidak wajib punya kontak.
     *
     * @param  array<int,array<string,mixed>>  $lines  Baris jurnal (debit/credit) atau baris dokumen kas (amount).
     * @param  string|null  $side  Sisi semua baris dokumen kas: `debit` untuk uang keluar, `credit` untuk uang masuk.
     * @param  int|null  $defaultContactId  Kontak di kepala dokumen, dipakai bila barisnya kosong.
     * @return array<int,array<string,mixed>>
     */
    public function check(array $lines, ?string $side = null, ?int $defaultContactId = null): array
    {
        $types = ControlAccounts::types();
        $lines = array_values($lines);
        $names = ChartOfAccount::query()->whereIn('id', array_filter(array_column($lines, 'account_id')))->pluck('account_name', 'id');
        $contacts = Contact::query()->whereIn('id', array_filter([$defaultContactId, ...array_column($lines, 'contact_id')]))->get()->keyBy('id');
        $errors = [];
        $used = [];

        foreach ($lines as $i => $line) {
            $type = $types[(int) ($line['account_id'] ?? 0)] ?? null;
            $contactId = (int) ($line['contact_id'] ?? 0) ?: ($type !== null ? (int) $defaultContactId : 0);
            $contact = $contacts->get($contactId);
            $target = $type === null ? null : $this->targetColumn($type);
            $targetId = $target === null ? 0 : (int) ($line[$target] ?? 0);
            $line['contact_id'] = $contactId ?: null;
            $line['vendor_bill_id'] = null;
            $line['sales_invoice_id'] = null;
            $lines[$i] = $line;

            if ($contactId && ! $contact) {
                $errors["lines.$i.contact_id"][] = 'Baris '.($i + 1).': kontak tidak ditemukan.';
            }
            if ($type === null) {
                continue;
            }

            $account = (string) ($names[(int) $line['account_id']] ?? '');
            $payable = $type === ControlAccounts::PAYABLE;
            $party = $payable ? 'pemasok' : 'pelanggan';
            if (! $contact) {
                $errors["lines.$i.contact_id"][] = sprintf('Baris %d: pilih %s karena akunnya %s.', $i + 1, $party, $account);

                continue;
            }
            if (! ($payable ? $contact->is_supplier : $contact->is_customer)) {
                $errors["lines.$i.contact_id"][] = sprintf('Baris %d: %s bukan %s, sedangkan akunnya %s.', $i + 1, $contact->name, $party, $account);

                continue;
            }
            if ($this->increases($type, $line, $side)) {
                continue;
            }

            $document = $targetId ? $this->model($type)::query()->find($targetId) : null;
            $label = $payable ? 'tagihan' : 'faktur';
            if (! $document || ! in_array($document->status, ['posted', 'partially_paid'], true)) {
                $errors["lines.$i.$target"][] = sprintf('Baris %d: pilih %s %s yang dikurangi.', $i + 1, $label, $contact->name);

                continue;
            }
            if ((int) $document->{$this->partyColumn($type)} !== $contactId) {
                $errors["lines.$i.$target"][] = sprintf('Baris %d: %s %s bukan milik %s.', $i + 1, $label, $this->number($document), $contact->name);

                continue;
            }
            $documentAccount = (int) $document->{$this->accountColumn($type)};
            if ($documentAccount && $documentAccount !== (int) $line['account_id']) {
                $errors["lines.$i.account_id"][] = sprintf('Baris %d: %s %s dicatat di akun %s, jadi pakai akun itu.', $i + 1, $label, $this->number($document), ChartOfAccount::query()->whereKey($documentAccount)->value('account_name'));

                continue;
            }
            $used[$target.$targetId] = round(($used[$target.$targetId] ?? 0.0) + $this->amount($line), 2);
            if ($used[$target.$targetId] > (float) $document->balance_due + 0.004) {
                $errors["lines.$i.".($side === null ? ($payable ? 'debit' : 'credit') : 'amount')][] = sprintf(
                    'Baris %d: melebihi sisa %s %s, yaitu Rp %s.', $i + 1, $label, $this->number($document), number_format((float) $document->balance_due, 2, ',', '.'),
                );

                continue;
            }
            $lines[$i][$target] = $targetId;
        }

        if ($errors !== []) {
            $first = (string) reset($errors)[0];
            throw ApiException::make('CONTROL_ACCOUNT_LINE_INVALID', $first, 422, $errors);
        }

        return $lines;
    }

    /**
     * Catat utang, piutang, dan pengurangannya. Dipanggil di dalam transaksi posting.
     *
     * @param  array{type:string,id:int,number:string,date:string,journal_entry_id:int}  $source
     * @param  array<int,array<string,mixed>>  $lines  Hasil `check()`.
     */
    public function record(array $source, array $lines, ?string $side = null): void
    {
        $types = ControlAccounts::types();
        $created = 0;
        foreach ($lines as $line) {
            $type = $types[(int) $line['account_id']] ?? null;
            if ($type === null) {
                continue;
            }
            if ($this->increases($type, $line, $side)) {
                $this->createDocument($type, $source, $line, ++$created);
            } else {
                $this->settle($type, $source, $line);
            }
        }
    }

    /** Batalkan semua yang dicatat `record()`. Ditolak bila utang/piutangnya sudah dibayar. */
    public function reverse(string $sourceType, int $sourceId, string $reason): void
    {
        $dependents = $this->dependents($sourceType, $sourceId);
        if ($dependents !== []) {
            throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Utang atau piutang dari dokumen ini sudah dipakai '.implode('; ', $dependents).'. Batalkan itu dulu.', 422, ['dependents' => $dependents]);
        }

        foreach ([ControlAccounts::PAYABLE, ControlAccounts::RECEIVABLE] as $type) {
            foreach ($this->documentsOf($type, $sourceType, $sourceId) as $document) {
                $document->forceFill([
                    'status' => 'void', 'balance_due' => 0, 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason,
                ])->save();
            }
        }

        foreach (JournalSettlement::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('status', 'posted')->lockForUpdate()->get() as $settlement) {
            $document = $settlement->vendor_bill_id
                ? VendorBill::query()->lockForUpdate()->find($settlement->vendor_bill_id)
                : SalesInvoice::query()->lockForUpdate()->find($settlement->sales_invoice_id);
            if ($document && $document->status !== 'void') {
                $this->applyPayment($document, -(float) $settlement->amount);
            }
            $settlement->forceFill(['status' => 'void', 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason])->save();
        }
    }

    /**
     * Pembayaran, uang muka, atau jurnal lain yang sudah memakai utang/piutang dari dokumen ini.
     *
     * @return list<string>
     */
    public function dependents(string $sourceType, int $sourceId): array
    {
        $bills = $this->documentsOf(ControlAccounts::PAYABLE, $sourceType, $sourceId)->pluck('id')->all();
        $invoices = $this->documentsOf(ControlAccounts::RECEIVABLE, $sourceType, $sourceId)->pluck('id')->all();
        $out = [];
        if ($bills !== []) {
            $out = array_merge(
                $this->dependents->documents('pembayaran pembelian', VendorPayment::query()->where('status', '!=', 'void')->whereHas('lines', fn ($lines) => $lines->whereIn('vendor_bill_id', $bills))->pluck('payment_number')),
                $this->dependents->documents('uang muka pemasok', VendorDepositAllocation::query()->with('vendorDeposit')->where('status', 'posted')->whereIn('vendor_bill_id', $bills)->get()->map(fn ($row) => $row->vendorDeposit?->deposit_number)),
            );
        }
        if ($invoices !== []) {
            $out = array_merge($out,
                $this->dependents->documents('penerimaan penjualan', SalesReceipt::query()->where('status', '!=', 'void')->whereHas('lines', fn ($lines) => $lines->whereIn('sales_invoice_id', $invoices))->pluck('receipt_number')),
                $this->dependents->documents('uang muka pelanggan', CustomerDepositAllocation::query()->with('customerDeposit')->where('status', 'posted')->whereIn('sales_invoice_id', $invoices)->get()->map(fn ($row) => $row->customerDeposit?->deposit_number)),
            );
        }

        return array_merge($out, self::settlementNumbers('vendor_bill_id', $bills), self::settlementNumbers('sales_invoice_id', $invoices));
    }

    /**
     * Jurnal dan dokumen kas yang mengurangi tagihan/faktur ini.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    public static function settlementNumbers(string $column, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return JournalSettlement::query()->whereIn($column, $ids)->where('status', 'posted')->get()
            ->map(fn (JournalSettlement $row): string => self::SOURCE_LABELS[$row->source_type].' '.$row->source_number)
            ->unique()->values()->all();
    }

    /** Tagihan/faktur yang berasal dari jurnal diubah dan dibatalkan dari jurnalnya, bukan dari layar faktur. */
    public static function assertOwnDocument(VendorBill|SalesInvoice $document): void
    {
        if ($document->from_journal) {
            throw ApiException::make('DOCUMENT_FROM_JOURNAL', sprintf(
                'Ini dicatat lewat %s %s. Ubah atau batalkan dari sana.', self::SOURCE_LABELS[$document->source_type] ?? 'jurnal', $document->source_number,
            ), 422);
        }
    }

    /**
     * @param  array<string,mixed>  $source
     * @param  array<string,mixed>  $line
     */
    private function createDocument(string $type, array $source, array $line, int $sequence): void
    {
        $payable = $type === ControlAccounts::PAYABLE;
        $model = $this->model($type);
        [$numberColumn, $dateColumn] = $payable ? ['bill_number', 'bill_date'] : ['invoice_number', 'invoice_date'];

        // Setelah dokumen asalnya diedit, baris yang sudah dibatalkan dipakai lagi supaya nomornya tetap.
        $document = $model::query()->where('from_journal', true)->where('source_type', $source['type'])->where('source_id', $source['id'])
            ->where('status', 'void')->orderBy('id')->first() ?? new $model;
        $number = $document->exists ? $document->{$numberColumn} : $this->freeNumber($model, $numberColumn, $source['number'], $sequence);
        $amount = $this->amount($line);
        $due = $this->dueDates->apply([$dateColumn => $source['date']], $dateColumn, (int) $line['contact_id'])['due_date'] ?? $source['date'];

        $document->forceFill([
            $numberColumn => $number, $dateColumn => $source['date'], 'due_date' => $due,
            $this->partyColumn($type) => (int) $line['contact_id'], $this->accountColumn($type) => (int) $line['account_id'],
            'from_journal' => true, 'source_type' => $source['type'], 'source_id' => $source['id'], 'source_number' => $source['number'],
            'journal_entry_id' => $source['journal_entry_id'], 'status' => 'posted', 'is_taxable' => false,
            'subtotal_before_discount' => $amount, 'subtotal_after_discount' => $amount, 'grand_total' => $amount, 'balance_due' => $amount,
            'paid_amount' => 0, 'notes' => $line['description'] ?? null,
            'created_by' => auth()->id(), 'posted_by' => auth()->id(), 'posted_at' => now(),
            'voided_at' => null, 'voided_by' => null, 'void_reason' => null,
        ])->save();
    }

    /**
     * @param  array<string,mixed>  $source
     * @param  array<string,mixed>  $line
     */
    private function settle(string $type, array $source, array $line): void
    {
        $column = $this->targetColumn($type);
        $document = $this->model($type)::query()->lockForUpdate()->findOrFail((int) $line[$column]);
        $amount = $this->amount($line);
        if ($amount > (float) $document->balance_due + 0.004) {
            throw ApiException::make('OVERPAYMENT_NOT_ALLOWED', 'Jumlahnya melebihi sisa '.$this->number($document).'.', 422);
        }
        JournalSettlement::query()->create([
            'source_type' => $source['type'], 'source_id' => $source['id'], 'source_number' => $source['number'], 'journal_entry_id' => $source['journal_entry_id'],
            'contact_id' => (int) $line['contact_id'], 'account_id' => (int) $line['account_id'], $column => $document->id,
            'settlement_date' => $source['date'], 'amount' => $amount, 'description' => mb_substr((string) ($line['description'] ?? ''), 0, 255) ?: null,
            'status' => 'posted', 'created_by' => auth()->id(),
        ]);
        $this->applyPayment($document, $amount);
    }

    private function applyPayment(VendorBill|SalesInvoice $document, float $amount): void
    {
        $document->paid_amount = max(0, round((float) $document->paid_amount + $amount, 2));
        $document->balance_due = max(0, round((float) $document->balance_due - $amount, 2));
        $document->status = match (true) {
            (float) $document->balance_due <= 0 => (float) $document->paid_amount > 0 ? 'paid' : 'returned',
            (float) $document->paid_amount > 0 => 'partially_paid',
            default => 'posted',
        };
        $document->save();
    }

    private function documentsOf(string $type, string $sourceType, int $sourceId)
    {
        return $this->model($type)::query()->where('from_journal', true)->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->where('status', '!=', 'void')->orderBy('id')->lockForUpdate()->get();
    }

    /** @param  array<string,mixed>  $line */
    private function increases(string $type, array $line, ?string $side): bool
    {
        $debit = $side === null ? (float) ($line['debit'] ?? 0) > 0 : $side === 'debit';

        return $type === ControlAccounts::PAYABLE ? ! $debit : $debit;
    }

    /** @param  array<string,mixed>  $line */
    private function amount(array $line): float
    {
        return round((float) ($line['amount'] ?? max((float) ($line['debit'] ?? 0), (float) ($line['credit'] ?? 0))), 2);
    }

    /** @param  class-string<Model>  $model */
    private function freeNumber(string $model, string $column, string $number, int $sequence): string
    {
        $candidate = $sequence > 1 ? $number.'-'.$sequence : $number;
        while (DB::connection('tenant')->table((new $model)->getTable())->where($column, $candidate)->exists()) {
            $candidate = $number.'-'.++$sequence;
        }

        return $candidate;
    }

    private function number(VendorBill|SalesInvoice $document): string
    {
        return (string) ($document instanceof VendorBill ? $document->bill_number : $document->invoice_number);
    }

    /** @return class-string<VendorBill>|class-string<SalesInvoice> */
    private function model(string $type): string
    {
        return $type === ControlAccounts::PAYABLE ? VendorBill::class : SalesInvoice::class;
    }

    private function targetColumn(string $type): string
    {
        return $type === ControlAccounts::PAYABLE ? 'vendor_bill_id' : 'sales_invoice_id';
    }

    private function partyColumn(string $type): string
    {
        return $type === ControlAccounts::PAYABLE ? 'vendor_id' : 'customer_id';
    }

    private function accountColumn(string $type): string
    {
        return $type === ControlAccounts::PAYABLE ? 'ap_account_id' : 'ar_account_id';
    }
}
