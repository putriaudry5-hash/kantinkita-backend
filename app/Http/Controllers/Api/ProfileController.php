<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProfileController extends Controller
{
    // Mengambil profil pelanggan
    public function show(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->role !== 'pelanggan' || $user->status !== 'aktif') {
            return response()->json([
                'message' => 'Akses pelanggan tidak diizinkan.',
            ], 403);
        }

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'foto_profil' => $user->foto_profil,
                'foto_profil_url' => $user->foto_profil
                    ? asset('storage/' . $user->foto_profil)
                    : null,
            ],
        ]);
    }

    // Mengunggah foto profil baru
    public function updatePhoto(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->role !== 'pelanggan' || $user->status !== 'aktif') {
            return response()->json([
                'message' => 'Akses pelanggan tidak diizinkan.',
            ], 403);
        }

        $request->validate([
            'foto_profil' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
            ],
        ], [
            'foto_profil.required' => 'Silakan pilih foto profil.',
            'foto_profil.image' => 'File harus berupa gambar.',
            'foto_profil.mimes' => 'Format foto harus JPG, JPEG, PNG, atau WEBP.',
            'foto_profil.max' => 'Ukuran foto maksimal 2 MB.',
        ]);

        // Hapus foto lama jika ada
        if ($user->foto_profil) {
            Storage::disk('public')->delete($user->foto_profil);
        }

        // Simpan foto baru
        $path = $request->file('foto_profil')->store('foto-profil', 'public');

        // Simpan lokasi foto ke database
        $user->foto_profil = $path;
        $user->save();

        return response()->json([
            'message' => 'Foto profil berhasil diperbarui.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'foto_profil' => $user->foto_profil,
                'foto_profil_url' => asset('storage/' . $user->foto_profil),
            ],
        ]);
    }
}
