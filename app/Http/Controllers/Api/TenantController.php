<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class TenantController extends Controller
{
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
    // MENAMBAHKAN URL FOTO KE DATA TENANT
    // ======================================

    private function appendPhotoAttributes(Tenant $tenant): Tenant
    {
        $rawPhoto = $tenant->foto_profil
            ?? $tenant->logo
            ?? $tenant->gambar
            ?? '';

        $rawBanner = $tenant->foto_banner ?? '';

        $tenant->setAttribute(
            'foto_profil',
            $this->buildPhotoUrl((string) $rawPhoto)
        );

        $tenant->setAttribute(
            'foto_banner',
            $this->buildPhotoUrl((string) $rawBanner)
        );

        if (Schema::hasColumn('tenants', 'terima_pesanan_online')) {
            $tenant->setAttribute(
                'terima_pesanan_online',
                (bool) ($tenant->terima_pesanan_online ?? true)
            );
        } else {
            $tenant->setAttribute(
                'terima_pesanan_online',
                strtolower((string) ($tenant->status ?? 'aktif')) === 'aktif'
            );
        }

        return $tenant;
    }

    // ======================================
    // MENAMPILKAN SELURUH TENANT
    // ======================================

    public function index()
    {
        $tenants = Tenant::orderBy('id', 'asc')
            ->get()
            ->map(fn ($tenant) => $this->appendPhotoAttributes($tenant));

        return response()->json($tenants);
    }

    // ======================================
    // MENAMBAHKAN TENANT BARU
    // ======================================

    public function store(Request $request)
    {
        $emailRule = [
            'required',
            'email',
            'max:150',
            'unique:tenants,email'
        ];

        if (Schema::hasTable('users')) {
            $emailRule[] = 'unique:users,email';
        }

        $data = $request->validate([
            'nama' => 'required|string|max:150',
            'pj' => 'required|string|max:150',
            'email' => $emailRule,
            'password' => 'required|string|min:6|max:100',
            'telepon' => ['required', 'regex:/^08[0-9]{8,11}$/'],
            'jenis' => [
                'required',
                Rule::in([
                    'Menu Satuan',
                    'Prasmanan',
                    'Menu Satuan & Prasmanan'
                ])
            ],
            'lokasi' => 'required|string|max:100'
        ]);

        [$tenant, $user] = DB::transaction(function () use ($data) {
            $tenantPayload = [
                'nama' => $data['nama'],
                'pj' => $data['pj'],
                'email' => $data['email'],
                'telepon' => $data['telepon'],
                'jenis' => $data['jenis'],
                'lokasi' => $data['lokasi'],
                'status' => 'Aktif',
            ];

            $tenant = Tenant::create($tenantPayload);

            $user = null;

            if (Schema::hasTable('users')) {
                $userPayload = [
                    'name' => $data['pj'] ?: $data['nama'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                ];

                if (Schema::hasColumn('users', 'role')) {
                    $userPayload['role'] = 'tenant';
                }

                if (Schema::hasColumn('users', 'tenant_id')) {
                    $userPayload['tenant_id'] = $tenant->id;
                }

                if (Schema::hasColumn('users', 'status')) {
                    $userPayload['status'] = 'Aktif';
                }

                $user = User::create($userPayload);

                if (Schema::hasColumn('tenants', 'user_id')) {
                    $tenant->update([
                        'user_id' => $user->id
                    ]);
                }
            }

            return [
                $this->appendPhotoAttributes($tenant->fresh()),
                $user
            ];
        });

        return response()->json([
            'message' => 'Tenant dan akun login berhasil ditambahkan.',
            'data' => $tenant,
            'user_id' => $user?->id
        ], 201);
    }

    // ======================================
    // MENAMPILKAN DETAIL TENANT
    // ======================================

    public function show(string $id)
    {
        $tenant = Tenant::findOrFail($id);

        return response()->json(
            $this->appendPhotoAttributes($tenant)
        );
    }

    // ======================================
    // MENGEDIT TENANT
    // ======================================

    public function update(Request $request, string $id)
    {
        $tenant = Tenant::findOrFail($id);

        $data = $request->validate([
            'nama' => 'required|string|max:150',
            'pj' => 'required|string|max:150',
            'email' => [
                'required',
                'email',
                'max:150',
                Rule::unique('tenants', 'email')->ignore($tenant->id)
            ],
            'telepon' => ['required', 'regex:/^08[0-9]{8,11}$/'],
            'jenis' => [
                'required',
                Rule::in([
                    'Menu Satuan',
                    'Prasmanan',
                    'Menu Satuan & Prasmanan'
                ])
            ],
            'lokasi' => 'required|string|max:100'
        ]);

        DB::transaction(function () use ($tenant, $data) {
            $oldEmail = $tenant->email;

            $tenant->update($data);

            if (Schema::hasTable('users')) {
                $query = User::query();

                if (Schema::hasColumn('users', 'tenant_id')) {
                    $query->where('tenant_id', $tenant->id)
                        ->orWhere('email', $oldEmail);
                } else {
                    $query->where('email', $oldEmail);
                }

                $userUpdate = [
                    'email' => $data['email'],
                ];

                if (Schema::hasColumn('users', 'name')) {
                    $userUpdate['name'] = $data['pj'] ?: $data['nama'];
                }

                $query->update($userUpdate);
            }
        });

        return response()->json([
            'message' => 'Data tenant berhasil diperbarui.',
            'data' => $this->appendPhotoAttributes($tenant->fresh())
        ]);
    }

    // ======================================
    // MENGAKTIFKAN / MENONAKTIFKAN TENANT
    // ======================================

    public function toggleStatus(string $id)
    {
        $tenant = Tenant::findOrFail($id);

        $nextStatus = $tenant->status === 'Aktif'
            ? 'Nonaktif'
            : 'Aktif';

        DB::transaction(function () use ($tenant, $nextStatus) {
            $tenant->update([
                'status' => $nextStatus
            ]);

            if (
                Schema::hasTable('users') &&
                Schema::hasColumn('users', 'status')
            ) {
                $query = User::query();

                if (Schema::hasColumn('users', 'tenant_id')) {
                    $query->where('tenant_id', $tenant->id)
                        ->orWhere('email', $tenant->email);
                } else {
                    $query->where('email', $tenant->email);
                }

                $query->update([
                    'status' => $nextStatus
                ]);
            }
        });

        return response()->json([
            'message' => 'Status tenant berhasil diperbarui.',
            'data' => $this->appendPhotoAttributes($tenant->fresh())
        ]);
    }

    // ======================================
    // MENGHAPUS TENANT
    // ======================================

    public function destroy(string $id)
    {
        $tenant = Tenant::findOrFail($id);

        DB::transaction(function () use ($tenant) {
            if (Schema::hasTable('users')) {
                $query = User::query();

                if (Schema::hasColumn('users', 'tenant_id')) {
                    $query->where('tenant_id', $tenant->id)
                        ->orWhere('email', $tenant->email);
                } else {
                    $query->where('email', $tenant->email);
                }

                $query->delete();
            }

            $tenant->delete();
        });

        return response()->json([
            'message' => 'Tenant berhasil dihapus.'
        ]);
    }
}
