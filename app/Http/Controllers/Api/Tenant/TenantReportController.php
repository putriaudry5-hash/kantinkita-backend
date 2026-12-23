<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

class TenantReportController extends Controller
{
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

        if (strtolower(trim((string) $user->role)) !== 'tenant' || empty($user->tenant_id)) {
            return [
                'error' => response()->json([
                    'message' => 'Akses laporan tenant tidak diizinkan.'
                ], 403)
            ];
        }

        return ['tenant_id' => (int) $user->tenant_id];
    }

    public function index()
    {
        $auth = $this->authorizeTenant();
        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenantId = $auth['tenant_id'];

        $orders = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->select('id', 'kode', 'tenant_id', 'jenis', 'total', 'status', 'created_at')
            ->selectRaw(
                Schema::hasColumn('orders', 'nama_pelanggan') ? 'nama_pelanggan' : 'NULL as nama_pelanggan'
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $orderIds = $orders->pluck('id')->all();
        $itemsByOrder = [];
        $paymentByOrder = [];
        $menuCategoryMap = [];

        if (!empty($orderIds) && Schema::hasTable('order_items')) {
            $itemRows = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->orderBy('id')
                ->get();

            $menuIds = $itemRows->pluck('menu_id')->filter()->unique()->all();
            if (!empty($menuIds) && Schema::hasTable('menus')) {
                $menus = DB::table('menus')
                    ->whereIn('id', $menuIds)
                    ->select('id', 'jenis_menu')
                    ->get();

                foreach ($menus as $m) {
                    $menuCategoryMap[(int) $m->id] =
                        strtolower((string) ($m->jenis_menu ?? '')) === 'prasmanan'
                            ? 'Prasmanan'
                            : 'Satuan';
                }
            }

            foreach ($itemRows as $row) {
                $oid = (int) $row->order_id;
                $menuId = isset($row->menu_id) ? (int) $row->menu_id : 0;
                $namaItem = (string) ($row->nama_item ?? $row->nama_menu ?? 'Item');
                $kategori = $menuCategoryMap[$menuId]
                    ?? (str_contains(strtolower($namaItem), 'prasmanan') ? 'Prasmanan' : 'Satuan');

                $itemsByOrder[$oid][] = [
                    'nama' => $namaItem,
                    'kategori' => $kategori,
                    'jumlah' => (int) ($row->jumlah ?? 1),
                    'harga' => (float) ($row->harga ?? 0),
                    'subtotal' => isset($row->subtotal)
                        ? (float) $row->subtotal
                        : ((int) ($row->jumlah ?? 1)) * ((float) ($row->harga ?? 0)),
                ];
            }
        }

        if (!empty($orderIds) && Schema::hasTable('payments')) {
            $paymentRows = DB::table('payments')
                ->whereIn('order_id', $orderIds)
                ->orderByDesc('id')
                ->get();

            foreach ($paymentRows as $pay) {
                $oid = (int) $pay->order_id;
                if (!isset($paymentByOrder[$oid])) {
                    $paymentByOrder[$oid] = $pay;
                }
            }
        }

        $rows = [];

        foreach ($orders as $order) {
            /** @var stdClass $order */
            $oid = (int) $order->id;
            $jenis = ucfirst(strtolower((string) ($order->jenis ?? 'Online')));
            $payment = $paymentByOrder[$oid] ?? null;
            $payStatus = strtolower((string) ($payment?->status ?? ''));
            $orderStatus = strtolower((string) ($order->status ?? ''));

            $isLunas = in_array($payStatus, ['lunas', 'paid', 'settlement', 'berhasil'], true)
                || str_contains($orderStatus, 'lunas')
                || str_contains($orderStatus, 'selesai');

            if (!$isLunas) {
                continue;
            }

            $ts = strtotime((string) $order->created_at);
            $tanggalIso = date('Y-m-d', $ts);
            $pelangganDefault = $jenis === 'Offline' ? 'Pelanggan Offline' : 'Pelanggan';
            $pelanggan = trim((string) ($order->nama_pelanggan ?? '')) ?: $pelangganDefault;
            $kode = (string) ($order->kode ?: ('TRX' . $oid));
            $orderItems = $itemsByOrder[$oid] ?? [];

            if (count($orderItems) > 0) {
                foreach ($orderItems as $idx => $it) {
                    $rows[] = [
                        'id' => count($orderItems) > 1 ? "{$kode}-" . ($idx + 1) : $kode,
                        'order_id' => $oid,
                        'tanggal' => $tanggalIso,
                        'pelanggan' => $pelanggan,
                        'jenis' => $jenis,
                        'metode' => (string) ($payment?->metode ?: ($jenis === 'Offline' ? 'Tunai' : 'QRIS')),
                        'menu' => $it['nama'],
                        'kategori' => $it['kategori'],
                        'jumlah' => $it['jumlah'],
                        'total' => $it['subtotal'],
                        'status' => 'Lunas',
                    ];
                }
            } else {
                $rows[] = [
                    'id' => $kode,
                    'order_id' => $oid,
                    'tanggal' => $tanggalIso,
                    'pelanggan' => $pelanggan,
                    'jenis' => $jenis,
                    'metode' => (string) ($payment?->metode ?: ($jenis === 'Offline' ? 'Tunai' : 'QRIS')),
                    'menu' => 'Pesanan #' . $kode,
                    'kategori' => 'Satuan',
                    'jumlah' => 1,
                    'total' => (float) ($order->total ?? 0),
                    'status' => 'Lunas',
                ];
            }
        }

        return response()->json([
            'data' => $rows,
            'tanggal_acuan' => now()->toDateString(),
        ]);
    }
}