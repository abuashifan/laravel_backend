<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\Contact;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxWithholding;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use XMLWriter;

/**
 * Berkas XML bukti potong unifikasi (BPPU) untuk diimpor ke Coretax.
 *
 * Susunan elemennya mengikuti berkas contoh DJP `bppu.xml` (disimpan di tests/Fixtures/coretax).
 * Bukti yang datanya belum lengkap tidak ikut ke berkas dan disebutkan sebabnya; bukti yang sudah
 * bernomor dilewati supaya tidak dibuat dua kali di Coretax.
 */
class CoretaxSlipExportService
{
    /** Jenis PPh di Finlite yang hanya punya satu kode objek pajak. Jasa dan penghasilan pasif dipilih pengguna. */
    private const DEFAULT_OBJECTS = [
        'pph_23.rent' => '24-100-02',
        'pph_4_2.land_building_rent' => '28-403-02',
        'pph_4_2.construction.small' => '28-409-22',
        'pph_4_2.construction.none' => '28-409-23',
        'pph_4_2.construction.medium_large' => '28-409-24',
        'pph_4_2.integrated.certified' => '28-409-25',
        'pph_4_2.integrated.none' => '28-409-26',
        'pph_4_2.consulting.certified' => '28-409-27',
        'pph_4_2.consulting.none' => '28-409-28',
        'pph_4_2.umkm' => '28-423-01',
    ];

    private const PREFIXES = [TaxPayment::PPH_23 => '24-', TaxPayment::PPH_4_2 => '28-'];

    /** Tempat kegiatan usaha pusat: NPWP 16 angka ditambah enam nol. */
    private const HEAD_OFFICE = '000000';

    public function __construct(
        private readonly TaxProfileService $profiles,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $audit,
    ) {}

    /** @return array<string,mixed> */
    public function month(string $period): array
    {
        $rows = TaxWithholding::query()->where('direction', TaxWithholding::MADE)->where('status', 'posted')->where('period', $period)
            ->orderBy('withheld_on')->orderBy('id')->get();
        $pending = $rows->filter(fn (TaxWithholding $row): bool => blank($row->proof_number))->values();
        $contacts = Contact::query()->whereIn('id', $pending->pluck('contact_id')->filter()->unique())->pluck('tax_number', 'id');
        $companyIssues = $this->companyIssues();

        $slips = $pending->map(fn (TaxWithholding $row): array => $this->slip($row, $contacts));
        $ready = $slips->where('issues', []);

        return [
            'period' => $period,
            'company_issues' => $companyIssues,
            'numbered_count' => $rows->count() - $pending->count(),
            'slips' => $slips->all(),
            'objects' => $this->objects(),
            'file' => $companyIssues === [] && $ready->isNotEmpty()
                ? ['name' => "BPPU-{$period}.xml", 'count' => $ready->count(), 'content' => $this->xml($period, $ready)]
                : null,
        ];
    }

    public function saveObject(int $id, string $code): string
    {
        return DB::connection('tenant')->transaction(function () use ($id, $code): string {
            $row = TaxWithholding::query()->where('direction', TaxWithholding::MADE)->where('status', 'posted')->lockForUpdate()->findOrFail($id);
            if (filled($row->proof_number)) {
                throw ApiException::make('WITHHOLDING_PROOF_ISSUED', 'Bukti potong ini sudah bernomor, jadi kodenya tidak bisa diganti di sini.', 409);
            }
            if (! in_array($code, $this->allowedCodes($row), true)) {
                throw ApiException::make('TAX_OBJECT_INVALID', 'Kode objek pajak ini tidak cocok dengan jenis dan tarif PPh-nya.', 422, ['tax_object_code' => ['Pilih kode yang jenis dan tarifnya sama.']]);
            }
            $row->update(['tax_object_code' => $code]);
            $this->audit->logSuccess([
                'event' => 'tax.withholding.object_updated', 'module' => 'tax', 'action' => 'object_updated', 'message' => "Kode objek pajak untuk {$row->source_number} menjadi {$code}.",
                'record_type' => 'tax_withholding', 'record_id' => (string) $row->id, 'record_number' => $row->source_number, 'user_id' => auth()->id(), 'new_values' => ['tax_object_code' => $code],
            ]);

            return $row->period;
        });
    }

    /**
     * @param  Collection<int,?string>  $contacts  NPWP/NIK terbaru per kontak
     * @return array<string,mixed>
     */
    private function slip(TaxWithholding $row, Collection $contacts): array
    {
        $number = $this->digits($row->contact_tax_number ?: $contacts->get($row->contact_id));
        $code = $row->tax_object_code ?? $this->suggestedCode($row);
        $issues = [];
        if (strlen($number) !== 16) {
            $issues[] = $number === '' ? 'NPWP atau NIK penerima belum diisi di data kontaknya.' : 'NPWP atau NIK penerima berisi '.strlen($number).' angka, sedangkan Coretax memakai 16 angka.';
        }
        if ($code === null) {
            $issues[] = 'Kode objek pajak belum dipilih.';
        } elseif (abs((float) config("tax_objects.{$code}.1") - $row->rate) > 0.0001) {
            $issues[] = 'Dipotong '.$this->number($row->rate, ',').'%, sedangkan tarif kode objek pajaknya '.$this->number((float) config("tax_objects.{$code}.1"), ',').'%. Bila penerimanya sudah punya NPWP atau NIK, perbaiki Kas Keluarnya. Bila belum, tanyakan ke konsultan pajak cara membuat buktinya di Coretax.';
        }

        return [
            'id' => $row->id, 'source_id' => $row->source_id, 'source_number' => $row->source_number, 'contact_name' => $row->contact_name, 'contact_tax_number' => $number ?: null,
            'withheld_on' => $row->withheld_on->toDateString(), 'tax_type' => $row->tax_type, 'name' => $row->rule_name, 'description' => $row->description,
            'base_amount' => $row->base_amount, 'rate' => $row->rate, 'tax_amount' => $row->tax_amount,
            'object_code' => $code, 'object_is_suggested' => $row->tax_object_code === null && $code !== null, 'object_rate' => $this->objectRate($row),
            'facility' => $row->rule_code === 'pph_4_2.umkm' ? 'PP23' : 'N/A',
            'issues' => $issues,
        ];
    }

    /** Kode bawaan jenisnya, atau yang terakhir dipilih untuk penerima dan jenis yang sama. */
    private function suggestedCode(TaxWithholding $row): ?string
    {
        $code = self::DEFAULT_OBJECTS[$row->rule_code] ?? ($row->contact_id ? TaxWithholding::query()
            ->where('contact_id', $row->contact_id)->where('rule_code', $row->rule_code)->whereNotNull('tax_object_code')
            ->latest('updated_at')->latest('id')->value('tax_object_code') : null);

        return $code !== null && config("tax_objects.{$code}") !== null ? $code : null;
    }

    /** @return list<array{code:string,name:string,rate:float,tax_type:string}> */
    private function objects(): array
    {
        $objects = [];
        foreach ((array) config('tax_objects') as $code => [$name, $rate]) {
            $objects[] = ['code' => $code, 'name' => $name, 'rate' => (float) $rate, 'tax_type' => (string) array_search(substr($code, 0, 3), self::PREFIXES, true)];
        }

        return $objects;
    }

    /** Tarif kode yang cocok: tarif buktinya, atau setengahnya bila PPh 23 dipotong dua kali lipat karena tanpa NPWP. */
    private function objectRate(TaxWithholding $row): float
    {
        $rates = array_column(array_filter($this->objects(), fn (array $object): bool => $object['tax_type'] === $row->tax_type), 'rate');

        return $row->tax_type === TaxPayment::PPH_23 && ! in_array($row->rate, $rates, true) ? $row->rate / 2 : $row->rate;
    }

    /** @return list<string> */
    private function allowedCodes(TaxWithholding $row): array
    {
        $rate = $this->objectRate($row);

        return array_column(array_filter($this->objects(), fn (array $object): bool => $object['tax_type'] === $row->tax_type && abs($object['rate'] - $rate) < 0.0001), 'code');
    }

    /** @return list<string> data perusahaan yang wajib ada di berkasnya */
    private function companyIssues(): array
    {
        $issues = [];
        if (strlen($this->companyNumber()) !== 16) {
            $issues[] = 'NPWP perusahaan harus 16 angka. Isi di Pengaturan, Perusahaan.';
        }
        if (strlen($this->digits($this->profiles->profile()->nitku)) !== 22) {
            $issues[] = 'NITKU perusahaan belum diisi. Isi di Profil Pajak.';
        }

        return $issues;
    }

    /** @param  Collection<int,array<string,mixed>>  $slips */
    private function xml(string $period, Collection $slips): string
    {
        [$year, $month] = array_map(intval(...), explode('-', $period));
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString("\t");
        $xml->startDocument('1.0', 'UTF-8', 'yes');
        $xml->startElement('BpuBulk');
        $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $xml->writeElement('TIN', $this->companyNumber());
        $xml->startElement('ListOfBpu');
        foreach ($slips as $slip) {
            $xml->startElement('Bpu');
            foreach ([
                'TaxPeriodMonth' => $month,
                'TaxPeriodYear' => $year,
                'CounterpartTin' => $slip['contact_tax_number'],
                'IDPlaceOfBusinessActivityOfIncomeRecipient' => $slip['contact_tax_number'].self::HEAD_OFFICE,
                'TaxCertificate' => $slip['facility'],
                'TaxObjectCode' => $slip['object_code'],
                'TaxBase' => $this->number($slip['base_amount']),
                'Rate' => $this->number($slip['rate']),
                // Kas Keluar adalah bukti pembayaran, satu-satunya dokumen yang selalu ada.
                'Document' => 'PaymentProof',
                'DocumentNumber' => $slip['source_number'],
                'DocumentDate' => $slip['withheld_on'],
                'IDPlaceOfBusinessActivity' => $this->digits($this->profiles->profile()->nitku),
                // Hanya untuk instansi pemerintah.
                'GovTreasurerOpt' => 'N/A',
            ] as $name => $value) {
                $xml->writeElement($name, (string) $value);
            }
            $xml->startElement('SP2DNumber');
            $xml->writeAttribute('xsi:nil', 'true');
            $xml->endElement();
            $xml->writeElement('WithholdingDate', $slip['withheld_on']);
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function companyNumber(): string
    {
        return $this->digits($this->tenantContext->company()?->tax_number);
    }

    private function digits(?string $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }

    private function number(float $value, string $separator = '.'): string
    {
        return rtrim(rtrim(number_format($value, 4, $separator, ''), '0'), $separator);
    }
}
