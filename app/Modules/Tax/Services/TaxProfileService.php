<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\Tax\Models\TaxProfile;
use App\Shared\AccountMapping\AccountMappingModule;
use App\Shared\AccountMapping\AccountMappingRequirement;
use App\Shared\AccountMapping\AccountMappingService;
use App\Shared\Models\Company;
use App\Shared\Subscription\PlanOwnerResolver;
use App\Shared\Subscription\PlanPermissionResolver;
use App\Shared\Subscription\SubscriptionService;
use App\Shared\Subscription\UpgradeLinkBuilder;

class TaxProfileService
{
    public const PRODUCT = 'tax';

    public function __construct(
        private readonly PlanOwnerResolver $owners,
        private readonly PlanPermissionResolver $planPermissions,
        private readonly SubscriptionService $subscriptions,
        private readonly UpgradeLinkBuilder $links,
        private readonly AccountMappingService $mappings,
    ) {}

    /** @return array<string, mixed> */
    public function payload(Company $company): array
    {
        return [
            'addon' => $this->addon($company),
            'profile' => $this->profile(),
            'company_tax_number' => $company->tax_number,
            'accounts' => $this->accounts(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function update(array $data): TaxProfile
    {
        $profile = $this->profile();
        $profile->fill($data)->save();

        return $profile;
    }

    public function profile(): TaxProfile
    {
        return TaxProfile::query()->first()
            ?? new TaxProfile(array_fill_keys((new TaxProfile)->getFillable(), null));
    }

    /**
     * `active` mengikuti gerbang izin yang sama dengan endpoint tulis, jadi layar
     * tidak pernah menawarkan sesuatu yang akan ditolak server.
     *
     * @return array<string, mixed>
     */
    private function addon(Company $company): array
    {
        $owner = $this->owners->ownerOf($company);
        $summary = $owner ? $this->subscriptions->summaryFor($owner, self::PRODUCT) : null;

        return [
            'active' => $this->planPermissions->allows($company, 'tax.profile.edit'),
            'state' => $summary['state'] ?? SubscriptionService::STATE_NONE,
            'is_trial' => $summary['is_trial'] ?? false,
            'ends_at' => $summary['ends_at'] ?? null,
            'days_remaining' => $summary['days_remaining'] ?? null,
            'contact_url' => $this->links->addonLinkFor($company, self::PRODUCT),
        ];
    }

    /** @return list<array{key:string, label:string, account_code:?string, account_name:?string}> */
    private function accounts(): array
    {
        $stored = AccountMapping::query()->with('account')
            ->where('module', AccountMappingModule::TAX)
            ->get()
            ->keyBy('mapping_key');

        return array_map(fn (AccountMappingRequirement $requirement): array => [
            'key' => $requirement->key,
            'label' => $requirement->label,
            'account_code' => $stored->get($requirement->key)?->account?->account_code,
            'account_name' => $stored->get($requirement->key)?->account?->account_name,
        ], $this->mappings->requirementsForModule(AccountMappingModule::TAX));
    }
}
