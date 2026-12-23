<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table) {
            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->cascadeOnDelete();

            $table->string('nama_menu');
            $table->string('jenis_menu')->default('satuan');

            $table->string('tipe_harga')->default('tetap');
            $table->unsignedBigInteger('harga')->default(0);
            $table->json('opsi_harga')->nullable();

            $table->string('foto')->nullable();

            $table->string('status')->default('tersedia');
            $table->unsignedInteger('stok')->default(0);

            $table->boolean('aktif_online')->default(true);

            $table->timestamps();

            $table->index(['tenant_id', 'aktif_online']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menus');
    }
};
