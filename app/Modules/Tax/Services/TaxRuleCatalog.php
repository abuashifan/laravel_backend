<?php

namespace App\Modules\Tax\Services;

use App\Modules\Tax\Models\TaxRule;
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
}
