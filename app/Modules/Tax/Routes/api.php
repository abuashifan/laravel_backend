<?php

use App\Modules\Tax\Controllers\TaxCalendarController;
use App\Modules\Tax\Controllers\TaxProfileController;
use App\Modules\Tax\Controllers\UmkmTaxController;
use App\Modules\Tax\Controllers\WithholdingController;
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

    Route::prefix('calendar')->where(['year' => '20\d{2}', 'kind' => 'spt_unifikasi|ppn|spt_tahunan', 'period' => '20\d{2}(-(0[1-9]|1[0-2]))?'])->group(function () {
        Route::get('/reminders', [TaxCalendarController::class, 'reminders'])->middleware('permission:tax.calendar.view');
        Route::get('/{year}', [TaxCalendarController::class, 'year'])->middleware('permission:tax.calendar.view');
        Route::put('/filings/{kind}/{period}', [TaxCalendarController::class, 'saveFiling'])->middleware('permission:tax.calendar.edit');
        Route::delete('/filings/{kind}/{period}', [TaxCalendarController::class, 'removeFiling'])->middleware('permission:tax.calendar.edit');
    });

    Route::get('/withholding-options', [WithholdingController::class, 'options'])
        ->middleware('permission:cash_bank.payments.view|sales.receipts.view|tax.withholding.view');
    Route::prefix('withholdings')->where(['year' => '20\d{2}', 'period' => '20\d{2}-(0[1-9]|1[0-2])', 'type' => 'pph_23|pph_4_2', 'withholding' => '[0-9]+', 'payment' => '[0-9]+'])->group(function () {
        Route::get('/{year}', [WithholdingController::class, 'year'])->middleware('permission:tax.withholding.view');
        Route::get('/{period}/coretax', [WithholdingController::class, 'coretax'])->middleware('permission:tax.withholding.view');
        Route::put('/{withholding}/object', [WithholdingController::class, 'saveObject'])->middleware('permission:tax.withholding.edit')->name('tax.withholding.object');
        Route::put('/{withholding}/proof', [WithholdingController::class, 'saveProof'])->middleware('permission:tax.withholding.edit')->name('tax.withholding.proof');
        Route::middleware('permission:tax.withholding.approve')->group(function () {
            Route::post('/{period}/{type}/payments', [WithholdingController::class, 'pay'])->name('tax.withholding.pay');
            Route::post('/payments/{payment}/void', [WithholdingController::class, 'voidPayment'])->name('tax.withholding.payment_void');
        });
    });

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
