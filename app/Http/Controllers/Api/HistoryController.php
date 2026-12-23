<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HistoryController extends Controller
{
    // ======================================
    // MEMBUAT URL FOTO MENU
    // ======================================

    private function fotoMenuUrl($foto)
    {
        if (!$foto) {
            return null;
        }

        $foto = trim($foto);

        if (
            str_starts_with($foto, 'http://') ||
            str_starts_with($foto, 'https://')
        ) {
            return $foto;
        }

        $foto = ltrim($foto, '/');
        $foto = preg_replace('/^public\//', '', $foto);

        if (str_starts_with($foto, 'storage/')) {
            $foto = substr($foto, strlen('storage/'));
        }

        return asset('storage/' . $foto);
    }

    // ======================================
    // MENGAMBIL ITEM BESERTA FOTO MENU
    // ======================================

    private function ambilItems($orderId, $tenantId)
    {
        $items = DB::table('order_items')
            ->where('order_id', $orderId)
            ->select(
                'id',
                'nama_item',
                'jumlah',
                'harga',
                'subtotal'
            )
            ->get();

        return $items->map(function ($item) use ($tenantId) {

            // Cari foto menu berdasarkan nama menu dan tenant.
            $menu = DB::table('menus')
                ->where('tenant_id', $tenantId)
                ->where('nama_menu', $item->nama_item)
                ->select('foto')
                ->first();

            return [
                'id' => $item->id,
                'nama_menu' => $item->nama_item,
                'quantity' => (int) $item->jumlah,
                'harga' => (float) $item->harga,
                'subtotal' => (float) $item->subtotal,

                // Foto menu dari tabel menus.
                'foto' => $menu
                    ? $menu->foto
                    : null,

                'foto_url' => $menu
                    ? $this->fotoMenuUrl($menu->foto)
                    : null,
            ];
        });
    }

    // ======================================
    // MENAMPILKAN RIWAYAT PESANAN PELANGGAN
    // ======================================

    public function index(Request $request)
    {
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

        $pesanan = DB::table('orders')
            ->leftJoin(
                'tenants',
                'orders.tenant_id',
                '=',
                'tenants.id'
            )
            ->leftJoin(
                'payments',
                'orders.id',
                '=',
                'payments.order_id'
            )
            ->where('orders.user_id', $user->id)
            ->select(
                'orders.id',
                'orders.kode',
                'orders.tenant_id',
                'orders.jenis',
                'orders.total',
                'orders.status',
                'orders.status_pesanan',
                'orders.created_at',
                'tenants.nama as nama_tenant',
                'payments.metode',
                'payments.status as status_pembayaran',
                'payments.jumlah_bayar',
                'payments.paid_at'
            )
            ->orderByDesc('orders.created_at')
            ->get();

        $hasil = $pesanan->map(function ($order) {

            $items = $this->ambilItems(
                $order->id,
                $order->tenant_id
            );

            return [
                'id' => $order->id,
                'order_id' => $order->id,
                'kode' => $order->kode,
                'tenant_id' => $order->tenant_id,
                'nama_tenant' => $order->nama_tenant ?? 'Tenant KantinKita',
                'jenis' => $order->jenis,
                'total' => (float) $order->total,
                'total_harga' => (float) $order->total,

                'status' => $order->status,
                'status_pesanan' => $order->status_pesanan ?? 'Baru',
                'status_pembayaran' => $order->status_pembayaran ?? 'Menunggu',

                'metode' => $order->metode,
                'tanggal' => $order->created_at,
                'created_at' => $order->created_at,
                'paid_at' => $order->paid_at,

                'items' => $items,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Riwayat pesanan berhasil diambil.',
            'data' => $hasil,
        ]);
    }

    // ======================================
    // MENAMPILKAN DETAIL PESANAN PELANGGAN
    // ======================================

    public function show(Request $request, $id)
    {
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

        $order = DB::table('orders')
            ->leftJoin(
                'tenants',
                'orders.tenant_id',
                '=',
                'tenants.id'
            )
            ->leftJoin(
                'payments',
                'orders.id',
                '=',
                'payments.order_id'
            )
            ->where('orders.id', $id)
            ->where('orders.user_id', $user->id)
            ->select(
                'orders.id',
                'orders.kode',
                'orders.tenant_id',
                'orders.jenis',
                'orders.total',
                'orders.status',
                'orders.status_pesanan',
                'orders.created_at',
                'tenants.nama as nama_tenant',
                'payments.metode',
                'payments.status as status_pembayaran',
                'payments.jumlah_bayar',
                'payments.paid_at'
            )
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan tidak ditemukan.',
            ], 404);
        }

        $items = $this->ambilItems(
            $order->id,
            $order->tenant_id
        );

        $hasil = [
            'id' => $order->id,
            'order_id' => $order->id,
            'kode' => $order->kode,
            'tenant_id' => $order->tenant_id,
            'nama_tenant' => $order->nama_tenant ?? 'Tenant KantinKita',
            'jenis' => $order->jenis,
            'total' => (float) $order->total,
            'total_harga' => (float) $order->total,

            'status' => $order->status,
            'status_pesanan' => $order->status_pesanan ?? 'Baru',
            'status_pembayaran' => $order->status_pembayaran ?? 'Menunggu',

            'metode' => $order->metode,
            'jumlah_bayar' => (float) ($order->jumlah_bayar ?? 0),
            'tanggal' => $order->created_at,
            'created_at' => $order->created_at,
            'paid_at' => $order->paid_at,

            'items' => $items,
        ];

        return response()->json([
            'success' => true,
            'message' => 'Detail pesanan berhasil diambil.',
            'data' => $hasil,
        ]);
    }
}
