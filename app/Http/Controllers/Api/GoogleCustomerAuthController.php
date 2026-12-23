<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoogleCustomerAuthController extends Controller
{
    public function login(Request $request)
    {
        // 1. Validasi credential dari React
        $validated = $request->validate([
            'credential' => ['required', 'string'],
        ]);

        // 2. Ambil konfigurasi Google
        $clientId = config('services.google.client_id');
        $caBundle = config('services.google.ca_bundle');

        if (empty($clientId)) {
            Log::error(
                'Google Login: Client ID belum dikonfigurasi.'
            );

            return response()->json([
                'message' =>
                    'Google Client ID belum dikonfigurasi.',
            ], 500);
        }

        // 3. Pastikan file sertifikat tersedia
        if (
            !is_string($caBundle) ||
            empty($caBundle) ||
            !is_file($caBundle) ||
            !is_readable($caBundle)
        ) {
            Log::error(
                'Google Login: File sertifikat SSL tidak tersedia.'
            );

            return response()->json([
                'message' =>
                    'Konfigurasi sertifikat Google belum tersedia.',
            ], 500);
        }

        // 4. Verifikasi akun Google
        try {
            $google = new GoogleClient([
                'client_id' => $clientId,
            ]);

            // Gunakan sertifikat SSL yang sudah diuji
            $httpClient = new GuzzleClient([
                'verify' => $caBundle,
                'timeout' => 20,
                'connect_timeout' => 10,
            ]);

            $google->setHttpClient($httpClient);

            // Verifikasi ID Token asli dari Google
            $googleUser = $google->verifyIdToken(
                $validated['credential']
            );

        } catch (\Throwable $e) {
            Log::error(
                'Google Login: Verifikasi token mengalami error.',
                [
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                ]
            );

            return response()->json([
                'message' =>
                    'Terjadi kesalahan saat memverifikasi akun Google.',
            ], 500);
        }

        // 5. Pastikan token valid
        if (!$googleUser) {
            Log::warning(
                'Google Login: ID Token tidak valid.'
            );

            return response()->json([
                'message' =>
                    'Login Google gagal diverifikasi. Silakan coba lagi.',
            ], 401);
        }

        // 6. Periksa data Google
        if (
            empty($googleUser['sub']) ||
            empty($googleUser['email']) ||
            ($googleUser['email_verified'] ?? false) !== true
        ) {
            return response()->json([
                'message' =>
                    'Akun Google belum memenuhi persyaratan verifikasi.',
            ], 401);
        }

        $googleId = (string) $googleUser['sub'];
        $email = (string) $googleUser['email'];
        $name = $googleUser['name'] ?? $email;

        // 7. Cari atau buat akun pelanggan
        try {
            $user = User::where(
                'google_id',
                $googleId
            )->first();

            if (!$user) {
                $existingUser = User::where(
                    'email',
                    $email
                )->first();

                if ($existingUser) {
                    // Akun internal tidak boleh login
                    // melalui halaman pelanggan
                    if (
                        strtolower(
                            (string) $existingUser->role
                        ) !== 'pelanggan'
                    ) {
                        return response()->json([
                            'message' =>
                                'Email ini terdaftar sebagai akun internal. Gunakan halaman login internal.',
                        ], 403);
                    }

                    // Hindari menghubungkan akun
                    // ke Google ID yang berbeda
                    if (
                        $existingUser->google_id !== null &&
                        (string) $existingUser->google_id !== $googleId
                    ) {
                        return response()->json([
                            'message' =>
                                'Email ini sudah terhubung dengan akun Google lain.',
                        ], 409);
                    }

                    // Hubungkan akun pelanggan
                    // dengan akun Google yang sama
                    $existingUser->google_id = $googleId;
                    $existingUser->email_verified_at = now();
                    $existingUser->save();

                    $user = $existingUser;

                } else {
                    // Buat akun pelanggan baru
                    $user = User::create([
                        'name' => $name,
                        'email' => $email,
                        'password' => Hash::make(
                            Str::random(64)
                        ),
                        'google_id' => $googleId,
                        'role' => 'pelanggan',
                        'status' => 'aktif',
                        'email_verified_at' => now(),
                    ]);
                }
            }

            // 8. Validasi jenis akun
            if (
                strtolower(
                    (string) $user->role
                ) !== 'pelanggan'
            ) {
                return response()->json([
                    'message' =>
                        'Akun ini bukan akun pelanggan.',
                ], 403);
            }

            // 9. Periksa status pelanggan
            if (
                strtolower(
                    (string) $user->status
                ) !== 'aktif'
            ) {
                return response()->json([
                    'message' =>
                        'Akun pelanggan sedang nonaktif.',
                ], 403);
            }

            // 10. Buat token API Sanctum
            $token = $user->createToken(
                'google-customer',
                ['customer']
            )->plainTextToken;

            // 11. Login berhasil
            return response()->json([
                'message' => 'Login Google berhasil.',
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                ],
            ], 200);

        } catch (\Throwable $e) {
            // Catat kesalahan tanpa mencatat token
            Log::error(
                'Google Login: Gagal memproses akun pelanggan.',
                [
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                ]
            );

            return response()->json([
                'message' =>
                    'Terjadi kesalahan saat memproses akun pelanggan.',
            ], 500);
        }
    }
}
