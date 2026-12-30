<?php

namespace App\Modules\Reports\Services\Tax\Concerns;

use Illuminate\Support\Collection;

trait SumsVatRows
{
    /**
     * @param  Collection<int,array<string,mixed>>  $rows
     * @return array{dpp:float,ppn:float,total:float}
     */
    private function sums(Collection $rows): array
    {
        return array_map(fn (string $key): float => round((float) $rows->sum($key), 2) + 0.0, ['dpp' => 'dpp', 'ppn' => 'ppn', 'total' => 'total']);
    }
}
