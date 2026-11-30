<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master obat (data demonstrasi UKK, bukan rekomendasi klinis).
     */
    public function up(): void
    {
        Schema::create('obat', function (Blueprint $table) {
            $table->id();
            $table->string('kode_obat', 20)->unique();
            $table->string('nama_obat', 150);
            $table->string('satuan', 30);
            $table->boolean('aktif')->default(true);
            $table->timestamps();

            $table->index('nama_obat');
        });
    }

    /**
     * Rollback hanya menghapus tabel obat. resep_obat (yang memiliki foreign key
     * ke obat) harus di-rollback lebih dulu, lihat prosedur pemulihan.
     */
    public function down(): void
    {
        Schema::dropIfExists('obat');
    }
};