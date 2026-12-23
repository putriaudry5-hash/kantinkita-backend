<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\OfflineTransactionController;
use App\Http\Controllers\Api\OnlineTransactionController;
use App\Http\Controllers\Api\TransactionHistoryController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\AdminSettingsController;
use App\Http\Controllers\Api\GoogleCustomerAuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\HistoryController;
use App\Http\Controllers\Api\ProfileController;

use App\Http\Controllers\Api\Tenant\TenantDashboardController;
use App\Http\Controllers\Api\Tenant\TenantOnlineOrderController;
use App\Http\Controllers\Api\Tenant\TenantOfflineOrderController;
use App\Http\Controllers\Api\Tenant\TenantTransactionHistoryController;
use App\Http\Controllers\Api\Tenant\TenantReportController;
use App\Http\Controllers\Api\Tenant\TenantSettingsController;

use App\Http\Middleware\EnsureAdmin;


// ======================================
// GOOGLE LOGIN PELANGGAN
// ======================================

Route::post('/auth/google', [GoogleCustomerAuthController::class, 'login']);


// ======================================
// DATA TENANT DAN MENU (PUBLIK)
// ======================================

Route::get('/tenants', [TenantController::class, 'index']);
Route::get('/tenants/{id}', [TenantController::class, 'show']);

Route::get('/menus', [MenuController::class, 'index']);
Route::get('/menus/{id}', [MenuController::class, 'show']);


// ======================================
// BANNER DASHBOARD PELANGGAN (PUBLIK)
// ======================================

Route::get('/dashboard-banner', [
    AdminSettingsController::class,
    'publicDashboardBanner'
]);


// ======================================
// TENANT - DASHBOARD, MENU, PESANAN,
// RIWAYAT, LAPORAN & PENGATURAN
// ======================================

Route::middleware(['web', 'auth:web'])->group(function () {

    // Dashboard tenant
    Route::get('/tenant/dashboard', [TenantDashboardController::class, 'index']);

    // Kelola menu milik tenant
    Route::get('/tenant/menus', [MenuController::class, 'myMenus']);
    Route::post('/tenant/menus', [MenuController::class, 'store']);
    Route::put('/tenant/menus/{id}', [MenuController::class, 'update']);
    Route::delete('/tenant/menus/{id}', [MenuController::class, 'destroy']);

    // Pesanan online tenant
    Route::get('/tenant/online-orders', [TenantOnlineOrderController::class, 'index']);
    Route::patch('/tenant/online-orders/{id}/status', [TenantOnlineOrderController::class, 'updateStatus']);

    // Pesanan offline tenant
    Route::get('/tenant/offline-orders', [TenantOfflineOrderController::class, 'index']);
    Route::post('/tenant/offline-orders', [TenantOfflineOrderController::class, 'store']);
    Route::put('/tenant/offline-orders/{id}', [TenantOfflineOrderController::class, 'update']);
    Route::delete('/tenant/offline-orders/{id}', [TenantOfflineOrderController::class, 'destroy']);

    // Riwayat transaksi tenant
    Route::get('/tenant/transactions', [TenantTransactionHistoryController::class, 'index']);

    // Laporan penjualan tenant
    Route::get('/tenant/reports', [TenantReportController::class, 'index']);

    // Pengaturan tenant
    Route::get('/tenant/settings', [TenantSettingsController::class, 'index']);
    Route::put('/tenant/settings', [TenantSettingsController::class, 'update']);
    Route::post('/tenant/settings/photo', [TenantSettingsController::class, 'uploadPhoto']);

});


// ======================================
// PELANGGAN - WAJIB LOGIN
// ======================================

Route::middleware('auth:sanctum')->group(function () {

    // PROFIL PELANGGAN
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::post('/profile/photo', [ProfileController::class, 'updatePhoto']);


    // INFORMASI PELANGGAN YANG SEDANG LOGIN
    Route::get('/auth/me', function (Request $request) {

        $user = $request->user();

        if (
            !$user ||
            $user->role !== 'pelanggan' ||
            $user->status !== 'aktif'
        ) {
            return response()->json([
                'message' => 'Akses pelanggan tidak diizinkan.',
            ], 403);
        }

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);

    });


    // KERANJANG PELANGGAN
    Route::get('/cart', [CartController::class, 'index']);
    Route::post('/cart/items', [CartController::class, 'store']);
    Route::put('/cart/items/{id}', [CartController::class, 'update']);
    Route::delete('/cart/items/{id}', [CartController::class, 'destroy']);


    // CHECKOUT PELANGGAN
    Route::post('/checkout', [OrderController::class, 'store']);


    // RIWAYAT DAN DETAIL PESANAN
    Route::get('/history', [HistoryController::class, 'index']);
    Route::get('/history/{id}', [HistoryController::class, 'show']);

});


// ======================================
// ADMIN / KASIR UTAMA
// ======================================

Route::middleware(['web', EnsureAdmin::class])->group(function () {

    // KELOLA TENANT
    Route::post('/tenants', [TenantController::class, 'store']);
    Route::put('/tenants/{id}', [TenantController::class, 'update']);

    Route::patch(
        '/tenants/{id}/toggle-status',
        [TenantController::class, 'toggleStatus']
    );


    // KELOLA PELANGGAN
    Route::get('/admin/customers', [CustomerController::class, 'index']);

    Route::patch(
        '/admin/customers/{id}/toggle-status',
        [CustomerController::class, 'toggleStatus']
    );


    // TRANSAKSI OFFLINE
    Route::prefix('admin/offline-transactions')->group(function () {

        Route::get('/', [OfflineTransactionController::class, 'index']);
        Route::get('/search', [OfflineTransactionController::class, 'search']);

        Route::post('/{id}/confirm', [OfflineTransactionController::class, 'confirm']);

    });


    // TRANSAKSI ONLINE DAN RIWAYAT
    Route::get(
        '/admin/online-transactions',
        [OnlineTransactionController::class, 'index']
    );

    Route::get(
        '/admin/transaction-history',
        [TransactionHistoryController::class, 'index']
    );


    // LAPORAN
    Route::get('/admin/reports', [ReportController::class, 'index']);


    // PENGATURAN ADMIN
    Route::get('/admin/settings', [AdminSettingsController::class, 'index']);
    Route::put('/admin/settings', [AdminSettingsController::class, 'update']);

    // UPLOAD BANNER DASHBOARD PELANGGAN
    Route::post('/admin/dashboard-banner', [
        AdminSettingsController::class,
        'uploadDashboardBanner'
    ]);

    // GANTI PASSWORD ADMIN
    Route::post(
        '/admin/change-password',
        [AdminSettingsController::class, 'changePassword']
    );

});
