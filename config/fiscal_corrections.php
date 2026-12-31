<?php

/*
| Kode koreksi fiskal di SPT Tahunan (PER-11/PJ/2025). `sign` 1 menambah laba kena pajak, -1 menguranginya.
| `for` = jenis akun yang boleh memakai kode ini; `manual` = boleh diisi sendiri. Sisanya dihitung Finlite.
|
| FPO-02 (premi asuransi yang dibayar wajib pajak orang pribadi) tidak dimuat karena tidak berlaku untuk badan usaha.
*/
return [
    'FPO-01' => ['label' => 'Biaya pribadi pemilik atau pemegang saham', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 9 ayat 1 huruf b dan i'],
    'FPO-04' => ['label' => 'Pembayaran yang tidak wajar ke pihak yang punya hubungan istimewa', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 9 ayat 1 huruf f'],
    'FPO-05' => ['label' => 'Sumbangan, hadiah, dan bantuan', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 9 ayat 1 huruf g'],
    'FPO-06' => ['label' => 'Pajak Penghasilan (PPh)', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 9 ayat 1 huruf h'],
    'FPO-07' => ['label' => 'Gaji pemilik CV, firma, atau persekutuan', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 9 ayat 1 huruf j'],
    'FPO-08' => ['label' => 'Denda dan sanksi pajak', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 9 ayat 1 huruf k'],
    'FPO-09' => ['label' => 'Penyusutan di pembukuan lebih besar dari penyusutan pajak', 'sign' => 1, 'for' => null, 'manual' => false, 'source' => 'UU PPh Pasal 11 dan PMK 72/2023'],
    'FPO-10' => ['label' => 'Amortisasi di pembukuan lebih besar dari amortisasi pajak', 'sign' => 1, 'for' => null, 'manual' => false, 'source' => 'UU PPh Pasal 11A dan PMK 72/2023'],
    'FPO-11' => ['label' => 'Biaya untuk pendapatan yang sudah kena PPh final atau bukan objek pajak', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'PP 94/2010 Pasal 13'],
    'FPO-12' => ['label' => 'Penambah lainnya, misalnya biaya tanpa bukti, dana cadangan, pembagian laba', 'sign' => 1, 'for' => 'expense', 'manual' => true, 'source' => 'UU PPh Pasal 6 dan 9'],
    'FNE-01' => ['label' => 'Pendapatan yang sudah kena PPh final atau bukan objek pajak', 'sign' => -1, 'for' => 'revenue', 'manual' => true, 'source' => 'UU PPh Pasal 4 ayat 2 dan 3'],
    'FNE-02' => ['label' => 'Penyusutan di pembukuan lebih kecil dari penyusutan pajak', 'sign' => -1, 'for' => null, 'manual' => false, 'source' => 'UU PPh Pasal 11 dan PMK 72/2023'],
    'FNE-03' => ['label' => 'Amortisasi di pembukuan lebih kecil dari amortisasi pajak', 'sign' => -1, 'for' => null, 'manual' => false, 'source' => 'UU PPh Pasal 11A dan PMK 72/2023'],
    'FNE-04' => ['label' => 'Pengurang lainnya', 'sign' => -1, 'for' => null, 'manual' => true, 'source' => 'UU PPh Pasal 6'],
];
