<?php

namespace App\Modules\Tax\Services;

use App\Modules\Tax\Models\TaxRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TaxRuleCatalog
{
    /**
     * Aturan yang berlaku pada satu tanggal: baris terbaru per kode.
     *
     * @return Collection<int, TaxRule>
     */
    public function on(string $date): Collection
    {
        return TaxRule::query()
            ->whereDate('effective_from', '<=', $date)
            ->orderBy('id')
            ->get()
            ->groupBy('code')
            ->map(fn (Collection $versions): TaxRule => $versions->sortByDesc('effective_from')->first())
            ->sortBy('id')
            ->values();
    }

    /** Batas setor bulan berikutnya. Sabtu dan Minggu digeser ke Senin; hari libur nasional tidak diketahui sistem. */
    public function dueDate(string $period, int $day): string
    {
        $date = Carbon::parse("{$period}-01")->addMonthNoOverflow()->setDay($day);
        while ($date->isWeekend()) {
            $date->addDay();
        }

        return $date->toDateString();
    }
}
