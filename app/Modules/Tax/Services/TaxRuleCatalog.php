<?php

namespace App\Modules\Tax\Services;

use App\Modules\Tax\Models\NationalHoliday;
use App\Modules\Tax\Models\TaxRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TaxRuleCatalog
{
    /** @var array<string,true>|null */
    private ?array $holidays = null;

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

    /** Tenggat di bulan berikutnya, digeser ke hari kerja. Tanggal 31 berarti akhir bulan. */
    public function dueDate(string $period, int $day): string
    {
        $date = Carbon::parse("{$period}-01")->addMonthNoOverflow();

        return $this->workday($date->setDay(min($day, $date->daysInMonth)));
    }

    /** Sabtu, Minggu, libur nasional, dan cuti bersama mundur ke hari kerja berikutnya (PMK 81/2024 Pasal 100 dan 173). */
    public function workday(Carbon $date): string
    {
        while ($date->isWeekend() || isset($this->holidays()[$date->toDateString()])) {
            $date->addDay();
        }

        return $date->toDateString();
    }

    /** @return list<int> tahun yang hari liburnya sudah tercatat */
    public function holidayYears(): array
    {
        return array_values(array_unique(array_map(fn (string $date): int => (int) substr($date, 0, 4), array_keys($this->holidays()))));
    }

    /** @return array<string,true> */
    private function holidays(): array
    {
        return $this->holidays ??= NationalHoliday::query()->orderBy('date')->get()->mapWithKeys(fn (NationalHoliday $day): array => [$day->date->toDateString() => true])->all();
    }
}
