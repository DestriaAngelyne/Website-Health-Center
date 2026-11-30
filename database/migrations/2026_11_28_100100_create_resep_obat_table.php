<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resep per antrean: satu baris = satu obat. Resep bersifat opsional.
     * nama_obat disalin agar riwayat tetap utuh walau master obat diubah.
     */
    public function up(): void
    {
        Schema::create('resep_obat', function (Blueprint $table) {
            $table->id();
            $table->foreignId('antrian_id')->constrained('antrian')->cascadeOnDelete();
            $table->foreignId('obat_id')->nullable()->constrained('obat')->nullOnDelete();
            $table->string('nama_obat', 150);
            $table->string('dosis', 100);
            $table->unsignedSmallInteger('jumlah');
            $table->string('aturan_pakai', 255);
            $table->string('keterangan', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resep_obat');
    }
};