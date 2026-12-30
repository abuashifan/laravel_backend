<?php

namespace Tests\Feature\Tax;

use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxWithholding;
use App\Shared\Models\Company;
use SimpleXMLElement;
use Tests\Feature\Journal\JournalTestCase;

/** Berkas bukti potong untuk Coretax dibandingkan dengan contoh resmi DJP. */
class CoretaxSlipExportTest extends JournalTestCase
{
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $context = $this->setUpTenant();
        $this->headers = $context['headers'];
        Company::query()->whereKey($context['company']->id)->update(['tax_number' => '0029.4820.1550.7000']);
        TaxProfile::query()->create(['nitku' => '0029482015507000000000']);
    }

    public function test_file_has_the_same_structure_as_the_official_sample(): void
    {
        $slip = $this->slip(['source_number' => 'KK & <1>']);
        $this->slip(['rule_code' => 'pph_4_2.umkm', 'tax_type' => 'pph_4_2', 'rate' => 0.5, 'tax_amount' => 5000]);
        $this->slip(['proof_number' => '2600000001']);

        // Jasa: kodenya harus dipilih dulu, jadi baru satu bukti yang siap.
        $before = $this->month();
        $this->assertSame(1, $before['file']['count']);
        $this->assertSame(1, $before['numbered_count']);
        $this->assertSame(['Kode objek pajak belum dipilih.'], $before['slips'][0]['issues']);

        $after = $this->putJson("/api/tax/withholdings/{$slip->id}/object", ['tax_object_code' => '24-104-56'], $this->headers)->assertOk()->json('data');
        $this->assertSame(['BPPU-2026-12.xml', 2], [$after['file']['name'], $after['file']['count']]);

        $sample = simplexml_load_string((string) file_get_contents(base_path('tests/Fixtures/coretax/bppu.xml')));
        $made = simplexml_load_string($after['file']['content']);
        $this->assertSame($sample->getName(), $made->getName());
        $this->assertSame($this->names($sample), $this->names($made));
        $this->assertSame($this->names($sample->ListOfBpu->Bpu[0]), $this->names($made->ListOfBpu->Bpu[0]));
        $this->assertStringContainsString('<SP2DNumber xsi:nil="true"/>', $after['file']['content']);
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>', $after['file']['content']);

        $this->assertSame('0029482015507000', (string) $made->TIN);
        $this->assertSame([
            'TaxPeriodMonth' => '12', 'TaxPeriodYear' => '2026', 'CounterpartTin' => '3171234567890123',
            'IDPlaceOfBusinessActivityOfIncomeRecipient' => '3171234567890123000000', 'TaxCertificate' => 'N/A', 'TaxObjectCode' => '24-104-56',
            'TaxBase' => '1000000', 'Rate' => '2', 'Document' => 'PaymentProof', 'DocumentNumber' => 'KK & <1>', 'DocumentDate' => '2026-12-10',
            'IDPlaceOfBusinessActivity' => '0029482015507000000000', 'GovTreasurerOpt' => 'N/A', 'SP2DNumber' => '', 'WithholdingDate' => '2026-12-10',
        ], array_map(strval(...), iterator_to_array($made->ListOfBpu->Bpu[0]->children())));
        $this->assertSame(['PP23', '28-423-01', '0.5'], [(string) $made->ListOfBpu->Bpu[1]->TaxCertificate, (string) $made->ListOfBpu->Bpu[1]->TaxObjectCode, (string) $made->ListOfBpu->Bpu[1]->Rate]);
    }

    public function test_incomplete_slips_stay_out_and_say_why(): void
    {
        $this->slip(['contact_tax_number' => '123456789012345', 'tax_object_code' => '24-104-56']);
        $double = $this->slip(['rate' => 4, 'tax_amount' => 40000]);
        $data = $this->putJson("/api/tax/withholdings/{$double->id}/object", ['tax_object_code' => '24-104-56'], $this->headers)->assertOk()->json('data');
        $this->assertNull($data['file']);
        $this->assertStringContainsString('15 angka', $data['slips'][0]['issues'][0]);
        $this->assertStringContainsString('Dipotong 4%', $data['slips'][1]['issues'][0]);

        // Kode PPh 4(2) atau kode dengan tarif lain ditolak.
        foreach (['28-403-02', '24-101-01', 'asal'] as $code) {
            $this->putJson("/api/tax/withholdings/{$double->id}/object", ['tax_object_code' => $code], $this->headers)->assertStatus(422);
        }

        TaxProfile::query()->update(['nitku' => null]);
        $this->slip(['rule_code' => 'pph_23.rent']);
        $data = $this->month();
        $this->assertNull($data['file']);
        $this->assertCount(1, $data['company_issues']);
        $this->assertSame([], $data['slips'][2]['issues']);
    }

    /** @return array<string,mixed> */
    private function month(): array
    {
        return $this->getJson('/api/tax/withholdings/2026-12/coretax', $this->headers)->assertOk()->json('data');
    }

    /** @return list<string> */
    private function names(SimpleXMLElement $element): array
    {
        return array_values(array_unique(array_map(fn (SimpleXMLElement $child): string => $child->getName(), iterator_to_array($element->children(), false))));
    }

    /** @param  array<string,mixed>  $values */
    private function slip(array $values = []): TaxWithholding
    {
        return TaxWithholding::query()->create($values + [
            'direction' => 'made', 'tax_type' => 'pph_23', 'rule_code' => 'pph_23.service', 'rule_name' => 'Jasa', 'contact_name' => 'CV Angkut', 'contact_tax_number' => '3171234567890123',
            'withheld_on' => '2026-12-10', 'period' => '2026-12', 'base_amount' => 1000000, 'rate' => 2, 'tax_amount' => 20000, 'source_type' => 'cash_payment', 'source_id' => 1, 'source_number' => 'KK-1', 'status' => 'posted',
        ]);
    }
}
