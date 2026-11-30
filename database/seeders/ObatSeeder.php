<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data obat DEMONSTRASI untuk UKK. Hanya kode, nama, dan satuan;
 * bukan rekomendasi klinis dan tidak memuat dosis.
 * Aman dijalankan berulang: obat yang kodenya sudah ada dilewati (insertOrIgnore), sehingga nama, satuan, dan status aktif tidak ditimpa.
 */
class ObatSeeder extends Seeder
{
    public function run(): void
    {
        $data = [
            ['OBT-001', 'Paracetamol', 'tablet'],
            ['OBT-002', 'Ibuprofen', 'tablet'],
            ['OBT-003', 'Asam Mefenamat', 'kapsul'],
            ['OBT-004', 'Amoksisilin', 'kapsul'],
            ['OBT-005', 'Cetirizine', 'tablet'],
            ['OBT-006', 'Loratadine', 'tablet'],
            ['OBT-007', 'Chlorpheniramine Maleat (CTM)', 'tablet'],
            ['OBT-008', 'Antasida', 'tablet'],
            ['OBT-009', 'Omeprazol', 'kapsul'],
            ['OBT-010', 'Ambroxol', 'sirup'],
            ['OBT-011', 'Salbutamol', 'tablet'],
            ['OBT-012', 'Vitamin C', 'tablet'],
            ['OBT-013', 'Vitamin B Kompleks', 'tablet'],
            ['OBT-014', 'Oralit', 'sachet'],
            ['OBT-015', 'Salep Kulit', 'tube'],
        ];

        foreach ($data as [$kode, $nama, $satuan]) {
            DB::table('obat')->insertOrIgnore([
                'kode_obat' => $kode, 'nama_obat' => $nama, 'satuan' => $satuan,
                'aktif' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}