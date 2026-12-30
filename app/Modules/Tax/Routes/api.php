<?php

use App\Modules\Tax\Controllers\TaxProfileController;
use App\Modules\Tax\Controllers\UmkmTaxController;
use Illuminate\Support\Facades\Route;

/**
 * Add-on Pajak. Membaca tidak digerbangi langganan, supaya data tetap terlihat
 * setelah add-on habis; menulis digerbangi fitur `tax_income` lewat izinnya
 * (lihat config/plan_features.php).
 */
Route::prefix('tax')->middleware(['auth:sanctum', 'company.access'])->group(function () {
    Route::get('/profile', [TaxProfileController::class, 'show'])->middleware('permission:tax.profile.view');
    Route::put('/profile', [TaxProfileController::class, 'update'])->middleware('permission:tax.profile.edit');
    Route::get('/rules', [TaxProfileController::class, 'rules'])->middleware('permission:tax.profile.view');

    Route::prefix('umkm')->where(['year' => '20\d{2}', 'period' => '20\d{2}-(0[1-9]|1[0-2])', 'payment' => '[0-9]+'])->group(function () {
        Route::middleware('permission:tax.umkm.view')->group(function () {
            Route::get('/{year}', [UmkmTaxController::class, 'year']);
            Route::get('/{period}', [UmkmTaxController::class, 'month']);
            Route::get('/{period}/transactions', [UmkmTaxController::class, 'transactions']);
        });
        Route::middleware('permission:tax.umkm.edit')->group(function () {
            Route::put('/accounts', [UmkmTaxController::class, 'saveAccounts'])->name('tax.umkm.accounts');
            Route::put('/{year}', [UmkmTaxController::class, 'saveYear'])->name('tax.umkm.year');
            Route::put('/{period}', [UmkmTaxController::class, 'saveMonth'])->name('tax.umkm.month');
        });
        Route::middleware('permission:tax.umkm.approve')->group(function () {
            Route::post('/{period}/post', [UmkmTaxController::class, 'post']);
            Route::post('/{period}/recalculate', [UmkmTaxController::class, 'recalculate']);
            Route::post('/{period}/void', [UmkmTaxController::class, 'void'])->name('tax.umkm.void');
            Route::post('/{period}/payments', [UmkmTaxController::class, 'pay'])->name('tax.umkm.pay');
            Route::post('/payments/{payment}/void', [UmkmTaxController::class, 'voidPayment'])->name('tax.umkm.payment_void');
        });
    });
});
