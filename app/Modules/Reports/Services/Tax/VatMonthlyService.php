<?php

namespace App\Modules\Reports\Services\Tax;

use App\Shared\Models\CompanyModuleSetting;
use App\Shared\Tenant\TenantContext;

/** PPN per bulan dari laporan PPN Keluaran dan PPN Masukan, untuk Kalender Pajak. */
class VatMonthlyService
{
    public function __construct(
        private readonly OutputVatReportService $output,
        private readonly InputVatReportService $input,
        private readonly TenantContext $tenantContext,
    ) {}

    /** Perusahaan PKP, jadi wajib melaporkan PPN setiap bulan. */
    public function isTaxableCompany(): bool
    {
        return (bool) CompanyModuleSetting::query()->where('company_id', $this->tenantContext->company()?->id)->value('tax_enabled');
    }

    /**
     * Bulan yang punya transaksi ber-PPN dalam satu tahun.
     *
     * @return array<string,array{output:float,input:float}> kunci YYYY-MM
     */
    public function year(int $year): array
    {
        $filter = ['start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31"];
        $months = [];
        foreach ([['output', 'invoice_date', $this->output->getReport($filter)], ['input', 'bill_date', $this->input->getReport($filter)]] as [$side, $date, $report]) {
            foreach ($report['rows'] as $row) {
                $period = substr($row[$date], 0, 7);
                $months[$period] ??= ['output' => 0.0, 'input' => 0.0];
                $months[$period][$side] = round($months[$period][$side] + $row['ppn'], 2);
            }
        }
        ksort($months);

        return $months;
    }
}
