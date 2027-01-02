<?php

namespace App\Modules\Reports\Services;

use App\Modules\MasterData\Models\Department;
use Illuminate\Support\Facades\DB;

/**
 * Arus Kas Langsung per Departemen.
 *
 * Sama dengan CashFlowDirectService (kas aktual, dirinci per akun lawan dan
 * seksi), ditambah kolom per departemen. Jumlah semua kolom departemen SELALU
 * sama dengan angka laporan tanpa pemisahan.
 *
 * Departemen sebuah arus kas ditentukan begini:
 *  1. Baris akun lawan yang punya departemen sendiri (mis. Penerimaan/Pengeluaran
 *     Kas langsung) memakai departemen itu.
 *  2. Pelunasan faktur/tagihan (sales_receipt, vendor_payment) dan pengembalian
 *     dana retur mengikuti BARIS faktur/tagihan/retur: kas dibagi sesuai porsi
 *     nilai tiap baris ke departemennya.
 *  3. Sisanya (uang muka yang belum dialokasikan, transfer kas, dsb.) masuk
 *     "Tanpa departemen".
 */
class CashFlowDepartmentService extends CashFlowDirectService
{
    public const NONE = CashFlowAllocation::NO_DEPARTMENT;

    /**
     * @param  array{start_date:string, end_date:string, department_id?:int|null}  $filters
     * @return array<string,mixed>
     */
    public function getDepartmentReport(array $filters): array
    {
        $start = (string) $filters['start_date'];
        $end = (string) $filters['end_date'];
        $onlyDept = ! empty($filters['department_id']) ? (string) (int) $filters['department_id'] : null;

        $filterOut = ['start_date' => $start, 'end_date' => $end, 'department_id' => $onlyDept === null ? null : (int) $onlyDept];

        $cashAccounts = $this->getCashAccounts();
        if ($cashAccounts === []) {
            return [
                'valid' => true,
                'filter' => $filterOut,
                'summary' => $this->emptySummary(),
                'departments' => [],
                'sections' => [],
                'notes' => ['no_cash_accounts' => true],
            ];
        }

        $cashAccountIds = array_map(fn ($a) => (int) $a['account_id'], $cashAccounts);
        $summary = $this->buildSummary([], $cashAccounts, $start, $end);

        /** @var array<string,array<string,mixed>> $lines */
        $lines = [];
        $this->collect($lines, $cashAccountIds, $start, $end);

        // Saring ke satu departemen bila diminta.
        $deptTotals = [];
        foreach ($lines as $key => &$line) {
            if ($onlyDept !== null) {
                $line['by_department'] = array_intersect_key($line['by_department'], [$onlyDept => true]);
            }
            foreach ($line['by_department'] as $dk => $v) {
                $deptTotals[$dk]['cash_in'] = ($deptTotals[$dk]['cash_in'] ?? 0.0) + $v['cash_in'];
                $deptTotals[$dk]['cash_out'] = ($deptTotals[$dk]['cash_out'] ?? 0.0) + $v['cash_out'];
            }
            $line['cash_in'] = array_sum(array_column($line['by_department'], 'cash_in'));
            $line['cash_out'] = array_sum(array_column($line['by_department'], 'cash_out'));
            if ($line['by_department'] === [] || (abs((float) $line['cash_in']) < 0.005 && abs((float) $line['cash_out']) < 0.005)) {
                unset($lines[$key]);
            }
        }
        unset($line);

        $sections = $this->groupIntoDepartmentSections($lines);
        $departments = $this->departmentColumns(array_keys($deptTotals));

        $summaryByDept = [];
        foreach ($departments as $d) {
            $in = $deptTotals[$d['key']]['cash_in'] ?? 0.0;
            $out = $deptTotals[$d['key']]['cash_out'] ?? 0.0;
            $summaryByDept[$d['key']] = $this->amounts($in, $out);
        }
        $summary['by_department'] = $summaryByDept;

        return [
            'valid' => true,
            'filter' => $filterOut,
            'summary' => $summary,
            'departments' => $departments,
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<string,array<string,mixed>>  $lines
     * @param  int[]  $cashAccountIds
     */
    private function collect(array &$lines, array $cashAccountIds, string $start, string $end): void
    {
        $cashJes = $this->baseReportableCashLineQuery()
            ->whereIn('jel.account_id', $cashAccountIds)
            ->whereDate('je.journal_date', '>=', $start)
            ->whereDate('je.journal_date', '<=', $end)
            ->selectRaw('je.id as je_id, je.source_type, je.source_id, SUM(jel.debit) as total_debit, SUM(jel.credit) as total_credit')
            ->groupBy('je.id', 'je.source_type', 'je.source_id')
            ->get();

        if ($cashJes->isEmpty()) {
            return;
        }

        $jeIds = $cashJes->pluck('je_id')->all();

        $contraRows = DB::connection('tenant')->table('journal_entry_lines as jel')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('jel.journal_entry_id', $jeIds)
            ->whereNotIn('jel.account_id', $cashAccountIds)
            ->selectRaw('jel.journal_entry_id as je_id, jel.account_id, jel.department_id, coa.account_code, coa.account_name, '.CashFlowService::sectionSql().' as section, SUM(jel.debit + jel.credit) as weight, SUM(jel.debit) as debit_sum, SUM(jel.credit) as credit_sum')
            ->groupBy('jel.journal_entry_id', 'jel.account_id', 'jel.department_id', 'coa.account_code', 'coa.account_name', 'section')
            ->get();

        $contraByJe = [];
        foreach ($contraRows as $row) {
            $contraByJe[(int) $row->je_id][] = $row;
        }

        $shares = $this->lookThroughShares($cashJes);
        $purchases = CashFlowAllocation::purchaseRows($cashJes);

        foreach ($cashJes as $je) {
            $cashIn = (float) $je->total_debit;
            $cashOut = (float) $je->total_credit;
            $contras = $contraByJe[(int) $je->je_id] ?? [];

            if ($contras === []) {
                $this->add($lines, 'unclassified', null, 'Transfer Kas', null, [self::NONE => 1.0], $cashIn, $cashOut);

                continue;
            }

            $inShares = CashFlowAllocation::directionalShares($contras, 'in');
            $outShares = CashFlowAllocation::directionalShares($contras, 'out');
            $purchaseRows = $purchases[(int) $je->je_id] ?? [];
            $docShares = $shares[(int) $je->je_id] ?? [self::NONE => 1.0];

            foreach ($contras as $i => $c) {
                foreach (CashFlowAllocation::sections($je->source_type, (string) $c->section, $purchaseRows) as $section => $portion) {
                    $dept = match (true) {
                        $c->department_id !== null => [(string) (int) $c->department_id => 1.0],
                        $purchaseRows !== [] => CashFlowAllocation::departments($purchaseRows, $section),
                        default => $docShares,
                    };

                    $this->add(
                        $lines,
                        $section,
                        (int) $c->account_id,
                        $this->lineName($c, $section),
                        (string) $c->account_code,
                        $dept,
                        $cashIn * ($inShares[$i] ?? 0.0) * $portion,
                        $cashOut * ($outShares[$i] ?? 0.0) * $portion,
                    );
                }
            }
        }
    }

    /**
     * @param  array<string,array<string,mixed>>  $lines
     * @param  array<string,float>  $deptShares  kunci departemen => porsi (total 1)
     */
    private function add(array &$lines, string $section, ?int $accountId, string $name, ?string $code, array $deptShares, float $cashIn, float $cashOut): void
    {
        $key = $section.'|'.($accountId ?? 'x');
        $lines[$key] ??= [
            'section' => $section,
            'account_id' => $accountId,
            'account_code' => $code,
            'account_name' => $name,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'by_department' => [],
        ];
        foreach ($deptShares as $dk => $share) {
            $lines[$key]['by_department'][$dk]['cash_in'] = ($lines[$key]['by_department'][$dk]['cash_in'] ?? 0.0) + $cashIn * $share;
            $lines[$key]['by_department'][$dk]['cash_out'] = ($lines[$key]['by_department'][$dk]['cash_out'] ?? 0.0) + $cashOut * $share;
        }
    }

    /**
     * Porsi departemen per jurnal kas, ditelusuri dari dokumen sumbernya.
     *
     * @param  iterable<object>  $cashJes
     * @return array<int,array<string,float>> je_id => [kunci departemen => porsi]
     */
    protected function lookThroughShares(iterable $cashJes): array
    {
        $bySource = [];
        foreach ($cashJes as $je) {
            if ($je->source_type !== null && $je->source_id !== null && is_numeric($je->source_id)) {
                $bySource[(string) $je->source_type][(int) $je->source_id][] = (int) $je->je_id;
            }
        }

        $out = [];
        $handlers = [
            'sales_receipt' => fn (array $ids) => $this->receiptShares($ids, 'sales_receipts', 'sales_receipt_lines', 'sales_receipt_id', 'sales_invoice_id', 'sales_invoice_lines'),
            'sales_return_refund' => fn (array $ids) => $this->refundShares($ids, 'sales_return_refunds', 'sales_return_id', 'sales_return_lines', 'sales_invoice_id', 'sales_invoice_lines'),
        ];

        foreach ($handlers as $sourceType => $handler) {
            if (empty($bySource[$sourceType])) {
                continue;
            }
            $docShares = $handler(array_keys($bySource[$sourceType]));
            foreach ($bySource[$sourceType] as $docId => $jeIds) {
                if (! empty($docShares[$docId])) {
                    foreach ($jeIds as $jeId) {
                        $out[$jeId] = $docShares[$docId];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Penerimaan/pembayaran: porsi departemen dari baris faktur/tagihan yang dilunasi.
     *
     * @param  int[]  $docIds
     * @return array<int,array<string,float>>
     */
    private function receiptShares(array $docIds, string $docTable, string $lineTable, string $lineFk, string $targetCol, string $targetLineTable): array
    {
        $db = DB::connection('tenant');
        $allocations = []; // docId => [targetId => amount]

        foreach ($db->table($lineTable)->whereIn($lineFk, $docIds)->whereNotNull($targetCol)->get([$lineFk, $targetCol, 'amount']) as $row) {
            $allocations[(int) $row->{$lineFk}][(int) $row->{$targetCol}] = ($allocations[(int) $row->{$lineFk}][(int) $row->{$targetCol}] ?? 0.0) + (float) $row->amount;
        }

        // Dokumen lama tanpa baris: pakai faktur/tagihan di header.
        foreach ($db->table($docTable)->whereIn('id', $docIds)->whereNotNull($targetCol)->get(['id', $targetCol, 'amount']) as $row) {
            if (! isset($allocations[(int) $row->id])) {
                $allocations[(int) $row->id][(int) $row->{$targetCol}] = (float) $row->amount;
            }
        }

        $targetIds = [];
        foreach ($allocations as $perTarget) {
            foreach (array_keys($perTarget) as $tid) {
                $targetIds[$tid] = true;
            }
        }
        $weights = $this->departmentWeights($targetLineTable, $targetCol, array_keys($targetIds));

        $out = [];
        foreach ($allocations as $docId => $perTarget) {
            $acc = [];
            foreach ($perTarget as $targetId => $amount) {
                foreach ($this->normalise($weights[$targetId] ?? []) ?: [self::NONE => 1.0] as $dk => $share) {
                    $acc[$dk] = ($acc[$dk] ?? 0.0) + $amount * $share;
                }
            }
            $out[$docId] = $this->normalise($acc);
        }

        return $out;
    }

    /**
     * Pengembalian dana retur: porsi dari baris retur; cadangan dari baris faktur/tagihan.
     *
     * @param  int[]  $refundIds
     * @return array<int,array<string,float>>
     */
    private function refundShares(array $refundIds, string $refundTable, string $returnFk, string $returnLineTable, string $targetCol, string $targetLineTable): array
    {
        $db = DB::connection('tenant');
        $refunds = $db->table($refundTable)->whereIn('id', $refundIds)->get(['id', $returnFk, $targetCol]);

        $returnIds = $refunds->pluck($returnFk)->filter()->unique()->all();
        $returnWeights = [];
        foreach ($db->table($returnLineTable)->whereIn($returnFk, $returnIds)->selectRaw("$returnFk as owner_id, department_id, SUM(line_total) as w")->groupBy($returnFk, 'department_id')->get() as $row) {
            $returnWeights[(int) $row->owner_id][$row->department_id === null ? self::NONE : (string) (int) $row->department_id] = (float) $row->w;
        }
        $targetWeights = $this->departmentWeights($targetLineTable, $targetCol, $refunds->pluck($targetCol)->filter()->unique()->all());

        $out = [];
        foreach ($refunds as $r) {
            $w = $returnWeights[(int) $r->{$returnFk}] ?? [];
            if (array_sum($w) <= 0) {
                $w = $targetWeights[(int) $r->{$targetCol}] ?? [];
            }
            $out[(int) $r->id] = $this->normalise($w);
        }

        return $out;
    }

    /**
     * Nilai baris faktur/tagihan per departemen.
     *
     * @param  int[]  $targetIds
     * @return array<int,array<string,float>>
     */
    private function departmentWeights(string $lineTable, string $fk, array $targetIds): array
    {
        if ($targetIds === []) {
            return [];
        }
        $out = [];
        $rows = DB::connection('tenant')->table($lineTable)
            ->whereIn($fk, $targetIds)
            ->selectRaw("$fk as owner_id, department_id, SUM(line_total) as w")
            ->groupBy($fk, 'department_id')
            ->get();
        foreach ($rows as $row) {
            $out[(int) $row->owner_id][$row->department_id === null ? self::NONE : (string) (int) $row->department_id] = (float) $row->w;
        }

        return $out;
    }

    /**
     * @param  array<string,float>  $weights
     * @return array<string,float>
     */
    private function normalise(array $weights): array
    {
        $total = array_sum($weights);
        if ($total <= 0) {
            return [self::NONE => 1.0];
        }
        $out = [];
        foreach ($weights as $k => $w) {
            if ($w > 0) {
                $out[(string) $k] = $w / $total;
            }
        }

        return $out === [] ? [self::NONE => 1.0] : $out;
    }

    /**
     * @param  array<string,array<string,mixed>>  $lines
     * @return list<array<string,mixed>>
     */
    private function groupIntoDepartmentSections(array $lines): array
    {
        $bySection = [];
        foreach ($lines as $line) {
            $byDept = [];
            foreach ($line['by_department'] as $dk => $v) {
                $byDept[(string) $dk] = $this->amounts($v['cash_in'], $v['cash_out']);
            }
            $bySection[$line['section']][] = [
                'account_id' => $line['account_id'],
                'account_code' => $line['account_code'],
                'account_name' => $line['account_name'],
                ...$this->amounts((float) $line['cash_in'], (float) $line['cash_out']),
                'by_department' => $byDept,
            ];
        }

        $out = [];
        foreach (array_keys(self::SECTION_LABELS) as $sectionKey) {
            $sectionLines = $bySection[$sectionKey] ?? [];
            if ($sectionLines === []) {
                continue;
            }
            usort($sectionLines, fn ($a, $b) => abs($b['net']) <=> abs($a['net']));

            $subByDept = [];
            foreach ($sectionLines as $l) {
                foreach ($l['by_department'] as $dk => $v) {
                    $subByDept[$dk]['cash_in'] = ($subByDept[$dk]['cash_in'] ?? 0.0) + $v['cash_in'];
                    $subByDept[$dk]['cash_out'] = ($subByDept[$dk]['cash_out'] ?? 0.0) + $v['cash_out'];
                }
            }
            $subByDept = array_map(fn ($v) => $this->amounts($v['cash_in'], $v['cash_out']), $subByDept);

            $out[] = [
                'key' => $sectionKey,
                'label' => self::SECTION_LABELS[$sectionKey],
                'lines' => $sectionLines,
                'subtotal_net' => round((float) array_sum(array_column($sectionLines, 'net')), 2),
                'subtotal_by_department' => $subByDept,
            ];
        }

        return $out;
    }

    /**
     * @return array{cash_in:float,cash_out:float,net:float}
     */
    protected function amounts(float $in, float $out): array
    {
        return ['cash_in' => round($in, 2), 'cash_out' => round($out, 2), 'net' => round($in - $out, 2)];
    }

    /**
     * Kolom departemen yang punya aktivitas, urut kode; "Tanpa departemen" paling akhir.
     *
     * @param  list<string|int>  $keys
     * @return list<array{key:string,id:int|null,code:string|null,name:string}>
     */
    protected function departmentColumns(array $keys): array
    {
        $ids = array_values(array_filter(array_map('intval', array_filter($keys, fn ($k) => (string) $k !== self::NONE))));
        $depts = $ids === [] ? collect() : Department::query()->whereIn('id', $ids)->orderBy('code')->get(['id', 'code', 'name']);

        $cols = [];
        foreach ($depts as $d) {
            $cols[] = ['key' => (string) $d->id, 'id' => (int) $d->id, 'code' => (string) $d->code, 'name' => (string) $d->name];
        }
        if (in_array(self::NONE, array_map('strval', $keys), true)) {
            $cols[] = ['key' => self::NONE, 'id' => null, 'code' => null, 'name' => 'Tanpa departemen'];
        }

        return $cols;
    }
}
