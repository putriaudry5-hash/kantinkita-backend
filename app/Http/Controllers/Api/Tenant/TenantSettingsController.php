<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class TenantSettingsController extends Controller
{
    // ======================================
    // OTORISASI TENANT
    // ======================================

    private function authorizeTenant()
    {
        $user = Auth::guard('web')->user();

        if (!$user) {
            return [
                'error' => response()->json([
                    'message' => 'Sesi login berakhir. Silakan login kembali.'
                ], 401)
            ];
        }

        if (
            strtolower(trim((string) $user->role)) !== 'tenant' ||
            empty($user->tenant_id)
        ) {
            return [
                'error' => response()->json([
                    'message' => 'Akses pengaturan tenant tidak diizinkan.'
                ], 403)
            ];
        }

        $tenant = DB::table('tenants')
            ->where('id', $user->tenant_id)
            ->first();

        if (!$tenant) {
            return [
                'error' => response()->json([
                    'message' => 'Data tenant tidak ditemukan.'
                ], 404)
            ];
        }

        return [
            'user' => $user,
            'tenant' => $tenant
        ];
    }

    // ======================================
    // MEMBUAT URL FOTO
    // ======================================

    private function buildPhotoUrl(?string $path): string
    {
        if (!$path) {
            return '';
        }

        if (
            str_starts_with($path, 'http://') ||
            str_starts_with($path, 'https://')
        ) {
            return $path;
        }

        $clean = ltrim($path, '/');

        if (str_starts_with($clean, 'storage/')) {
            return url('/' . $clean);
        }

        return url('/storage/' . $clean);
    }

    // ======================================
    // MENGHAPUS FOTO LAMA
    // ======================================

    private function deleteOldPhoto(?string $path): void
    {
        if (!$path) {
            return;
        }

        if (
            str_starts_with($path, 'http://') ||
            str_starts_with($path, 'https://')
        ) {
            return;
        }

        $clean = preg_replace('#^/?storage/#', '', $path);

        if (
            $clean &&
            Storage::disk('public')->exists($clean)
        ) {
            Storage::disk('public')->delete($clean);
        }
    }

    // ======================================
    // FORMAT DATA PENGATURAN
    // ======================================

    private function formatPayload($user, $tenant): array
    {
        $rawPhoto = $tenant->foto_profil
            ?? $tenant->logo
            ?? $tenant->gambar
            ?? '';

        $jamBuka = Schema::hasColumn('tenants', 'jam_buka')
            ? ($tenant->jam_buka ?? null)
            : null;

        $jamTutup = Schema::hasColumn('tenants', 'jam_tutup')
            ? ($tenant->jam_tutup ?? null)
            : null;

        $pesananOnline = Schema::hasColumn(
            'tenants',
            'terima_pesanan_online'
        )
            ? (bool) ($tenant->terima_pesanan_online ?? false)
            : (
                strtolower((string) ($tenant->status ?? 'aktif'))
                === 'aktif'
            );

        return [
            'namaTenant' => (string) ($tenant->nama ?? ''),

            'namaPemilik' => (string) (
                $tenant->pj
                ?? $tenant->pemilik
                ?? $user->name
                ?? ''
            ),

            'email' => (string) ($user->email ?? ''),

            'telepon' => (string) ($tenant->telepon ?? ''),

            'deskripsi' => (string) ($tenant->deskripsi ?? ''),

            'jamBuka' => $jamBuka
                ? substr((string) $jamBuka, 0, 5)
                : '08:00',

            'jamTutup' => $jamTutup
                ? substr((string) $jamTutup, 0, 5)
                : '17:00',

            'pesananOnline' => $pesananOnline,

            'fotoProfil' => $this->buildPhotoUrl(
                (string) $rawPhoto
            ),

            'fotoBanner' => $this->buildPhotoUrl(
                (string) ($tenant->foto_banner ?? '')
            ),
        ];
    }

    // ======================================
    // MENAMPILKAN PENGATURAN TENANT
    // ======================================

    public function index()
    {
        $auth = $this->authorizeTenant();

        if (isset($auth['error'])) {
            return $auth['error'];
        }

        return response()->json([
            'data' => $this->formatPayload(
                $auth['user'],
                $auth['tenant']
            )
        ]);
    }

    // ======================================
    // MENYIMPAN PENGATURAN TENANT
    // ======================================

    public function update(Request $request)
    {
        $auth = $this->authorizeTenant();

        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $user = $auth['user'];
        $tenant = $auth['tenant'];

        $validated = $request->validate([
            'namaTenant' => ['required', 'string', 'max:100'],

            'namaPemilik' => ['required', 'string', 'max:100'],

            'telepon' => [
                'required',
                'string',
                'max:20',
                'regex:/^(\+62|62|0)[0-9]{8,13}$/'
            ],

            'deskripsi' => ['nullable', 'string', 'max:300'],

            'jamBuka' => ['nullable', 'string', 'max:10'],

            'jamTutup' => ['nullable', 'string', 'max:10'],

            'pesananOnline' => ['required', 'boolean'],
        ]);

        if (
            !empty($validated['jamBuka']) &&
            !empty($validated['jamTutup']) &&
            $validated['jamTutup'] <= $validated['jamBuka']
        ) {
            return response()->json([
                'message' => 'Jam tutup harus lebih akhir dari jam buka.'
            ], 422);
        }

        $updateData = [
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('tenants', 'nama')) {
            $updateData['nama'] = trim(
                $validated['namaTenant']
            );
        }

        if (Schema::hasColumn('tenants', 'pj')) {
            $updateData['pj'] = trim(
                $validated['namaPemilik']
            );
        } elseif (Schema::hasColumn('tenants', 'pemilik')) {
            $updateData['pemilik'] = trim(
                $validated['namaPemilik']
            );
        }

        if (Schema::hasColumn('tenants', 'telepon')) {
            $updateData['telepon'] = trim(
                $validated['telepon']
            );
        }

        if (Schema::hasColumn('tenants', 'deskripsi')) {
            $updateData['deskripsi'] = trim(
                (string) ($validated['deskripsi'] ?? '')
            );
        }

        if (Schema::hasColumn('tenants', 'jam_buka')) {
            $updateData['jam_buka'] =
                $validated['jamBuka'] ?: null;
        }

        if (Schema::hasColumn('tenants', 'jam_tutup')) {
            $updateData['jam_tutup'] =
                $validated['jamTutup'] ?: null;
        }

        if (
            Schema::hasColumn(
                'tenants',
                'terima_pesanan_online'
            )
        ) {
            $updateData['terima_pesanan_online'] =
                (bool) $validated['pesananOnline'];
        }

        DB::table('tenants')
            ->where('id', $tenant->id)
            ->update($updateData);

        $updatedTenant = DB::table('tenants')
            ->where('id', $tenant->id)
            ->first();

        return response()->json([
            'message' => 'Pengaturan tenant berhasil disimpan.',

            'data' => $this->formatPayload(
                $user,
                $updatedTenant
            )
        ]);
    }

    // ======================================
    // UPLOAD FOTO PROFIL DAN BANNER
    // ======================================

    public function uploadPhoto(Request $request)
    {
        $auth = $this->authorizeTenant();

        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $user = $auth['user'];
        $tenant = $auth['tenant'];

        $request->validate([
            'foto_profil' => [
                'sometimes',
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120'
            ],

            'foto_banner' => [
                'sometimes',
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120'
            ],
        ]);

        if (
            !$request->hasFile('foto_profil') &&
            !$request->hasFile('foto_banner')
        ) {
            return response()->json([
                'message' => 'Pilih foto profil atau foto banner terlebih dahulu.'
            ], 422);
        }

        $photoColumn = $request->hasFile('foto_profil')
            ? 'foto_profil'
            : 'foto_banner';

        if (!Schema::hasColumn('tenants', $photoColumn)) {
            return response()->json([
                'message' => "Kolom {$photoColumn} belum tersedia pada tabel tenants."
            ], 422);
        }

        $oldPath = $tenant->{$photoColumn} ?? null;

        $storedPath = $request->file($photoColumn)->store(
            'tenants',
            'public'
        );

        if (!$storedPath) {
            return response()->json([
                'message' => 'Gagal menyimpan foto.'
            ], 500);
        }

        DB::table('tenants')
            ->where('id', $tenant->id)
            ->update([
                $photoColumn => $storedPath,
                'updated_at' => now(),
            ]);

        $this->deleteOldPhoto($oldPath);

        $updatedTenant = DB::table('tenants')
            ->where('id', $tenant->id)
            ->first();

        return response()->json([
            'message' => $photoColumn === 'foto_profil'
                ? 'Foto profil tenant berhasil diperbarui.'
                : 'Foto banner tenant berhasil diperbarui.',

            'data' => $this->formatPayload(
                $user,
                $updatedTenant
            )
        ]);
    }
}
