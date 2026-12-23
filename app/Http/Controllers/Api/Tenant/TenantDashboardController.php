<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantDashboardController extends Controller
{
    public function index()
    {
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'message' => 'Sesi login berakhir. Silakan login kembali.'
            ], 401);
        }

        if (strtolower(trim((string) $user->role)) !== 'tenant' || empty($user->tenant_id)) {
            return response()->json([
                'message' => 'Akses dashboard tenant tidak diizinkan.'
            ], 403);
        }

        $tenant = DB::table('tenants')
            ->where('id', $user->tenant_id)
            ->first();

        if (!$tenant) {
            return response()->json([
                'message' => 'Data tenant tidak ditemukan.'
            ], 404);
        }

        $jamSlot = ['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00'];
        $grafikHariIni = array_map(fn ($jam) => ['jam' => $jam, 'nilai' => 0], $jamSlot);
        $grafikKemarin = array_map(fn ($jam) => ['jam' => $jam, 'nilai' => 0], $jamSlot);

        $transaksiHariIni = 0;
        $onlineHariIni = 0;
        $offlineHariIni = 0;
        $pesananDiproses = 0;
        $pesananOnlineMasuk = 0;
        $pendapatanHariIni = 0;
        $pendapatanKemarin = 0;
        $transaksiTerbaru = [];
        $statusCounts = [
            'pesanan_baru' => 0,
            'diproses' => 0,
            'siap_diambil' => 0,
            'selesai' => 0,
        ];

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'tenant_id')) {
            $today = now()->toDateString();
            $yesterday = now()->subDay()->toDateString();

            $rowsToday = DB::table('orders')
                ->where('tenant_id', $tenant->id)
                ->whereDate('created_at', $today)
                ->get();

            $transaksiHariIni = $rowsToday->count();

            foreach ($rowsToday as $row) {
                $total = (float) ($row->total ?? 0);
                $jenis = strtolower((string) ($row->jenis ?? 'online'));
                $status = strtolower((string) ($row->status ?? ''));

                $pendapatanHariIni += $total;

                if ($jenis === 'offline') {
                    $offlineHariIni++;
                } else {
                    $onlineHariIni++;
                }

                if (str_contains($status, 'baru') || str_contains($status, 'menunggu')) {
                    $statusCounts['pesanan_baru']++;
                    if ($jenis === 'online') {
                        $pesananOnlineMasuk++;
                    }
                } elseif (str_contains($status, 'proses')) {
                    $statusCounts['diproses']++;
                    $pesananDiproses++;
                } elseif (str_contains($status, 'siap')) {
                    $statusCounts['siap_diambil']++;
                } elseif (str_contains($status, 'selesai') || str_contains($status, 'lunas')) {
                    $statusCounts['selesai']++;
                }

                if (!empty($row->created_at)) {
                    $jam = date('H:00', strtotime((string) $row->created_at));
                    foreach ($grafikHariIni as &$slot) {
                        if ($slot['jam'] === $jam) {
                            $slot['nilai'] += round($total / 1000);
                        }
                    }
                    unset($slot);
                }
            }

            $rowsYesterday = DB::table('orders')
                ->where('tenant_id', $tenant->id)
                ->whereDate('created_at', $yesterday)
                ->get();

            foreach ($rowsYesterday as $row) {
                $total = (float) ($row->total ?? 0);
                $pendapatanKemarin += $total;

                if (!empty($row->created_at)) {
                    $jam = date('H:00', strtotime((string) $row->created_at));
                    foreach ($grafikKemarin as &$slot) {
                        if ($slot['jam'] === $jam) {
                            $slot['nilai'] += round($total / 1000);
                        }
                    }
                    unset($slot);
                }
            }

            $recentRows = DB::table('orders')
                ->where('tenant_id', $tenant->id)
                ->orderByDesc('id')
                ->limit(5)
                ->get();

            foreach ($recentRows as $row) {
                $transaksiTerbaru[] = [
                    'kode' => $row->kode ?? ('#TRX' . $row->id),
                    'waktu' => !empty($row->created_at)
                        ? date('H:i', strtotime((string) $row->created_at))
                        : '-',
                    'pelanggan' => '-',
                    'total' => (float) ($row->total ?? 0),
                    'jenis' => ucfirst((string) ($row->jenis ?? 'Online')),
                    'status' => (string) ($row->status ?? 'Pesanan Baru'),
                ];
            }
        }

        $pertumbuhanPersen = $pendapatanKemarin > 0
            ? (int) round((($pendapatanHariIni - $pendapatanKemarin) / $pendapatanKemarin) * 100)
            : 0;

        return response()->json([
            'tenant' => [
                'id' => $tenant->id,
                'nama' => $tenant->nama ?? 'Tenant',
                'jenis' => $tenant->jenis ?? '',
                'status' => $tenant->status ?? 'Aktif',
                'online_aktif' => strtolower((string) ($tenant->status ?? 'aktif')) === 'aktif',
            ],
            'stats' => [
                'transaksi_hari_ini' => $transaksiHariIni,
                'online_hari_ini' => $onlineHariIni,
                'offline_hari_ini' => $offlineHariIni,
                'pesanan_diproses' => $pesananDiproses,
                'pesanan_online_masuk' => $pesananOnlineMasuk,
                'pendapatan_hari_ini' => $pendapatanHariIni,
                'pertumbuhan_persen' => $pertumbuhanPersen,
            ],
            'status_counts' => $statusCounts,
            'transaksi_terbaru' => $transaksiTerbaru,
            'grafik' => [
                'hari_ini' => $grafikHariIni,
                'kemarin' => $grafikKemarin,
            ],
        ]);
    }
}