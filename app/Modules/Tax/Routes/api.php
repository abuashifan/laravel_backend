<?php

use App\Modules\Tax\Controllers\TaxProfileController;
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
});
