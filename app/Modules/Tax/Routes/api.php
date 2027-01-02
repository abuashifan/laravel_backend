<?php

use App\Modules\Tax\Controllers\CorporateTaxController;
use App\Modules\Tax\Controllers\PayrollTaxController;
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

    Route::get('/setup/{year?}', [TaxProfileController::class, 'setup'])->where('year', '20\d{2}')->middleware('permission:tax.profile.view');

    Route::prefix('calendar')->where(['year' => '20\d{2}', 'kind' => 'spt_unifikasi|spt_21|ppn|spt_tahunan', 'period' => '20\d{2}(-(0[1-9]|1[0-2]))?'])->group(function () {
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
            Route::put('/{year}/settled', [UmkmTaxController::class, 'settle'])->name('tax.umkm.settle');
            Route::post('/{period}/post', [UmkmTaxController::class, 'post']);
            Route::post('/{period}/recalculate', [UmkmTaxController::class, 'recalculate']);
            Route::post('/{period}/void', [UmkmTaxController::class, 'void'])->name('tax.umkm.void');
            Route::post('/{period}/payments', [UmkmTaxController::class, 'pay'])->name('tax.umkm.pay');
            Route::post('/payments/{payment}/void', [UmkmTaxController::class, 'voidPayment'])->name('tax.umkm.payment_void');
        });
    });

    Route::prefix('corporate')->where(['year' => '20\d{2}', 'period' => '20\d{2}-(0[1-9]|1[0-2])', 'entry' => '[0-9]+', 'payment' => '[0-9]+'])->group(function () {
        Route::middleware('permission:tax.corporate.view')->group(function () {
            Route::get('/{year}', [CorporateTaxController::class, 'year']);
            Route::get('/{year}/export', [CorporateTaxController::class, 'export']);
        });
        Route::middleware('permission:tax.corporate.edit')->group(function () {
            Route::put('/{year}', [CorporateTaxController::class, 'saveYear'])->name('tax.corporate.year');
            Route::put('/{year}/accounts', [CorporateTaxController::class, 'saveAccounts'])->name('tax.corporate.accounts');
            Route::put('/{year}/assets', [CorporateTaxController::class, 'saveAssets'])->name('tax.corporate.assets');
            Route::put('/{year}/losses', [CorporateTaxController::class, 'saveLosses'])->name('tax.corporate.losses');
            Route::post('/{year}/entries', [CorporateTaxController::class, 'saveEntry'])->name('tax.corporate.entry');
            Route::put('/{year}/entries/{entry}', [CorporateTaxController::class, 'saveEntry'])->name('tax.corporate.entry_update');
            Route::delete('/{year}/entries/{entry}', [CorporateTaxController::class, 'deleteEntry']);
        });
        Route::middleware('permission:tax.corporate.approve')->group(function () {
            Route::post('/{year}/post', [CorporateTaxController::class, 'post']);
            Route::post('/{year}/recalculate', [CorporateTaxController::class, 'recalculate']);
            Route::post('/{year}/void', [CorporateTaxController::class, 'void'])->name('tax.corporate.void');
            Route::post('/{year}/payments', [CorporateTaxController::class, 'pay'])->name('tax.corporate.pay');
            Route::post('/installments/{period}/payments', [CorporateTaxController::class, 'payInstallment'])->name('tax.corporate.pay_installment');
            Route::post('/payments/{payment}/void', [CorporateTaxController::class, 'voidPayment'])->name('tax.corporate.payment_void');
        });
    });

    // Berisi gaji orang, jadi izinnya sendiri dan tidak ikut `tax.calendar` atau izin pajak lain.
    Route::prefix('payroll')->where(['year' => '20\d{2}', 'period' => '20\d{2}-(0[1-9]|1[0-2])', 'employee' => '[0-9]+', 'payment' => '[0-9]+'])->group(function () {
        Route::middleware('permission:tax.payroll.view')->group(function () {
            Route::get('/{year}', [PayrollTaxController::class, 'year']);
            Route::get('/{year}/export', [PayrollTaxController::class, 'export']);
            Route::get('/{period}', [PayrollTaxController::class, 'month']);
            Route::get('/{period}/template', [PayrollTaxController::class, 'template']);
        });
        Route::middleware('permission:tax.payroll.edit')->group(function () {
            Route::post('/{year}/employees', [PayrollTaxController::class, 'saveEmployee'])->name('tax.payroll.employee');
            Route::put('/{year}/employees/{employee}', [PayrollTaxController::class, 'saveEmployee'])->name('tax.payroll.employee_update');
            Route::delete('/{year}/employees/{employee}', [PayrollTaxController::class, 'deleteEmployee']);
            Route::post('/{period}/copy', [PayrollTaxController::class, 'copy']);
            Route::post('/{period}/import', [PayrollTaxController::class, 'import'])->name('tax.payroll.import');
            Route::put('/{period}/lines/{employee}', [PayrollTaxController::class, 'saveLine'])->name('tax.payroll.line');
            Route::delete('/{period}/lines/{employee}', [PayrollTaxController::class, 'deleteLine']);
        });
        Route::middleware('permission:tax.payroll.approve')->group(function () {
            Route::post('/{period}/post', [PayrollTaxController::class, 'post'])->name('tax.payroll.post');
            Route::post('/{period}/void', [PayrollTaxController::class, 'void'])->name('tax.payroll.void');
            Route::post('/{period}/payments', [PayrollTaxController::class, 'pay'])->name('tax.payroll.pay');
            Route::post('/payments/{payment}/void', [PayrollTaxController::class, 'voidPayment'])->name('tax.payroll.payment_void');
        });
    });
});
