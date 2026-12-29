<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Shared\Api\ApiResponse;
use App\Shared\Exceptions\ApiException;
use App\Shared\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Lupa dan reset kata sandi lewat email. Tautan dikirim ke alamat akun, jadi
 * hanya pemilik kotak masuk itu yang bisa mengganti kata sandi.
 */
class PasswordResetController extends Controller
{
    use ApiResponse;

    private const SENT_MESSAGE = 'Jika email terdaftar, tautan atur ulang kata sandi sudah dikirim.';

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        // Akun admin platform memakai pintu login sendiri dan tidak boleh
        // dipulihkan dari sini; akun nonaktif juga tidak diberi tautan.
        $eligible = User::query()
            ->where('email', $data['email'])
            ->where('status', 'active')
            ->where('is_platform_admin', false)
            ->exists();

        if ($eligible) {
            try {
                Password::broker()->sendResetLink(['email' => $data['email']]);
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Jawaban sama untuk semua kasus agar alamat yang terdaftar tidak bisa ditebak.
        return $this->successResponse(null, self::SENT_MESSAGE);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::broker()->reset(
            $data,
            function (User $user, string $password): void {
                if ($user->is_platform_admin || $user->status !== 'active') {
                    throw ApiException::make('RESET_TOKEN_INVALID', 'Tautan tidak valid atau sudah kedaluwarsa.', 422);
                }

                $user->forceFill(['password' => $password])->save();
                // Semua sesi lama dicabut supaya kata sandi lama benar-benar mati.
                $user->tokens()->delete();
                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ApiException::make('RESET_TOKEN_INVALID', 'Tautan tidak valid atau sudah kedaluwarsa.', 422);
        }

        return $this->successResponse(null, 'Kata sandi diperbarui. Silakan masuk.');
    }

    /** Ganti kata sandi sendiri dari Preferensi Saya; wajib tahu kata sandi lama. */
    public function change(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ], [
            'new_password.min' => 'Password baru minimal 8 karakter.',
            'new_password.confirmed' => 'Password baru tidak cocok.',
            'new_password.different' => 'Password baru harus berbeda dari password saat ini.',
        ]);

        /** @var User $user */
        $user = $request->user();
        if (! Hash::check($data['current_password'], (string) $user->password)) {
            throw ApiException::make('CURRENT_PASSWORD_INVALID', 'Password saat ini salah.', 422, [
                'current_password' => ['Password saat ini salah.'],
            ]);
        }

        $user->forceFill(['password' => $data['new_password']])->save();
        // Perangkat lain harus masuk ulang; sesi yang dipakai sekarang tetap jalan.
        $current = $user->currentAccessToken();
        $user->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($current->getKey()))
            ->delete();

        return $this->successResponse(null, 'Password berhasil diubah.');
    }
}
