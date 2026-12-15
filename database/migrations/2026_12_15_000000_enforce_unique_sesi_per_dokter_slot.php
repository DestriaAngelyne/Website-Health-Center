<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sesi operasional bersifat per dokter.
 *
 * Dua dokter pada poli yang sama boleh memiliki sesi dengan jam buka/tutup identik,
 * masing-masing dengan antrean dan kuotanya sendiri. Yang tidak boleh terjadi adalah
 * satu dokter memiliki dua sesi untuk poli + tanggal + slot jam yang sama.
 *
 * Karena itu index unik (poli_id, tanggal) dan (poli_id, dokter_id, tanggal) tidak lagi
 * sesuai aturan aplikasi dan harus digantikan index unik per slot.
 *
 * Index lama tidak dihapus begitu saja, melainkan diturunkan menjadi index biasa
 * (non-unique) dengan nama dan kolom yang sama. Dengan begitu rollback tetap tahu
 * index mana yang sebelumnya ada dan tidak perlu menebak atau mengubah data.
 */
return new class extends Migration
{
    /** Index unik target: satu sesi per dokter per poli/tanggal/slot jam. */
    private const KOLOM_SLOT = ['poli_id', 'dokter_id', 'tanggal', 'jam_buka', 'jam_tutup'];

    private const NAMA_INDEX_SLOT = 'sesi_antrian_poli_dokter_tanggal_slot_unique';

    /** Index lama yang tidak mengizinkan sesi per dokter per slot. */
    private const INDEX_LAMA = [
        ['poli_id', 'tanggal'],
        ['poli_id', 'dokter_id', 'tanggal'],
    ];

    public function up(): void
    {
        $this->pastikanTidakAdaKonflik();

        $indexes = Schema::getIndexes('sesi_antrian');

        $indexLama = collect($indexes)->filter(
            fn (array $index) => $index['unique'] && in_array($index['columns'], self::INDEX_LAMA, true)
        );

        $sudahAda = collect($indexes)->contains(
            fn (array $index) => $index['unique'] && $index['columns'] === self::KOLOM_SLOT
        );

        if ($indexLama->isEmpty() && $sudahAda) {
            return;
        }

        Schema::table('sesi_antrian', function (Blueprint $table) use ($indexLama, $sudahAda) {
            // Index baru dibuat lebih dulu: bila pembuatan gagal karena duplikasi,
            // index lama masih utuh dan tidak ada index yang hilang.
            if (!$sudahAda) {
                $table->unique(self::KOLOM_SLOT, self::NAMA_INDEX_SLOT);
            }

            foreach ($indexLama as $index) {
                // Diturunkan menjadi index biasa dengan nama dan kolom yang sama.
                $table->dropUnique($index['name']);
                $table->index($index['columns'], $index['name']);
            }
        });
    }

    public function down(): void
    {
        $indexes = Schema::getIndexes('sesi_antrian');

        $indexSlot = collect($indexes)->first(
            fn (array $index) => $index['unique'] && $index['columns'] === self::KOLOM_SLOT
        );

        if (!$indexSlot) {
            return;
        }

        // Index lama yang diturunkan pada up(): non-unique dengan kolom yang sama.
        $indexLamaTurun = collect($indexes)->filter(
            fn (array $index) => !$index['unique']
                && in_array($index['columns'], self::INDEX_LAMA, true)
                && str_ends_with((string) $index['name'], '_unique')
        );

        // Kembalikan status unik index lama hanya bila data saat ini mendukungnya.
        // Bila tidak, batalkan rollback tanpa mengubah index maupun data.
        foreach ($indexLamaTurun as $index) {
            $this->pastikanBisaDibuatKembali($index['columns']);
        }

        Schema::table('sesi_antrian', function (Blueprint $table) use ($indexSlot, $indexLamaTurun) {
            $table->dropUnique($indexSlot['name']);

            foreach ($indexLamaTurun as $index) {
                $table->dropIndex($index['name']);
                $table->unique($index['columns'], $index['name']);
            }
        });
    }

    /**
     * Sesi ganda untuk dokter + slot yang sama membuat index baru tidak bisa dibuat.
     * Deteksi lebih dulu dan hentikan tanpa mengubah baris sesi apa pun.
     */
    private function pastikanTidakAdaKonflik(): void
    {
        $konflik = DB::table('sesi_antrian')
            ->select('poli_id', 'dokter_id', 'tanggal', 'jam_buka', 'jam_tutup')
            ->selectRaw('COUNT(*) AS jumlah')
            ->groupBy('poli_id', 'dokter_id', 'tanggal', 'jam_buka', 'jam_tutup')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if (!$konflik) {
            return;
        }

        throw new \RuntimeException(
            "Migration dibatalkan: poli_id {$konflik->poli_id} / dokter_id {$konflik->dokter_id} "
            . "terdapat {$konflik->jumlah} sesi pada tanggal {$konflik->tanggal} "
            . "dengan slot jam {$konflik->jam_buka}-{$konflik->jam_tutup}. "
            . 'Sesi ganda per dokter/slot harus diselesaikan manual sebelum migration ini dijalankan. '
            . 'Tidak ada data sesi yang diubah.'
        );
    }

    /**
     * Pastikan index unik lama masih bisa dibuat pada data saat ini.
     */
    private function pastikanBisaDibuatKembali(array $kolom): void
    {
        $kolom = array_values($kolom);

        $konflik = DB::table('sesi_antrian')
            ->select($kolom)
            ->selectRaw('COUNT(*) AS jumlah')
            ->groupBy($kolom)
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if (!$konflik) {
            return;
        }

        $ketMU = collect($kolom)
            ->map(fn (string $kolom) => "{$kolom} {$konflik->{$kolom}}")
            ->implode(', ');

        throw new \RuntimeException(
            "Rollback dibatalkan: kombinasi {$ketMU} memiliki {$konflik->jumlah} sesi, sehingga index "
            . 'unik lama (' . implode(', ', $kolom) . ') tidak dapat dibuat kembali. '
            . 'Tidak ada data sesi yang diubah.'
        );
    }
};
