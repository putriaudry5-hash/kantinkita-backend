<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use stdClass;

class TenantOfflineOrderController extends Controller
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
                    'message' => 'Akses pesanan offline tenant tidak diizinkan.'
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

        return ['tenant' => $tenant];
    }

    private function normalizeStatus(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        if (str_contains($s, 'lunas') || str_contains($s, 'selesai')) {
            return 'Lunas';
        }
        return 'Menunggu Kasir';
    }

    private function formatOrders($orders)
    {
        $orderIds = $orders->pluck('id')->all();
        $itemsByOrder = [];

        if (!empty($orderIds) && Schema::hasTable('order_items')) {
            $rows = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $oid = (int) $row->order_id;
                $itemsByOrder[$oid][] = [
                    'menuId' => isset($row->menu_id) ? (int) $row->menu_id : null,
                    'nama' => (string) ($row->nama_item ?? $row->nama_menu ?? 'Item'),
                    'jumlah' => (int) ($row->jumlah ?? 1),
                    'harga' => (float) ($row->harga ?? 0),
                ];
            }
        }

        $bulanIndo = [
            '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
            '05' => 'Mei', '06' => 'Jun', '07' => 'Jul', '08' => 'Agt',
            '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des',
        ];

        return $orders->map(function (stdClass $order) use ($itemsByOrder, $bulanIndo) {
            $ts = strtotime((string) $order->created_at);
            $bln = $bulanIndo[date('m', $ts)] ?? date('M', $ts);
            $items = $itemsByOrder[(int) $order->id] ?? [];

            return [
                'id' => (int) $order->id,
                'kode' => (string) ($order->kode ?: ('OFF' . $order->id)),
                'pelanggan' => (string) ($order->nama_pelanggan ?? 'Pelanggan Offline'),
                'waktu' => date('H:i', $ts),
                'tanggal' => date('d', $ts) . ' ' . $bln . ' ' . date('Y', $ts),
                'status' => $this->normalizeStatus($order->status),
                'catatan' => (string) ($order->catatan ?? ''),
                'total' => (float) ($order->total ?? 0),
                'items' => $items,
            ];
        });
    }

    public function index()
    {
        $auth = $this->authorizeTenant();
        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenantId = (int) $auth['tenant']->id;

        $query = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('jenis', 'Offline')
            ->select('id', 'kode', 'tenant_id', 'total', 'status', 'created_at')
            ->selectRaw(
                Schema::hasColumn('orders', 'catatan') ? 'catatan' : 'NULL as catatan'
            )
            ->selectRaw(
                Schema::hasColumn('orders', 'nama_pelanggan') ? 'nama_pelanggan' : 'NULL as nama_pelanggan'
            )
            ->orderByDesc('id');

        return response()->json([
            'data' => $this->formatOrders($query->get())
        ]);
    }

    public function store(Request $request)
    {
        $auth = $this->authorizeTenant();
        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenant = $auth['tenant'];

        if (strtolower((string) ($tenant->status ?? 'aktif')) !== 'aktif') {
            return response()->json([
                'message' => 'Tenant sedang tidak aktif.'
            ], 422);
        }

        $validated = $request->validate([
            'pelanggan' => ['nullable', 'string', 'max:100'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menuId' => ['nullable', 'integer'],
            'items.*.nama' => ['required', 'string', 'max:255'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000'],
            'items.*.harga' => ['required', 'numeric', 'min:1', 'max:100000000'],
        ]);

        $createdOrder = DB::transaction(function () use ($validated, $tenant) {
            $total = 0;
            foreach ($validated['items'] as $item) {
                $total += (int) $item['jumlah'] * (float) $item['harga'];
            }

            if ($total > 9999999999) {
                throw ValidationException::withMessages([
                    'items' => ['Total transaksi terlalu besar.']
                ]);
            }

            $orderPayload = [
                'tenant_id' => $tenant->id,
                'kode' => 'TEMP-' . bin2hex(random_bytes(12)),
                'jenis' => 'Offline',
                'total' => $total,
                'status' => 'Menunggu Pembayaran',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('orders', 'catatan')) {
                $orderPayload['catatan'] = trim((string) ($validated['catatan'] ?? ''));
            }
            if (Schema::hasColumn('orders', 'nama_pelanggan')) {
                $orderPayload['nama_pelanggan'] = trim((string) ($validated['pelanggan'] ?? '')) ?: 'Pelanggan Offline';
            }

            $orderId = DB::table('orders')->insertGetId($orderPayload);
            $kode = $tenant->id . '.' . $orderId;

            DB::table('orders')
                ->where('id', $orderId)
                ->update([
                    'kode' => $kode,
                    'updated_at' => now(),
                ]);

            foreach ($validated['items'] as $item) {
                $jumlah = (int) $item['jumlah'];
                $harga = (float) $item['harga'];

                $itemPayload = [
                    'order_id' => $orderId,
                    'nama_item' => $item['nama'],
                    'jumlah' => $jumlah,
                    'harga' => $harga,
                    'subtotal' => $jumlah * $harga,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('order_items', 'menu_id') && !empty($item['menuId'])) {
                    $itemPayload['menu_id'] = (int) $item['menuId'];
                }

                DB::table('order_items')->insert($itemPayload);
            }

            return DB::table('orders')
                ->where('id', $orderId)
                ->select('id', 'kode', 'tenant_id', 'total', 'status', 'created_at')
                ->selectRaw(
                    Schema::hasColumn('orders', 'catatan') ? 'catatan' : 'NULL as catatan'
                )
                ->selectRaw(
                    Schema::hasColumn('orders', 'nama_pelanggan') ? 'nama_pelanggan' : 'NULL as nama_pelanggan'
                )
                ->first();
        });

        $formatted = $this->formatOrders(collect([$createdOrder]))->first();

        return response()->json([
            'message' => "Pesanan #{$formatted['kode']} disimpan. Menunggu pembayaran di Kasir Utama.",
            'data' => $formatted
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $auth = $this->authorizeTenant();
        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenantId = (int) $auth['tenant']->id;

        $validated = $request->validate([
            'pelanggan' => ['nullable', 'string', 'max:100'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menuId' => ['nullable', 'integer'],
            'items.*.nama' => ['required', 'string', 'max:255'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000'],
            'items.*.harga' => ['required', 'numeric', 'min:1', 'max:100000000'],
        ]);

        $updatedOrder = DB::transaction(function () use ($id, $tenantId, $validated) {
            $order = DB::table('orders')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->where('jenis', 'Offline')
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return ['error' => response()->json(['message' => 'Pesanan tidak ditemukan.'], 404)];
            }

            if ($this->normalizeStatus($order->status) === 'Lunas') {
                return ['error' => response()->json(['message' => 'Pesanan sudah lunas dan tidak dapat diubah.'], 422)];
            }

            $total = 0;
            foreach ($validated['items'] as $item) {
                $total += (int) $item['jumlah'] * (float) $item['harga'];
            }

            $updatePayload = [
                'total' => $total,
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('orders', 'catatan')) {
                $updatePayload['catatan'] = trim((string) ($validated['catatan'] ?? ''));
            }
            if (Schema::hasColumn('orders', 'nama_pelanggan')) {
                $updatePayload['nama_pelanggan'] = trim((string) ($validated['pelanggan'] ?? '')) ?: 'Pelanggan Offline';
            }

            DB::table('orders')->where('id', $order->id)->update($updatePayload);

            if (Schema::hasTable('order_items')) {
                DB::table('order_items')->where('order_id', $order->id)->delete();

                foreach ($validated['items'] as $item) {
                    $jumlah = (int) $item['jumlah'];
                    $harga = (float) $item['harga'];

                    $itemPayload = [
                        'order_id' => $order->id,
                        'nama_item' => $item['nama'],
                        'jumlah' => $jumlah,
                        'harga' => $harga,
                        'subtotal' => $jumlah * $harga,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    if (Schema::hasColumn('order_items', 'menu_id') && !empty($item['menuId'])) {
                        $itemPayload['menu_id'] = (int) $item['menuId'];
                    }

                    DB::table('order_items')->insert($itemPayload);
                }
            }

            $row = DB::table('orders')
                ->where('id', $order->id)
                ->select('id', 'kode', 'tenant_id', 'total', 'status', 'created_at')
                ->selectRaw(
                    Schema::hasColumn('orders', 'catatan') ? 'catatan' : 'NULL as catatan'
                )
                ->selectRaw(
                    Schema::hasColumn('orders', 'nama_pelanggan') ? 'nama_pelanggan' : 'NULL as nama_pelanggan'
                )
                ->first();

            return ['data' => $row];
        });

        if (isset($updatedOrder['error'])) {
            return $updatedOrder['error'];
        }

        $formatted = $this->formatOrders(collect([$updatedOrder['data']]))->first();

        return response()->json([
            'message' => "Pesanan #{$formatted['kode']} berhasil diperbarui.",
            'data' => $formatted
        ]);
    }

    public function destroy(int $id)
    {
        $auth = $this->authorizeTenant();
        if (isset($auth['error'])) {
            return $auth['error'];
        }

        $tenantId = (int) $auth['tenant']->id;

        $result = DB::transaction(function () use ($id, $tenantId) {
            $order = DB::table('orders')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->where('jenis', 'Offline')
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return ['error' => response()->json(['message' => 'Pesanan tidak ditemukan.'], 404)];
            }

            if ($this->normalizeStatus($order->status) === 'Lunas') {
                return ['error' => response()->json(['message' => 'Pesanan lunas tidak dapat dihapus.'], 422)];
            }

            if (Schema::hasTable('order_items')) {
                DB::table('order_items')->where('order_id', $order->id)->delete();
            }

            DB::table('orders')->where('id', $order->id)->delete();

            return ['kode' => $order->kode ?: ('OFF' . $order->id)];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return response()->json([
            'message' => "Pesanan #{$result['kode']} berhasil dihapus."
        ]);
    }
}