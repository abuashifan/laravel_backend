<?php

/**
 * Kode objek pajak PPh 21 yang dipakai Finlite (Lampiran PER-11/PJ/2025).
 * Pegawai mengikuti cara dibayarnya; bukan pegawai dipilih pengguna menurut jenis jasanya.
 */
return [
    'permanent' => '21-100-01',
    'monthly' => '21-100-35',
    'daily' => '21-100-24',
    'daily_above_limit' => '21-100-30',
    'non_employee_default' => '21-100-20',
    'non_employee' => [
        '21-100-20' => 'Jasa lain di segala bidang',
        '21-100-07' => 'Tenaga ahli (pengacara, akuntan, arsitek, dokter, konsultan, notaris, penilai, aktuaris)',
        '21-100-18' => 'Penasihat, pengajar, pelatih, penceramah, penyuluh, moderator',
        '21-100-19' => 'Pengarang, peneliti, penerjemah',
        '21-100-21' => 'Agen iklan',
        '21-100-22' => 'Pengawas atau pengelola proyek',
        '21-100-23' => 'Pembawa pesanan, pencari langganan, atau perantara',
        '21-100-06' => 'Petugas penjaja barang dagangan',
        '21-100-05' => 'Agen asuransi',
        '21-100-04' => 'Distributor pemasaran berjenjang atau penjualan langsung',
        '21-100-33' => 'Pemain musik, pembawa acara, artis, pembuat konten',
        '21-100-34' => 'Olahragawan',
    ],
];
