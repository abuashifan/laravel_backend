<?php

namespace App\Modules\Tax\Services;

use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxRule;

/**
 * Syarat memakai skema final yang bisa diperiksa dari data. Hasilnya peringatan, bukan larangan: status sebenarnya
 * ditentukan kantor pajak, dan sebagian syarat tidak terlihat dari pembukuan.
 */
class UmkmEligibility
{
    private const ENTITY_LABELS = [
        'individual' => 'orang pribadi', 'sole_company' => 'PT perorangan', 'cooperative' => 'koperasi',
        'partnership' => 'CV atau firma', 'company' => 'PT', 'other' => 'BUMDes, yayasan, dan bentuk lain',
    ];

    public function __construct(private readonly UmkmTaxCalculator $calculator) {}

    /**
     * @param  float|null  $previousTurnover  null = tidak diketahui
     * @return list<array{level:string,text:string,source:string}>
     */
    public function check(TaxProfile $profile, int $year, ?float $previousTurnover, float $currentTurnover): array
    {
        $rules = $this->calculator->rules("{$year}-12");
        $max = $rules['max_turnover'] ?? null;
        $notes = [];
        $add = function (string $level, string $text, string $source) use (&$notes): void {
            $notes[] = ['level' => $level, 'text' => $text, 'source' => $source];
        };

        if ($entity = $this->entityNote($profile, $year, $rules)) {
            $add(...$entity);
        }

        if ($max) {
            $limit = $this->rupiah($max->value);
            if ($previousTurnover === null) {
                if ($profile->registered_year === null || $profile->registered_year < $year) {
                    $add('check', 'Omzet tahun '.($year - 1)." belum diketahui. Isi di Pengaturan Omzet, karena skema ini hanya boleh dipakai bila omzet tahun lalu tidak lebih dari {$limit}.", 'PP 20/2026 Pasal 57-58');
                }
            } elseif ($previousTurnover > $max->value) {
                $add('warning', 'Omzet tahun '.($year - 1)." di atas {$limit}. Biasanya tahun {$year} sudah harus memakai tarif umum (dari laba), dan tidak bisa kembali ke 0,5%.", 'PP 20/2026 Pasal 57');
            }
            if ($currentTurnover > $max->value) {
                $add('info', "Omzet tahun ini sudah lewat {$limit}. Tarif 0,5% tetap dipakai sampai Desember {$year}, lalu tarif umum mulai Januari ".($year + 1).'.', 'PP 55/2022 Pasal 61');
            }
        }

        if ($profile->entity_type === 'individual') {
            $add('info', 'Skema ini tidak berlaku untuk pekerjaan bebas, misalnya dokter, akuntan, konsultan, pembuat konten, perantara, dan agen asuransi. Omzet untuk batas setahun dihitung bersama suami/istri dan PT perorangan milik sendiri.', 'PP 20/2026 Pasal 56 dan 58');
        } elseif ($profile->entity_type === 'sole_company') {
            $add('info', 'Skema ini tidak berlaku bila PT perorangan menjual jasa yang sejenis dengan pekerjaan bebas pemiliknya. Omzet untuk batas setahun dihitung bersama pemiliknya, suami/istrinya, dan PT perorangan lain milik mereka.', 'PP 20/2026 Pasal 57 dan 58');
        }

        return $notes;
    }

    /**
     * @param  array<string,TaxRule>  $rules
     * @return array{string,string,string}|null
     */
    private function entityNote(TaxProfile $profile, int $year, array $rules): ?array
    {
        $entity = (string) $profile->entity_type;
        $label = self::ENTITY_LABELS[$entity] ?? $entity;
        $term = $rules['years_'.$entity] ?? null;
        $allowed = in_array($entity, $rules['rate']->conditions['entity_types'] ?? [], true);
        if ($allowed && $term === null) {
            return null;
        }
        if ($term === null) {
            return ['warning', "Skema final tidak lagi tersedia untuk {$label}.", $rules['rate']->source ?? ''];
        }
        if ($profile->registered_year === null) {
            return ['check', "Untuk {$label}, skema final hanya boleh selama ".(int) $term->value.' tahun pajak. Isi tahun terdaftar NPWP di Profil Pajak supaya sisa waktunya bisa dihitung.', $term->source];
        }

        // BUMDes yang sudah terdaftar sebelum PP 55/2022 dihitung sejak 2022 (Pasal 59 ayat 2 huruf b).
        $first = $entity === 'other' ? max((int) $profile->registered_year, 2022) : (int) $profile->registered_year;
        $last = $first + (int) $term->value - 1;
        $source = $term->source;
        $extended = $rules['cooperative_until'] ?? null;
        if ($entity === 'cooperative' && $extended && $last >= 2024 && $last < $extended->value) {
            [$last, $source] = [(int) $extended->value, $extended->source];
        }

        if ($year > $last) {
            return ['warning', "Untuk {$label} yang terdaftar tahun {$profile->registered_year}, skema final biasanya berakhir tahun {$last}. Tahun {$year} memakai tarif umum (dari laba).", $source];
        }
        if (! $allowed) {
            return ['check', "Skema final untuk {$label} sudah dihapus sejak 22 April 2026. Yang terdaftar sebelum tanggal itu boleh meneruskan sampai jangka waktunya habis, menurut data Anda tahun {$last}.", $source];
        }

        return ['info', "Untuk {$label}, skema final boleh dipakai paling lama sampai tahun pajak {$last}.", $source];
    }

    private function rupiah(float $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }
}
