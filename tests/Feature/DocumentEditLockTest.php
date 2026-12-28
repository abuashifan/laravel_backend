<?php

namespace Tests\Feature;

use App\Modules\Purchase\Models\VendorBill;
use App\Shared\Models\CompanyUser;
use App\Shared\Models\User;
use App\Shared\TransactionLifecycle\DocumentEditLockService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Purchase\PurchaseTestCase;

class DocumentEditLockTest extends PurchaseTestCase
{
    /** @var array<string,string> */
    private array $headers;

    private User $first;

    private User $second;

    private int $billId;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = $this->setUpTenant();
        $this->headers = $tenant['headers'];
        $this->first = $tenant['user'];
        $this->first->update(['name' => 'Ani']);
        $this->second = $this->member('owner', 'Budi');
        $this->seedPurchaseMappings();
        $this->as($this->first);
        $this->billId = (int) $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]), $this->headers)->assertStatus(201)->json('data.id');
    }

    public function test_second_user_is_read_only_until_the_form_is_closed(): void
    {
        $lock = $this->acquire($this->second, ['opening' => true]);
        $this->assertTrue($lock['held']);
        $this->assertNotNull($lock['version']);

        $other = $this->acquire($this->first, ['opening' => true]);
        $this->assertFalse($other['held']);
        $this->assertSame(['name' => 'Budi', 'is_self' => false], $other['holder']);

        // Tidak hanya simpan: posting dari daftar pun ditolak.
        foreach (['' => ['notes' => 'x'], '/approve' => []] as $path => $body) {
            $this->as($this->first)->patchJson('/api/purchase/bills/'.$this->billId.$path, $body, $this->headers)
                ->assertStatus(409)
                ->assertJsonPath('code', 'DOCUMENT_BEING_EDITED');
        }
        $this->as($this->first)->getJson('/api/purchase/bills/'.$this->billId, $this->headers)->assertOk();

        $this->as($this->second)->patchJson('/api/purchase/bills/'.$this->billId, ['notes' => 'dari Budi'], $this->headers + ['X-Edit-Lock' => $lock['token']])->assertOk();
        $this->postJson('/api/edit-locks/release', $this->document() + ['token' => $lock['token']], $this->headers)->assertOk();

        $this->assertTrue($this->acquire($this->first)['held']);
        $this->assertSame('dari Budi', VendorBill::query()->findOrFail($this->billId)->notes);
    }

    public function test_expired_lock_can_be_taken_and_the_old_form_can_no_longer_save(): void
    {
        $old = $this->acquire($this->first, ['opening' => true]);
        $this->travel(5)->minutes();

        $new = $this->acquire($this->second, ['opening' => true]);
        $this->assertTrue($new['held']);
        $this->postJson('/api/edit-locks/release', $this->document() + ['token' => $new['token']], $this->headers)->assertOk();

        $this->as($this->first)->patchJson('/api/purchase/bills/'.$this->billId, ['notes' => 'lama'], $this->headers + ['X-Edit-Lock' => $old['token']])
            ->assertStatus(409)
            ->assertJsonPath('code', 'EDIT_LOCK_LOST');
    }

    public function test_expired_lock_nobody_took_is_still_valid_for_its_owner(): void
    {
        $lock = $this->acquire($this->first, ['opening' => true]);
        $this->travel(20)->minutes();

        $this->as($this->first)->patchJson('/api/purchase/bills/'.$this->billId, ['notes' => 'ok'], $this->headers + ['X-Edit-Lock' => $lock['token']])->assertOk();
        $this->assertSame($lock['token'], $this->acquire($this->first, ['token' => $lock['token']])['token']);
    }

    public function test_same_user_opening_on_another_device_takes_over(): void
    {
        $old = $this->acquire($this->first, ['opening' => true]);
        $new = $this->acquire($this->first, ['opening' => true]);
        $this->assertTrue($new['held']);

        $this->assertSame(
            ['name' => 'Ani', 'is_self' => true],
            $this->acquire($this->first, ['token' => $old['token']])['holder'],
        );
        $this->as($this->first)->patchJson('/api/purchase/bills/'.$this->billId, ['notes' => 'x'], $this->headers + ['X-Edit-Lock' => $old['token']])
            ->assertStatus(409);
    }

    public function test_viewer_without_edit_permission_does_not_lock_the_form(): void
    {
        $viewer = $this->member('viewer', 'Citra');

        $this->assertFalse($this->acquire($viewer, ['opening' => true])['held']);
        $this->assertTrue($this->acquire($this->first, ['opening' => true])['held']);
    }

    public function test_every_lockable_resource_matches_a_table_and_its_edit_route(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());
        foreach (DocumentEditLockService::RESOURCES as $resource => [$table, $permission]) {
            $this->assertTrue(Schema::connection('tenant')->hasColumn($table, 'updated_at'), $table);
            $this->assertTrue($routes->contains(fn ($route): bool => preg_match('#^api/'.$resource.'/\{id\}(/counted)?$#', $route->uri()) === 1
                && array_intersect(['PATCH', 'PUT'], $route->methods()) !== []
                && in_array('permission:'.$permission, $route->gatherMiddleware(), true)), $resource);
        }
    }

    /** @return array<string,mixed> */
    private function acquire(User $user, array $extra = []): array
    {
        return $this->as($user)->postJson('/api/edit-locks', $this->document() + $extra, $this->headers)->assertOk()->json('data');
    }

    /** @return array<string,mixed> */
    private function document(): array
    {
        return ['resource' => 'purchase/bills', 'document_id' => $this->billId];
    }

    private function as(User $user): static
    {
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    private function member(string $role, string $name): User
    {
        $user = User::factory()->create(['status' => 'active', 'name' => $name]);
        CompanyUser::query()->create(['company_id' => $this->headers['X-Company-ID'], 'user_id' => $user->id, 'role' => $role, 'status' => 'active', 'joined_at' => now()]);

        return $user;
    }
}
