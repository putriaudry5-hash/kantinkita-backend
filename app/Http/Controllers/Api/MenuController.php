<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MenuController extends Controller
{
    // ======================================
    // HELPER OTORISASI TENANT
    // ======================================

    private function authorizeTenant()
    {
        $user = Auth::guard('web')->user();

        if (!$user) {
            return [
                null,
                response()->json([
                    'message' => 'Sesi login berakhir. Silakan login kembali.'
                ], 401)
            ];
        }

        $role = strtolower(trim((string) $user->role));

        if ($role !== 'tenant') {
            return [
                null,
                response()->json([
                    'message' => 'Akun yang digunakan bukan akun tenant.'
                ], 403)
            ];
        }

        if (empty($user->tenant_id)) {
            return [
                null,
                response()->json([
                    'message' => 'Akun tenant belum terhubung dengan data tenant.'
                ], 403)
            ];
        }

        $tenantAda = DB::table('tenants')
            ->where('id', $user->tenant_id)
            ->exists();

        if (!$tenantAda) {
            return [
                null,
                response()->json([
                    'message' => 'Data tenant tidak ditemukan.'
                ], 403)
            ];
        }

        return [$user, null];
    }

    // ======================================
    // URL FOTO MENU
    // ======================================

    private function fotoUrl($foto)
    {
        if (empty($foto)) {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $foto)) {
            return $foto;
        }

        $path = preg_replace('#^storage/#', '', $foto);

        return asset('storage/' . ltrim($path, '/'));
    }

    private function tambahkanFotoUrl($menus)
    {
        return $menus->map(function ($menu) {
            $menu->foto_url = $this->fotoUrl($menu->foto);
            return $menu;
        });
    }

    // ======================================
    // MENU PUBLIK UNTUK PELANGGAN
    // ======================================

    public function index(Request $request)
    {
        $query = DB::table('menus')
            ->join('tenants', 'menus.tenant_id', '=', 'tenants.id')
            ->select(
                'menus.id',
                'menus.tenant_id',
                'tenants.nama as nama_tenant',
                'tenants.jenis as jenis_tenant',
                'menus.nama_menu',
                'menus.jenis_menu',
                'menus.tipe_harga',
                'menus.harga',
                'menus.opsi_harga',
                'menus.foto',
                'menus.status',
                'menus.stok',
                'menus.aktif_online'
            )
            ->where('tenants.status', 'Aktif')
            ->where('menus.aktif_online', 1);

        if ($request->filled('tenant_id')) {
            $query->where(
                'menus.tenant_id',
                $request->integer('tenant_id')
            );
        }

        $menus = $query->orderBy('menus.id')->get();

        return response()->json(
            $this->tambahkanFotoUrl($menus)
        );
    }

    // ======================================
    // DETAIL MENU PUBLIK
    // ======================================

    public function show(string $id)
    {
        $menu = DB::table('menus')
            ->join('tenants', 'menus.tenant_id', '=', 'tenants.id')
            ->select(
                'menus.id',
                'menus.tenant_id',
                'tenants.nama as nama_tenant',
                'tenants.jenis as jenis_tenant',
                'menus.nama_menu',
                'menus.jenis_menu',
                'menus.tipe_harga',
                'menus.harga',
                'menus.opsi_harga',
                'menus.foto',
                'menus.status',
                'menus.stok',
                'menus.aktif_online'
            )
            ->where('menus.id', $id)
            ->where('tenants.status', 'Aktif')
            ->where('menus.aktif_online', 1)
            ->first();

        if (!$menu) {
            return response()->json([
                'message' => 'Menu tidak ditemukan atau sedang tidak tersedia.'
            ], 404);
        }

        $menu->foto_url = $this->fotoUrl($menu->foto);

        return response()->json($menu);
    }

    // ======================================
    // MENU MILIK TENANT LOGIN
    // ======================================

    public function myMenus()
    {
        [$user, $errorResponse] = $this->authorizeTenant();

        if ($errorResponse) {
            return $errorResponse;
        }

        $menus = DB::table('menus')
            ->where('tenant_id', $user->tenant_id)
            ->select(
                'id',
                'tenant_id',
                'nama_menu',
                'jenis_menu',
                'tipe_harga',
                'harga',
                'opsi_harga',
                'foto',
                'status',
                'stok',
                'aktif_online'
            )
            ->orderBy('id')
            ->get();

        return response()->json(
            $this->tambahkanFotoUrl($menus)
        );
    }

    // ======================================
    // TAMBAH MENU
    // ======================================

    public function store(Request $request)
    {
        [$user, $errorResponse] = $this->authorizeTenant();

        if ($errorResponse) {
            return $errorResponse;
        }

        $data = $request->validate([
            'nama_menu' => 'required|string|max:255',
            'jenis_menu' => 'required|in:satuan,prasmanan',
            'tipe_harga' => 'required|in:tetap,nominal,potong',
            'harga' => 'nullable|numeric|min:0',
            'opsi_harga' => 'nullable|string',
            'foto' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'status' => 'required|string|max:50',
            'stok' => 'required|integer|min:0',
            'aktif_online' => 'sometimes|boolean',
        ]);

        $pathFoto = null;

        if ($request->hasFile('foto')) {
            $pathFoto = $request->file('foto')->store('menu', 'public');
        }

        try {
            $id = DB::table('menus')->insertGetId([
                'tenant_id' => $user->tenant_id,
                'nama_menu' => $data['nama_menu'],
                'jenis_menu' => $data['jenis_menu'],
                'tipe_harga' => $data['tipe_harga'],
                'harga' => $data['harga'] ?? 0,
                'opsi_harga' => $data['opsi_harga'] ?? null,
                'foto' => $pathFoto,
                'status' => $data['status'],
                'stok' => $data['stok'],
                'aktif_online' => $data['aktif_online'] ?? 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            if ($pathFoto) {
                Storage::disk('public')->delete($pathFoto);
            }

            throw $e;
        }

        return response()->json([
            'message' => 'Menu berhasil ditambahkan.',
            'id' => $id,
            'foto' => $pathFoto,
            'foto_url' => $this->fotoUrl($pathFoto)
        ], 201);
    }

    // ======================================
    // EDIT MENU
    // ======================================

    public function update(Request $request, string $id)
    {
        [$user, $errorResponse] = $this->authorizeTenant();

        if ($errorResponse) {
            return $errorResponse;
        }

        $menu = DB::table('menus')
            ->where('id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (!$menu) {
            return response()->json([
                'message' => 'Menu tidak ditemukan atau bukan milik Anda.'
            ], 404);
        }

        $data = $request->validate([
            'nama_menu' => 'sometimes|required|string|max:255',
            'jenis_menu' => 'sometimes|required|in:satuan,prasmanan',
            'tipe_harga' => 'sometimes|required|in:tetap,nominal,potong',
            'harga' => 'sometimes|nullable|numeric|min:0',
            'opsi_harga' => 'sometimes|nullable|string',
            'foto' => 'sometimes|nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'status' => 'sometimes|nullable|string|max:50',
            'stok' => 'sometimes|nullable|integer|min:0',
            'aktif_online' => 'sometimes|boolean',
        ]);

        $fotoLama = $menu->foto;
        $fotoBaru = null;

        if ($request->hasFile('foto')) {
            $fotoBaru = $request->file('foto')->store('menu', 'public');
            $data['foto'] = $fotoBaru;
        }

        $data['updated_at'] = now();

        try {
            DB::table('menus')
                ->where('id', $id)
                ->where('tenant_id', $user->tenant_id)
                ->update($data);
        } catch (\Throwable $e) {
            if ($fotoBaru) {
                Storage::disk('public')->delete($fotoBaru);
            }

            throw $e;
        }

        // Hapus foto lama hanya setelah update database berhasil.
        if ($fotoBaru && $fotoLama) {
            Storage::disk('public')->delete($fotoLama);
        }

        return response()->json([
            'message' => 'Menu berhasil diperbarui.',
            'foto_url' => $this->fotoUrl($fotoBaru ?? $fotoLama)
        ]);
    }

    // ======================================
    // HAPUS MENU
    // ======================================

    public function destroy(string $id)
    {
        [$user, $errorResponse] = $this->authorizeTenant();

        if ($errorResponse) {
            return $errorResponse;
        }

        $menu = DB::table('menus')
            ->where('id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (!$menu) {
            return response()->json([
                'message' => 'Menu tidak ditemukan atau bukan milik Anda.'
            ], 404);
        }

        DB::table('menus')
            ->where('id', $id)
            ->where('tenant_id', $user->tenant_id)
            ->delete();

        if ($menu->foto) {
            Storage::disk('public')->delete($menu->foto);
        }

        return response()->json([
            'message' => 'Menu berhasil dihapus.'
        ]);
    }
}
