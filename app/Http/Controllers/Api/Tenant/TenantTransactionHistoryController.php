<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

class TenantTransactionHistoryController extends Controller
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
                    'message' => 'Akses riwayat transaksi tenant tidak diizinkan.'
                ], 403)
            ];
        }

        return ['tenant_id' => (int) $user->tenant_id];
    }

    private function normalizeStatusPembayaran(?string $paymentStatus, ?string $orderStatus): string
    {
        $p = strtolower(trim((string) $paymentStatus));
        $o = strtolower(trim((string) $orderStatus));

        if (in_array($p, ['lunas', 'paid', 'settlement', 'berhasil'], true)) {
            return 'Lunas';
        }
        if (str_contains($o, 'batal')) {
            return 'Dibatalkan';
        }
        if (str_contains($o, 'lunas') || str_contains($o, 'selesai')) {
            return 'Lunas';
        }

        return 'Menunggu';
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
            ->orderByDesc('id')
            ->get();

        $orderIds = $orders->pluck('id')->all();
        $itemsByOrder = [];
        $paymentByOrder = [];

        if (!empty($orderIds) && Schema::hasTable('order_items')) {
            $itemRows = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->orderBy('id')
                ->get();

            foreach ($itemRows as $row) {
                $oid = (int) $row->order_id;
                $itemsByOrder[$oid][] = [
                    'nama' => (string) ($row->nama_item ?? $row->nama_menu ?? 'Item'),
                    'jumlah' => (int) ($row->jumlah ?? 1),
                    'harga' => (float) ($row->harga ?? 0),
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

        $bulanIndo = [
            '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
            '05' => 'Mei', '06' => 'Jun', '07' => 'Jul', '08' => 'Agt',
            '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des',
        ];

        $data = $orders->map(function (stdClass $order) use ($itemsByOrder, $paymentByOrder, $bulanIndo) {
            $oid = (int) $order->id;
            $ts = strtotime((string) $order->created_at);
            $bln = $bulanIndo[date('m', $ts)] ?? date('M', $ts);

            $jenis = ucfirst(strtolower((string) ($order->jenis ?? 'Online')));
            $payment = $paymentByOrder[$oid] ?? null;

            $metodeDefault = $jenis === 'Offline' ? 'Tunai' : 'QRIS';
            $metode = $payment?->metode ?: $metodeDefault;
            $status = $this->normalizeStatusPembayaran($payment?->status ?? null, $order->status ?? null);

            $pelangganDefault = $jenis === 'Offline' ? 'Pelanggan Offline' : 'Pelanggan';
            $pelanggan = trim((string) ($order->nama_pelanggan ?? '')) ?: $pelangganDefault;

            return [
                'id' => $oid,
                'kode' => (string) ($order->kode ?: ('TRX' . $oid)),
                'tanggal' => date('d', $ts) . ' ' . $bln . ' ' . date('Y', $ts),
                'waktu' => date('H:i', $ts),
                'pelanggan' => $pelanggan,
                'jenis' => $jenis,
                'metode' => (string) $metode,
                'status' => $status,
                'total' => (float) ($order->total ?? 0),
                'items' => $itemsByOrder[$oid] ?? [],
            ];
        });

        return response()->json([
            'data' => $data
        ]);
    }
}