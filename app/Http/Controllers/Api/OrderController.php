<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function store(Request $request)
    {
        // 1. Validasi data dari frontend
        $validated = $request->validate([
            'cart_item_ids' => ['required', 'array', 'min:1'],
            'cart_item_ids.*' => ['required', 'integer', 'distinct'],
            'metode' => ['required', 'string', 'in:QRIS,DANA,OVO,GoPay'],
        ]);

        // 2. Pastikan yang melakukan checkout adalah pelanggan
        $user = $request->user();

        if (
            !$user ||
            $user->role !== 'pelanggan' ||
            $user->status !== 'aktif'
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Akses pelanggan tidak diizinkan.',
            ], 403);
        }

        // ID yang dikirim adalah ID cart_items, bukan ID menu.
        $cartItemIds = $validated['cart_item_ids'];
        $metodePilihan = $validated['metode'];

        // 3. Proses checkout dalam satu transaksi database
        $hasil = DB::transaction(function () use (
            $user,
            $cartItemIds,
            $metodePilihan
        ) {
            // Cari keranjang milik pelanggan
            $cart = DB::table('carts')
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$cart) {
                throw ValidationException::withMessages([
                    'cart' => ['Keranjang tidak ditemukan.'],
                ]);
            }

            // Ambil hanya item yang dipilih pelanggan
            $cartItems = DB::table('cart_items')
                ->where('cart_id', $cart->id)
                ->whereIn('id', $cartItemIds)
                ->lockForUpdate()
                ->get();

            // Pastikan semua ID benar-benar milik keranjang pelanggan
            if ($cartItems->count() !== count($cartItemIds)) {
                throw ValidationException::withMessages([
                    'cart_item_ids' => [
                        'Ada item keranjang yang tidak ditemukan.',
                    ],
                ]);
            }

            // 4. Pastikan semua item berasal dari satu tenant
            $tenantIds = $cartItems
                ->pluck('tenant_id')
                ->unique()
                ->values();

            if ($tenantIds->count() !== 1) {
                throw ValidationException::withMessages([
                    'cart_item_ids' => [
                        'Checkout hanya dapat dilakukan untuk satu tenant.',
                    ],
                ]);
            }

            $tenantId = $tenantIds->first();

            // Periksa tenant
            $tenant = DB::table('tenants')
                ->where('id', $tenantId)
                ->first();

            if (!$tenant || $tenant->status !== 'Aktif') {
                throw ValidationException::withMessages([
                    'tenant' => ['Tenant sedang tidak aktif.'],
                ]);
            }

            // 5. Periksa menu yang dipesan
            $menuIds = $cartItems
                ->pluck('menu_id')
                ->unique()
                ->values();

            $menus = DB::table('menus')
                ->whereIn('id', $menuIds)
                ->where('tenant_id', $tenantId)
                ->get()
                ->keyBy('id');

            $totalHarga = 0;
            $totalItem = 0;
            $detailPesanan = [];

            foreach ($cartItems as $item) {
                $menu = $menus->get($item->menu_id);

                if (!$menu) {
                    throw ValidationException::withMessages([
                        'menu' => ['Ada menu yang tidak ditemukan.'],
                    ]);
                }

                if (
                    $menu->status !== 'tersedia' ||
                    !$menu->aktif_online
                ) {
                    throw ValidationException::withMessages([
                        'menu' => [
                            'Menu ' . $menu->nama_menu .
                            ' sedang tidak tersedia untuk pemesanan online.',
                        ],
                    ]);
                }

                $harga = (float) $item->selected_price;
                $jumlah = (int) $item->quantity;

                if ($harga < 0 || $jumlah < 1) {
                    throw ValidationException::withMessages([
                        'cart' => ['Harga atau jumlah menu tidak valid.'],
                    ]);
                }

                $subtotal = $harga * $jumlah;

                $totalHarga += $subtotal;
                $totalItem += $jumlah;

                $detailPesanan[] = [
                    'nama_item' => $menu->nama_menu,
                    'jumlah' => $jumlah,
                    'harga' => $harga,
                    'subtotal' => $subtotal,
                ];
            }

            // 6. Buat kode pesanan
            $kodePesanan = 'KK-' .
                now()->format('Ymd') . '-' .
                Str::upper(Str::random(8));

            $waktuSekarang = now();

            // 7. Simpan data ke tabel orders
            $orderId = DB::table('orders')->insertGetId([
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'kode' => $kodePesanan,
                'jenis' => 'Online',
                'total' => $totalHarga,
                'status' => 'Menunggu Pembayaran',
                'created_at' => $waktuSekarang,
                'updated_at' => $waktuSekarang,
            ]);

            // 8. Simpan rincian pesanan ke order_items
            foreach ($detailPesanan as $detail) {
                DB::table('order_items')->insert([
                    'order_id' => $orderId,
                    'nama_item' => $detail['nama_item'],
                    'jumlah' => $detail['jumlah'],
                    'harga' => $detail['harga'],
                    'subtotal' => $detail['subtotal'],
                    'created_at' => $waktuSekarang,
                    'updated_at' => $waktuSekarang,
                ]);
            }

            // 9. Simpan pembayaran ke tabel payments
            // QRIS, DANA, OVO, dan GoPay sementara dicatat
            // sebagai Online karena enum database saat ini Cash/Online.
            DB::table('payments')->insert([
                'order_id' => $orderId,
                'metode' => 'Online',
                'jumlah_bayar' => $totalHarga,
                'uang_diterima' => null,
                'kembalian' => 0,
                'status' => 'Menunggu',
                'paid_at' => null,
                'created_at' => $waktuSekarang,
                'updated_at' => $waktuSekarang,
            ]);

            // 10. Hapus hanya item yang berhasil di-checkout
            DB::table('cart_items')
                ->where('cart_id', $cart->id)
                ->whereIn('id', $cartItemIds)
                ->delete();

            // 11. Kembalikan data pesanan ke frontend
            return [
                'order_id' => $orderId,
                'kode' => $kodePesanan,
                'tenant_id' => $tenantId,
                'nama_tenant' => $tenant->nama,
                'total_item' => $totalItem,
                'total_harga' => $totalHarga,
                'metode' => $metodePilihan,
                'status_pesanan' => 'Menunggu Pembayaran',
                'status_pembayaran' => 'Menunggu',
                'items' => $detailPesanan,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Pesanan berhasil dibuat.',
            'data' => $hasil,
        ], 201);
    }
}
