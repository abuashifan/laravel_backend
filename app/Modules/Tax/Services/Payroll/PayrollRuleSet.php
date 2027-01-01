<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\Tax\Models\TaxBracket;
use App\Modules\Tax\Models\TaxRule;
use App\Modules\Tax\Services\TaxRuleCatalog;
use App\Shared\Exceptions\ApiException;
use Illuminate\Support\Collection;

/** PTKP, biaya jabatan, dan tabel tarif PPh 21 yang berlaku pada satu tanggal. */
class PayrollRuleSet
{
    private const CATEGORIES = ['TK/0' => 'a', 'TK/1' => 'a', 'K/0' => 'a', 'TK/2' => 'b', 'TK/3' => 'b', 'K/1' => 'b', 'K/2' => 'b', 'K/3' => 'c'];

    /**
     * @param  Collection<string,TaxRule>  $rules  per kode
     * @param  Collection<string,Collection<int,TaxBracket>>  $brackets  per kode, dari lapisan terendah
     */
    private function __construct(private readonly Collection $rules, private readonly Collection $brackets) {}

    public static function on(TaxRuleCatalog $catalog, string $date): self
    {
        $brackets = TaxBracket::query()->whereDate('effective_from', '<=', $date)->orderBy('above')->get()->groupBy('code')
            ->map(function (Collection $rows): Collection {
                $latest = $rows->max(fn (TaxBracket $row): string => $row->effective_from->toDateString());

                return $rows->filter(fn (TaxBracket $row): bool => $row->effective_from->toDateString() === $latest)->values();
            });
        if (! $brackets->has('ter_monthly_a')) {
            throw ApiException::make('TAX_RULES_UNAVAILABLE', 'PPh 21 sebelum Januari 2024 memakai cara hitung lama yang tidak tersedia di Finlite.', 422);
        }

        return new self($catalog->on($date)->where('category', 'pph_21')->keyBy('code'), $brackets);
    }

    public function value(string $code): float
    {
        return $this->rules->get("pph_21.{$code}")?->value
            ?? throw ApiException::make('TAX_RULES_UNAVAILABLE', "Aturan pajak {$code} belum tersedia.", 422);
    }

    /** @return Collection<int,TaxRule> */
    public function rules(): Collection
    {
        return $this->rules->values();
    }

    /** PTKP setahun, misalnya K/2 = diri sendiri + kawin + 2 tanggungan. */
    public function ptkp(string $status): float
    {
        [$marital, $dependents] = explode('/', $status);

        return $this->value('ptkp_self') + ($marital === 'K' ? $this->value('ptkp_married') : 0.0) + (int) $dependents * $this->value('ptkp_dependent');
    }

    /** Kategori tarif efektif bulanan: A, B, atau C. */
    public static function category(string $status): string
    {
        return strtoupper(self::CATEGORIES[$status]);
    }

    /** Tarif efektif: seluruh penghasilan kena satu tarif, sesuai barisnya di tabel. */
    public function effective(string $table, float $amount): TaxBracket
    {
        return $this->brackets->get($table)->first(fn (TaxBracket $row): bool => $row->up_to === null || $amount <= $row->up_to);
    }

    /**
     * Tarif Pasal 17: tiap lapisan kena tarifnya sendiri.
     *
     * @return list<array{amount:float,rate:float,tax:float}>
     */
    public function progressive(float $amount): array
    {
        $layers = [];
        foreach ($this->brackets->get('pasal_17') as $row) {
            if ($amount <= $row->above) {
                break;
            }
            $part = min($amount, $row->up_to ?? $amount) - $row->above;
            $layers[] = ['amount' => round($part, 2), 'rate' => $row->rate, 'tax' => round($part * $row->rate / 100, 2)];
        }

        return $layers;
    }
}
