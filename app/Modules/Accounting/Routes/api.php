<?php

use App\Modules\Accounting\Controllers\AccountMappingHealthController;
use App\Modules\Accounting\Controllers\ControlAccountController;
use App\Modules\Accounting\Controllers\DocumentEditLockController;
use App\Modules\Accounting\Controllers\DocumentHistoryController;
use App\Modules\Accounting\Controllers\FiscalYearClosingController;
use App\Modules\Accounting\Controllers\FiscalYearStatusController;
use App\Modules\Accounting\Controllers\PeriodEndController;
use App\Modules\Accounting\Controllers\PeriodLockController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'company.access', 'permission:dashboard.overview.view'])->group(function () {
    Route::get('/accounting/fiscal-year/status', FiscalYearStatusController::class);
});

// Kunci formulir untuk semua modul; izin edit per dokumen diperiksa di service-nya.
Route::middleware(['auth:sanctum', 'company.access'])->group(function () {
    Route::post('/edit-locks', [DocumentEditLockController::class, 'acquire']);
    Route::post('/edit-locks/release', [DocumentEditLockController::class, 'release']);
});

Route::middleware(['auth:sanctum', 'company.access'])->prefix('accounting')->group(function () {
    Route::get('/document-history/{type}/{id}', [DocumentHistoryController::class, 'show'])
        ->where(['type' => '[a-z_]+', 'id' => '[0-9]+'])
        ->middleware('permission:audit.document_history.view');

    // Dipakai formulir Jurnal Umum, Pembayaran Lainnya, dan Penerimaan Lainnya.
    $writers = 'permission:accounting.journals.view|accounting.journals.create|cash_bank.payments.view|cash_bank.payments.create|cash_bank.receipts.view|cash_bank.receipts.create';
    Route::get('/control-accounts', [ControlAccountController::class, 'index'])->middleware($writers);
    Route::get('/control-accounts/open-documents', [ControlAccountController::class, 'openDocuments'])->middleware($writers);

    Route::get('/fiscal-years/{id}/closing-preview', [FiscalYearClosingController::class, 'preview'])
        ->middleware('permission:accounting.fiscal_year.view');
    Route::get('/fiscal-years/{id}/closing-checklist', [FiscalYearClosingController::class, 'checklist'])
        ->middleware('permission:accounting.fiscal_year.approve');
    Route::post('/fiscal-years/{id}/close', [FiscalYearClosingController::class, 'close'])
        ->middleware('permission:accounting.fiscal_year.approve');
    Route::post('/fiscal-years/{id}/reopen', [FiscalYearClosingController::class, 'reopen'])
        ->middleware('permission:accounting.fiscal_year.reopen');

    Route::get('/period-locks/status', [PeriodLockController::class, 'status'])
        ->middleware('permission:accounting.period_locks.view');
    Route::patch('/period-locks', [PeriodLockController::class, 'update'])
        ->middleware('permission:accounting.period_locks.edit');

    Route::get('/period-end/status', [PeriodEndController::class, 'status'])
        ->middleware('permission:accounting.period_end.view');
    Route::get('/period-end/checklist', [PeriodEndController::class, 'checklist'])
        ->middleware('permission:accounting.period_end.view');
    Route::post('/period-end/run', [PeriodEndController::class, 'run'])
        ->middleware('permission:accounting.period_end.approve');
    Route::post('/period-end/reopen', [PeriodEndController::class, 'reopen'])
        ->middleware('permission:accounting.period_end.reopen');
});

Route::middleware(['auth:sanctum', 'company.access'])
    ->prefix('v1/accounting')
    ->group(function () {
        Route::get('/account-mapping-health', [AccountMappingHealthController::class, 'index'])
            ->middleware('permission:accounting.fiscal_year.view');
    });
