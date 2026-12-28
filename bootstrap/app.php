<?php

use App\Shared\Api\ApiResponseBuilder;
use App\Shared\Http\Middleware\EnsureCompanyAccess;
use App\Shared\Http\Middleware\EnsurePermission;
use App\Shared\Http\Middleware\EnsurePlatformAdmin;
use App\Shared\Http\Middleware\EnsureProductSubscription;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'company.access' => EnsureCompanyAccess::class,
            'permission' => EnsurePermission::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'product.subscription' => EnsureProductSubscription::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->renderable(function (ValidationException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return ApiResponseBuilder::validation($e->errors(), 'Please review the highlighted fields.');
        });

        $exceptions->renderable(function (QueryException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $message = $e->getMessage();
            $errors = [];

            // Dua pengguna menyimpan data yang sama pada saat bersamaan: bukan
            // kerusakan server, jadi pesannya harus bisa ditindaklanjuti.
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($state === '23505') {
                if (preg_match('/Key \\("?([a-z0-9_]+)"?\\)=/i', $message, $matches) === 1) {
                    $errors[$matches[1]] = ['Sudah dipakai data lain.'];
                }

                return ApiResponseBuilder::error('DUPLICATE_DATA', 'Data dengan nomor atau kode yang sama sudah ada, mungkin baru saja disimpan pengguna lain. Ganti nomornya atau muat ulang halaman.', $errors, 422);
            }
            if (in_array($state, ['40P01', '40001', '55P03'], true)) {
                return ApiResponseBuilder::error('CONCURRENT_UPDATE', 'Data ini sedang diproses pengguna lain. Coba lagi sebentar.', [], 409);
            }

            $status = 500;

            if (str_contains($message, 'NOT NULL constraint failed:')) {
                $status = 422;
                if (preg_match('/NOT NULL constraint failed:\s*([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)/', $message, $matches) === 1) {
                    $field = $matches[2];
                    $label = str($field)->replace('_', ' ')->title()->toString();
                    $errors[$field] = ["{$label} is required."];
                }
            } elseif (str_contains($message, 'UNIQUE constraint failed:') || str_contains($message, 'Integrity constraint violation')) {
                $status = 422;
                if (preg_match('/UNIQUE constraint failed:\s*([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)/', $message, $matches) === 1) {
                    $field = $matches[2];
                    $label = str($field)->replace('_', ' ')->title()->toString();
                    $errors[$field] = ["{$label} is already in use."];
                }
            }

            $safeMessage = $status === 422
                ? 'Data could not be saved. Please review the highlighted fields.'
                : 'The server could not process the request. Please try again or contact an administrator.';

            return ApiResponseBuilder::error('DATABASE_ERROR', $safeMessage, $errors, $status);
        });
    })->create();
