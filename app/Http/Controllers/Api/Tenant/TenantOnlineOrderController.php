<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

class TenantOnlineOrderController extends Controller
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

        if (
            strtolower(trim((string) $user->role)) !== 'tenant' ||
            empty($user->tenant_id)
        ) {
            return [
                'error' => response()->json([
                    'message' => 'Akses pesanan online tenant tidak diizinkan.'
                ], 403)
            ];
        }

        return ['tenant_id' => (int) $user->tenant_id];
    }

    private function normalizeStatus(?string $status): string
    {
        $s = strtolower(trim((string) $status));

        if ($s === 'selesai') {
            return 'Selesai';
        }

        if ($s === 'siap diambil' || $s === 'siap') {
            return 'Siap Diambil';
        }

        if ($s === 'diproses' || str_contains($s, 'proses')) {
            return 'Diproses';
        }

        return 'Baru';
    }

    public function index()
    {
        $auth = $this->authorizeTenant();

        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenantId = $auth['tenant_id'];

        $orders = DB::table('orders')
            ->leftJoin('payments', function ($join) {
                $join->on('payments.order_id', '=', 'orders.id')
                    ->where('payments.metode', '=', 'Online');
            })
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.jenis', 'Online')
            ->select(
                'orders.id',
                'orders.kode',
                'orders.tenant_id',
                'orders.total',
                'orders.status as status_pembayaran_order',
                'orders.status_pesanan',
                'orders.created_at',
                'payments.metode',
                'payments.status as status_pembayaran'
            )
            ->selectRaw(
                Schema::hasColumn('orders', 'catatan')
                    ? 'orders.catatan'
                    : 'NULL as catatan'
            )
            ->selectRaw(
                Schema::hasColumn('orders', 'nama_pelanggan')
                    ? 'orders.nama_pelanggan'
                    : 'NULL as nama_pelanggan'
            )
            ->orderByDesc('orders.id')
            ->get();

        $orderIds = $orders->pluck('id')->all();
        $itemsByOrder = [];

        if (!empty($orderIds) && Schema::hasTable('order_items')) {
            $allItems = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->orderBy('id')
                ->get();

            foreach ($allItems as $item) {
                $oid = (int) $item->order_id;

                $itemsByOrder[$oid][] = [
                    'nama' => (string) (
                        $item->nama_item ?? $item->nama_menu ?? 'Menu'
                    ),
                    'detail' => (string) (
                        $item->detail ?? $item->catatan ?? ''
                    ),
                    'jumlah' => (int) ($item->jumlah ?? 1),
                    'harga' => (float) ($item->harga ?? 0),
                ];
            }
        }

        $bulanIndo = [
            '01' => 'Jan',
            '02' => 'Feb',
            '03' => 'Mar',
            '04' => 'Apr',
            '05' => 'Mei',
            '06' => 'Jun',
            '07' => 'Jul',
            '08' => 'Agt',
            '09' => 'Sep',
            '10' => 'Okt',
            '11' => 'Nov',
            '12' => 'Des',
        ];

        $data = $orders->map(function (stdClass $order) use (
            $itemsByOrder,
            $bulanIndo
        ) {
            $ts = strtotime((string) $order->created_at);

            $bln = $bulanIndo[date('m', $ts)] ?? date('M', $ts);

            $items = $itemsByOrder[(int) $order->id] ?? [];

            // Progres pesanan berasal dari kolom status_pesanan.
            $statusPesanan = $this->normalizeStatus(
                $order->status_pesanan ?? 'Baru'
            );

            // Status pembayaran tetap terpisah.
            $rawBayar = strtolower(trim((string) (
                $order->status_pembayaran
                ?? $order->status_pembayaran_order
                ?? ''
            )));

            $pembayaran = in_array(
                $rawBayar,
                ['lunas', 'paid', 'settlement', 'berhasil'],
                true
            )
                ? 'Lunas'
                : (
                    $rawBayar !== ''
                        ? ucfirst($rawBayar)
                        : 'Menunggu'
                );

            return [
                'id' => (int) $order->id,
                'kode' => (string) (
                    $order->kode ?: ('PSN' . $order->id)
                ),
                'pelanggan' => (string) (
                    $order->nama_pelanggan ?: 'Pelanggan'
                ),
                'waktu' => date('H:i', $ts),
                'tanggal' => date('d', $ts) . ' ' . $bln . ' ' . date('Y', $ts),
                'metode' => (string) ($order->metode ?: 'QRIS'),
                'pembayaran' => $pembayaran,
                'status' => $statusPesanan,
                'status_pesanan' => $statusPesanan,
                'catatan' => (string) ($order->catatan ?? ''),
                'total' => (float) ($order->total ?? 0),
                'items' => $items,
            ];
        });

        return response()->json([
            'data' => $data
        ]);
    }

    public function updateStatus(Request $request, int $id)
    {
        $auth = $this->authorizeTenant();

        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenantId = $auth['tenant_id'];

        $validated = $request->validate([
            'status' => [
                'required',
                'string',
                'in:Baru,Diproses,Siap Diambil,Selesai'
            ]
        ]);

        $order = DB::table('orders')
            ->where('id', $id)
            ->where('tenant_id', $tenantId)
            ->where('jenis', 'Online')
            ->first();

        if (!$order) {
            return response()->json([
                'message' => 'Pesanan online tidak ditemukan.'
            ], 404);
        }

        // Periksa pembayaran tanpa mengubah status pembayaran.
        $payment = DB::table('payments')
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->first();

        if ($payment) {
            $rawBayar = strtolower(trim((string) $payment->status));

            $sudahLunas = in_array(
                $rawBayar,
                ['lunas', 'paid', 'settlement', 'berhasil'],
                true
            );

            if (!$sudahLunas) {
                return response()->json([
                    'message' => 'Pesanan belum lunas. Tunggu konfirmasi pembayaran.'
                ], 422);
            }
        }

        // Hanya kolom progres pesanan yang diperbarui.
        DB::table('orders')
            ->where('id', $order->id)
            ->update([
                'status_pesanan' => $validated['status'],
                'updated_at' => now()
            ]);

        return response()->json([
            'message' => "Pesanan #{$order->kode} berhasil diubah menjadi {$validated['status']}.",
            'status' => $validated['status'],
            'status_pesanan' => $validated['status']
        ]);
    }
}
