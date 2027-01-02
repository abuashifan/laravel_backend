<?php

use App\Modules\Settings\Controllers\CompanySettingController;
use App\Modules\Settings\Controllers\TaxController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'company.access'])->group(function () {
    Route::get('/settings/company/workflow', [CompanySettingController::class, 'workflow']);
    // Dipakai form transaksi untuk memperingatkan tanggal yang akan ditolak saat diposting.
    Route::get('/settings/company/date-check', [CompanySettingController::class, 'dateCheck']);
    // Kop surat untuk cetak dokumen: siapa pun yang boleh mencetak dokumen
    // perlu identitas perusahaan, tanpa harus boleh melihat pengaturannya.
    Route::get('/settings/company/letterhead', [CompanySettingController::class, 'letterhead']);
    Route::get('/settings/company', [CompanySettingController::class, 'show'])
        ->middleware('permission:settings.company.view|settings.transactions.view');
    Route::patch('/settings/company/profile', [CompanySettingController::class, 'updateProfile'])
        ->middleware('permission:settings.company.edit');
    Route::patch('/settings/company/accounting', [CompanySettingController::class, 'updateAccounting'])
        ->middleware('permission:settings.company.edit|settings.transactions.edit');
    Route::patch('/settings/company/modules', [CompanySettingController::class, 'updateModules'])
        ->middleware('permission:settings.company.edit');
    Route::patch('/settings/company/transaction-defaults', [CompanySettingController::class, 'updateTransactionDefaults'])
        ->middleware('permission:settings.transactions.edit');

    // Tarif PPN dibaca oleh form transaksi, jadi tidak menuntut izin melihat pengaturan.
    Route::get('/settings/taxes', [TaxController::class, 'index']);
    Route::middleware('permission:settings.company.edit')->group(function () {
        Route::post('/settings/taxes', [TaxController::class, 'store']);
        Route::patch('/settings/taxes/{id}', [TaxController::class, 'update'])->whereNumber('id');
        Route::post('/settings/taxes/{id}/rates', [TaxController::class, 'storeRate'])->whereNumber('id');
        Route::delete('/settings/taxes/{id}/rates/{rateId}', [TaxController::class, 'destroyRate'])->whereNumber(['id', 'rateId']);
    });
});
