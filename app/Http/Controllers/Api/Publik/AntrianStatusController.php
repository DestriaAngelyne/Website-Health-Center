<?php

namespace App\Http\Controllers\Api\Publik;

use App\Http\Controllers\Controller;
use App\Models\Antrian;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AntrianStatusController extends Controller
{
    /**
     * GET /api/antrian/status?nomor=F-001
     * Public endpoint — tidak butuh login
     */
    public function show(Request $request)
    {
        $nomor = trim($request->query('nomor', ''));
        $id   = $request->query('id');

        if (empty($nomor) && empty($id)) {
            return response()->json([
                'message' => 'Parameter nomor wajib diisi.',
            ], 422);
        }

        // Cari antrian berdasarkan nomor_display atau gabungan kode+nomor
        $antrian = Antrian::with(['dokter', 'poli', 'sesiAntrian'])
            ->whereDate('tanggal', today())
            ->when(
                $id !== null && $id !== '',
                fn ($query) => $query->whereKey((int) $id),
                fn ($query) => $query->where(function ($q) use ($nomor) {
                    // Format: F-001 → kode_antrian=F, nomor_antrian=1
                    $q->whereRaw("CONCAT(kode_antrian, '-', LPAD(nomor_antrian, 3, '0')) = ?", [$nomor]);

                    // Kalau ada kolom nomor_display langsung (nama tabel diambil dari model)
                    if (Schema::hasColumn((new Antrian())->getTable(), 'nomor_display')) {
                        $q->orWhere('nomor_display', $nomor);
                    }
                })
            )
            ->first();

        if (! $antrian) {
            $label = $nomor !== '' ? $nomor : "id {$id}";

            return response()->json([
                'message' => "Nomor antrian \"{$label}\" tidak ditemukan.",
            ], 404);
        }

        $sesi   = $antrian->sesiAntrian;
        $dokter = $antrian->dokter;
        $poli   = $antrian->poli;

        // Hitung posisi dalam antrian (berapa yang masih menunggu di depan)
        $posisi = null;
        $totalAntrian   = 0;
        $sudahDilayani  = 0;

        if ($sesi && $antrian->status === 'menunggu') {
            $posisi = Antrian::where('sesi_antrian_id', $sesi->id)
                ->where('status', 'menunggu')
                ->where('nomor_antrian', '<', $antrian->nomor_antrian)
                ->count();

            $totalAntrian = Antrian::where('sesi_antrian_id', $sesi->id)
                ->whereNotIn('status', ['batal'])
                ->count();

            $sudahDilayani = Antrian::where('sesi_antrian_id', $sesi->id)
                ->whereIn('status', ['selesai'])
                ->count();
        }

        return response()->json([
            'data' => [
                // Identitas antrian
                // Jaminan (BPJS/Umum) sengaja tidak ditampilkan: nomor tiket berurutan sehingga
                // mudah ditebak, dan jaminan termasuk data pasien yang tidak perlu terbuka untuk publik.
                'nomor_antrian'  => $antrian->nomor_antrian,
                'kode_antrian'   => $antrian->kode_antrian,
                'nomor_display'  => $antrian->kode_antrian . '-' . str_pad($antrian->nomor_antrian, 3, '0', STR_PAD_LEFT),
                'status'         => $antrian->status,

                // Info sesi & jadwal
                'tanggal'        => $sesi?->tanggal,
                'jam_buka'       => $sesi ? substr($sesi->jam_buka,  0, 5) : null,
                'jam_tutup'      => $sesi ? substr($sesi->jam_tutup, 0, 5) : null,

                // Info poli & dokter
                'nama_poli'      => $poli?->nama ?? $poli?->nama_poli ?? '-',
                'nama_dokter'    => $dokter?->nama ?? $dokter?->nama_dokter ?? '-',

                // Posisi antrian
                'posisi'         => $posisi,
                'total_antrian'  => $totalAntrian,
                'sudah_dilayani' => $sudahDilayani,
            ],
        ]);
    }
}