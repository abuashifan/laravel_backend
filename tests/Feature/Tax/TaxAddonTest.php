<?php

namespace Tests\Feature\Tax;

use App\Shared\Models\Company;
use App\Shared\Models\Plan;
use App\Shared\Models\Subscription;
use App\Shared\Models\User;
use App\Shared\Subscription\PlanPermissionResolver;
use App\Shared\Subscription\SubscriptionService;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journal\JournalTestCase;

/** Modul Pajak, Fase 0: gerbang add-on, profil pajak, dan katalog aturan. */
class TaxAddonTest extends JournalTestCase
{
    private const PROFILE = [
        'entity_type' => 'individual',
        'registered_year' => 2024,
        'income_tax_scheme' => 'final',
        'nitku' => '0123456789012345000000',
        'signer_name' => 'Budi',
        'signer_position' => 'Pemilik',
        'signer_tax_number' => '3171234567890123',
    ];

    private User $owner;

    private Company $company;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $ctx = $this->setUpTenant(role: 'owner');
        [$this->owner, $this->company, $this->headers] = [$ctx['user'], $ctx['company'], $ctx['headers']];
        $this->seedTierPlans();
        $this->enforcePlanFeatures();
    }

    /** Keputusan pemilik produk: tidak ada paket yang sudah termasuk, dan berlaku juga untuk owner. */
    #[DataProvider('accountingPlans')]
    public function test_no_accounting_plan_includes_the_addon(string $planCode): void
    {
        $this->owner->forceFill(['plan_id' => Plan::query()->where('code', $planCode)->value('id')])->save();

        $this->getJson('/api/tax/profile', $this->headers)->assertOk()
            ->assertJsonPath('data.addon.active', false)
            ->assertJsonPath('data.addon.state', 'none');
        $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)
            ->assertForbidden()->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
    }

    /** @return array<string, array{string}> */
    public static function accountingPlans(): array
    {
        return ['basic' => ['basic'], 'pro' => ['pro'], 'enterprise' => ['enterprise'], 'custom' => ['custom']];
    }

    public function test_the_addon_opens_the_profile_on_the_cheapest_plan(): void
    {
        $this->owner->forceFill(['plan_id' => Plan::query()->where('code', 'basic')->value('id')])->save();
        $this->buy('tax');

        $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)->assertOk()
            ->assertJsonPath('data.addon.active', true)
            ->assertJsonPath('data.profile.entity_type', 'individual')
            ->assertJsonPath('data.profile.nitku', '0123456789012345000000');
        $this->putJson('/api/tax/profile', [...self::PROFILE, 'income_tax_scheme' => 'general'], $this->headers)->assertOk();

        $this->getJson('/api/tax/profile', $this->headers)->assertOk()
            ->assertJsonPath('data.profile.income_tax_scheme', 'general');
        $this->getJson('/api/auth/permissions', $this->headers)->assertOk()
            ->assertJsonFragment(['tax_income']);
        // Fitur paketnya sendiri tidak ikut hilang atau bertambah.
        $this->assertContains('fixed_assets', app(PlanPermissionResolver::class)->featuresFor($this->company));
        $this->assertNotContains('budgeting', app(PlanPermissionResolver::class)->featuresFor($this->company));
    }

    public function test_an_expired_addon_only_closes_writing(): void
    {
        $this->owner->forceFill(['password' => 'password123', 'status' => 'active'])->save();
        app(SubscriptionService::class)->subscribe($this->owner, Plan::query()->where('code', 'pro')->firstOrFail(), 'yearly');
        $this->buy('tax');
        $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)->assertOk();

        // Tenggang masih boleh menulis.
        Subscription::query()->where('product', 'tax')->update(['ends_at' => now()->subDays(3)]);
        app(PlanPermissionResolver::class)->flush();
        $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)->assertOk();

        Subscription::query()->where('product', 'tax')->update(['ends_at' => now()->subDays(8)]);
        app(PlanPermissionResolver::class)->flush();
        $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)->assertForbidden();
        $this->getJson('/api/tax/profile', $this->headers)->assertOk()
            ->assertJsonPath('data.addon.state', 'expired')
            ->assertJsonPath('data.profile.signer_name', 'Budi');

        // Add-on yang habis tidak mencabut login, juga setelah penyapuan harian.
        $token = $this->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'password123'])->assertOk();
        $this->assertNotEmpty($token->json('data.token'));
        $this->artisan('subscriptions:sweep')->assertSuccessful();
        $this->assertGreaterThan(0, $this->owner->tokens()->count());
    }

    public function test_other_products_do_not_open_the_tax_feature(): void
    {
        // Sekalipun paket Kasir suatu saat memuat kunci yang sama.
        Plan::query()->where('code', 'pos')->update(['features' => json_encode(['tax_income'])]);
        $this->buy('pos');
        $this->buy('gudang');

        $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)->assertForbidden();
    }

    public function test_one_purchase_covers_every_company_of_the_client(): void
    {
        $this->buy('tax');
        $resolver = app(PlanPermissionResolver::class);
        $second = $this->companyOwnedBy($this->owner);
        $stranger = $this->companyOwnedBy(User::factory()->create());

        $this->assertTrue($resolver->allows($this->company, 'tax.profile.edit'));
        $this->assertTrue($resolver->allows($second, 'tax.profile.edit'));
        $this->assertFalse($resolver->allows($stranger, 'tax.profile.edit'));
    }

    public function test_profile_rejects_wrong_identities(): void
    {
        $this->buy('tax');

        $this->putJson('/api/tax/profile', [
            'entity_type' => 'cv', 'income_tax_scheme' => 'x', 'nitku' => '123', 'signer_tax_number' => '12', 'registered_year' => 1900,
        ], $this->headers)->assertStatus(422)
            ->assertJsonValidationErrors(['entity_type', 'income_tax_scheme', 'nitku', 'signer_tax_number', 'registered_year']);
    }

    public function test_rules_follow_the_date(): void
    {
        $entities = fn (string $date): array => collect($this->getJson('/api/tax/rules?date='.$date, $this->headers)->assertOk()->json('data'))
            ->firstWhere('code', 'pph_final_umkm.rate')['conditions']['entity_types'];

        $this->assertContains('partnership', $entities('2026-04-21'));
        $this->assertSame(['individual', 'sole_company', 'cooperative'], $entities('2026-04-22'));

        $today = $this->getJson('/api/tax/rules', $this->headers)->assertOk()->json('data');
        $this->assertSame(count($today), count(array_unique(array_column($today, 'code'))));
        $this->assertEquals(2, collect($today)->firstWhere('code', 'pph_23.service')['value']);
    }

    public function test_upgrade_link_names_the_addon(): void
    {
        config(['services.support.whatsapp_number' => '628123']);

        $url = $this->putJson('/api/tax/profile', self::PROFILE, $this->headers)->assertForbidden()->json('meta.upgrade_url');
        $this->assertStringContainsString(rawurlencode('mengaktifkan Add-on Pajak'), (string) $url);
        $this->getJson('/api/tax/profile', $this->headers)->assertJsonPath('data.addon.contact_url', $url);
    }

    public function test_contact_keeps_its_tax_identity(): void
    {
        $contact = $this->postJson('/api/master-data/contacts', [
            'name' => 'CV Bangun', 'is_supplier' => true, 'tax_number' => '3171234567890123',
            'tax_id_type' => 'nik', 'construction_certificate' => 'small',
        ], $this->headers)->assertCreated()
            ->assertJsonPath('data.tax_id_type', 'nik')
            ->assertJsonPath('data.construction_certificate', 'small')->json('data');

        $this->patchJson('/api/master-data/contacts/'.$contact['id'], ['construction_certificate' => 'besar'], $this->headers)->assertStatus(422);
    }

    private function buy(string $product): void
    {
        $plan = Plan::query()->where('code', $product)->firstOrFail();
        app(SubscriptionService::class)->subscribe($this->owner, $plan, 'monthly', Carbon::now());
        app(PlanPermissionResolver::class)->flush();
        Sanctum::actingAs($this->owner, ['*']);
    }
}
