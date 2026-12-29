<?php

namespace Tests\Feature\Settings;

use App\Shared\Models\CompanyModuleSetting;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Daftar PPN beserta tarif bertanggal di Pengaturan Perusahaan.
 */
class TaxSettingTest extends SalesTestCase
{
    public function test_new_company_starts_with_ppn_and_reports_its_pkp_status(): void
    {
        $ctx = $this->setUpTenant();

        $data = $this->getJson('/api/settings/taxes', $ctx['headers'])->assertOk()->json('data');
        $this->assertFalse($data['is_taxable_company']);
        $this->assertSame('PPN', $data['taxes'][0]['name']);
        $this->assertTrue($data['taxes'][0]['is_default']);
        $this->assertSame('2022-04-01', $data['taxes'][0]['rates'][0]['effective_from']);
        $this->assertEquals(11, $data['taxes'][0]['rates'][0]['rate']);

        $this->patchJson('/api/settings/company/modules', ['tax_enabled' => true], $ctx['headers'])->assertOk();
        $this->assertTrue((bool) CompanyModuleSetting::query()->where('company_id', $ctx['company']->id)->value('tax_enabled'));
        $this->getJson('/api/settings/taxes', $ctx['headers'])->assertJsonPath('data.is_taxable_company', true);
    }

    public function test_rates_can_be_added_and_removed_but_never_all_of_them(): void
    {
        $ctx = $this->setUpTenant();
        $id = $this->postJson('/api/settings/taxes', ['name' => 'PPN Khusus', 'rate' => 1.1, 'effective_from' => '2026-01-01'], $ctx['headers'])
            ->assertCreated()->assertJsonPath('data.is_default', false)->json('data.id');
        $this->postJson('/api/settings/taxes', ['name' => 'PPN Khusus', 'rate' => 1, 'effective_from' => '2026-01-01'], $ctx['headers'])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $url = '/api/settings/taxes/'.$id.'/rates';
        $this->postJson($url, ['rate' => 101, 'effective_from' => '2027-01-01'], $ctx['headers'])->assertStatus(422)->assertJsonValidationErrors(['rate']);
        $this->postJson($url, ['rate' => 1.2, 'effective_from' => '2026-01-01'], $ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'TAX_RATE_DATE_EXISTS');
        $rates = $this->postJson($url, ['rate' => 1.2, 'effective_from' => '2027-01-01'], $ctx['headers'])->assertOk()->json('data.rates');
        $this->assertSame(['2027-01-01', '2026-01-01'], array_column($rates, 'effective_from'));

        $this->deleteJson($url.'/'.$rates[0]['id'], [], $ctx['headers'])->assertOk()->assertJsonCount(1, 'data.rates');
        $this->deleteJson($url.'/'.$rates[1]['id'], [], $ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'TAX_NEEDS_A_RATE');
    }

    /** Jenis PPN dipilih di produk: semuanya langsung tersedia, dan bawaannya tetap PPN biasa. */
    public function test_all_kinds_are_available_and_the_default_is_fixed(): void
    {
        $ctx = $this->setUpTenant();
        $taxes = $this->getJson('/api/settings/taxes', $ctx['headers'])->assertOk()->json('data.taxes');
        $this->assertSame(['PPN' => true, 'PPN Barang Mewah' => true, 'PPN LPG 3 kg' => true], array_column($taxes, 'is_active', 'name'));

        $this->patchJson('/api/settings/taxes/'.$taxes[0]['id'], ['is_active' => false], $ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'DEFAULT_TAX_MUST_BE_ACTIVE');
        $this->patchJson('/api/settings/taxes/'.$taxes[1]['id'], ['is_default' => true, 'is_active' => false], $ctx['headers'])->assertOk()
            ->assertJsonPath('data.is_default', false)->assertJsonPath('data.is_active', false);
    }

    public function test_members_without_settings_permission_can_read_but_not_change(): void
    {
        $ctx = $this->setUpTenant('noaccess');
        $id = $this->getJson('/api/settings/taxes', $ctx['headers'])->assertOk()->json('data.taxes.0.id');
        $this->postJson('/api/settings/taxes', ['name' => 'X', 'rate' => 1, 'effective_from' => '2026-01-01'], $ctx['headers'])->assertForbidden();
        $this->patchJson('/api/settings/taxes/'.$id, ['name' => 'X'], $ctx['headers'])->assertForbidden();
        $this->postJson('/api/settings/taxes/'.$id.'/rates', ['rate' => 1, 'effective_from' => '2026-01-01'], $ctx['headers'])->assertForbidden();
    }
}
