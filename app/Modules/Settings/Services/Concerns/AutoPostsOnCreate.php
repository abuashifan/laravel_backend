<?php

namespace App\Modules\Settings\Services\Concerns;

use App\Modules\Settings\Services\CompanySettingService;

/**
 * Aturan auto post dokumen kas & bank dan mutasi stok manual, sama dengan dokumen penjualan dan
 * pembelian (`HandlesSalesDocuments`, `HandlesPurchaseDocuments`): langsung
 * terposting hanya di mode "Sederhana — Auto Post" tanpa kewajiban persetujuan.
 */
trait AutoPostsOnCreate
{
    private function shouldAutoPostOnCreate(): bool
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            return false;
        }

        $workflow = app(CompanySettingService::class)->getOrCreateAccountingSetting($company);

        return ! (bool) $workflow->approval_enabled
            && $workflow->transaction_workflow_mode === 'simple_auto_post'
            && (bool) $workflow->auto_post_transactions;
    }
}
