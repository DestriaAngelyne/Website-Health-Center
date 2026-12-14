<?php

namespace App\Http\Controllers\Api\Perawat;

use App\Http\Controllers\Controller;
use App\Models\Antrian;
use App\Models\SesiAntrian;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class AntrianController extends Controller
{
    /**
     * GET /api/admin/antrian/poli?sesi_id=
     * Tanpa sesi_id menampilkan semua antrean hari ini.
     */
    public function index(Request $request)
    {
        $request->validate(['sesi_id' => 'nullable|integer']);
        $today = Carbon::today()->format('Y-m-d');

        $sesiAktif = SesiAntrian::with(['poli', 'dokter'])
            ->withCount(['antrian as menunggu' => fn ($q) => $q->where('status', 'menunggu')])
            ->whereDate('tanggal', $today)
            ->whereIn('status', ['aktif', 'buka'])
            ->orderBy('poli_id')
            ->orderBy('jam_buka')
            ->get();

        // Sesi yang sudah ditutup atau bukan milik hari ini tidak ikut terpilih
        $sesi = $request->filled('sesi_id')
            ? $sesiAktif->firstWhere('id', (int) $request->sesi_id)
            : null;

        $antrian = Antrian::with(['pasien', 'poli', 'dokter'])
            ->whereDate('tanggal', $today)
            ->whereNotIn('status', ['batal'])
            ->when($sesi, fn ($q) => $q->where('sesi_antrian_id', $sesi->id))
            ->orderBy('nomor_antrian', 'asc')
            ->get()
            ->map(fn($a) => [
                'id'            => $a->id,
                'kode_antrian'  => $a->kode_antrian,
                'nomor_antrian' => $a->nomor_antrian,
                'nomor_display' => ($a->kode_antrian ?? 'A') . '-' . str_pad($a->nomor_antrian, 3, '0', STR_PAD_LEFT),
                'status'        => $a->status,
                'jenis_pasien'  => $a->jenis_pasien,
                'waktu_daftar'  => $a->waktu_daftar,
                'catatan'       => $a->catatan,
                'pasien'        => $a->pasien ? [
                    'id'    => $a->pasien->id,
                    'nama'  => $a->pasien->nama,
                    'no_rm' => $a->pasien->no_rm,
                ] : null,
                'poli'          => $a->poli?->nama ?? '-',
                'dokter'        => $a->dokter?->nama ?? '-',
            ]);

        return response()->json([
            'status' => 'success',
            'data'   => $antrian,
            'poli'   => $sesi?->poli?->nama ?? '-',
            'sesi'   => $sesi
                ? substr($sesi->jam_buka, 0, 5) . ' - ' . substr($sesi->jam_tutup, 0, 5)
                : ($sesiAktif->isEmpty() ? 'Tidak ada sesi aktif' : $sesiAktif->count() . ' sesi aktif'),
            'sesi_id'     => $sesi?->id,
            'daftar_sesi' => $sesiAktif->map(fn ($s) => [
                'id'        => $s->id,
                'poli'      => $s->poli?->nama ?? '-',
                'dokter'    => $s->dokter?->nama ?? '-',
                'jam_buka'  => substr($s->jam_buka, 0, 5),
                'jam_tutup' => substr($s->jam_tutup, 0, 5),
                'menunggu'  => (int) $s->menunggu,
            ])->values(),
        ]);
    }

    /**
     * GET /api/perawat/antrian/panggil/{id?}
     * Dipanggil oleh Vue dengan path /perawat/antrian/panggil/{id}
     */
    public function panggilDetail($id = null)
    {
        if ($id && $id !== '') {
            $antrian = Antrian::with(['pasien', 'poli', 'dokter', 'sesiAntrian'])->find($id);
        } else {
            $antrian = Antrian::with(['pasien', 'poli', 'dokter', 'sesiAntrian'])
                ->whereDate('tanggal', Carbon::today())
                ->where('status', 'menunggu')
                ->orderBy('nomor_antrian', 'asc')
                ->first();
        }

        if (!$antrian || !$antrian->pasien) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Tidak ada data antrian yang tersedia saat ini.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'id'            => $antrian->id,
                'kode_antrian'  => $antrian->kode_antrian,
                'nomor_antrian' => $antrian->nomor_antrian,
                'nomor_display' => ($antrian->kode_antrian ?? 'A') . '-' . str_pad($antrian->nomor_antrian, 3, '0', STR_PAD_LEFT),
                'status'        => $antrian->status,
                'jenis_pasien'  => $antrian->jenis_pasien,
                'catatan'       => $antrian->catatan,
                'poli'          => $antrian->poli?->nama ?? '-',
                'dokter'        => $antrian->dokter?->nama ?? '-',
                'jam_buka'      => $antrian->sesiAntrian ? substr($antrian->sesiAntrian->jam_buka, 0, 5) : '-',
                'jam_tutup'     => $antrian->sesiAntrian ? substr($antrian->sesiAntrian->jam_tutup, 0, 5) : '-',
                'pasien'        => [
                    'id'             => $antrian->pasien->id,
                    'nama'           => $antrian->pasien->nama,
                    'no_rm'          => $antrian->pasien->no_rm,
                    'nik'            => $antrian->pasien->nik,
                    'tanggal_lahir'  => $antrian->pasien->tanggal_lahir,
                    'jenis_kelamin'  => $antrian->pasien->jenis_kelamin,
                    'no_hp'          => $antrian->pasien->no_hp,
                    'alamat'         => $antrian->pasien->alamat,
                    'golongan_darah' => $antrian->pasien->golongan_darah,
                ],
            ],
        ]);
    }

    /**
     * PATCH /api/perawat/antrian/{id}/panggil
     */
    public function panggil($id)
    {
        $antrian = $this->pindahStatus(
            $id,
            ['menunggu', 'dilewati'],
            ['status' => 'dipanggil', 'waktu_dipanggil' => now()]
        );

        if (! $antrian) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya antrian menunggu atau dilewati yang bisa dipanggil.',
            ], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Pasien berhasil dipanggil.',
            'data'    => $antrian,
        ]);
    }

    /**
     * POST /api/perawat/antrian/mulai/{id}
     * Dipanggil Vue saat klik "Mulai Periksa"
     */
    public function mulai($id)
    {
        $antrian = $this->pindahStatus(
            $id,
            ['dipanggil'],
            ['status' => 'skrining', 'waktu_mulai_skrining' => now()]
        );

        if (! $antrian) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya antrian berstatus dipanggil yang bisa dimulai skriningnya.',
            ], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Pasien siap dilakukan skrining.',
            'data'    => $antrian,
        ]);
    }

    /**
     * PATCH /api/perawat/antrian/{id}/selesai
     */
    public function selesai($id)
    {
        $antrian = $this->pindahStatus(
            $id,
            ['skrining'],
            ['status' => 'siap_diperiksa', 'waktu_selesai_skrining' => now()]
        );

        if (! $antrian) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya antrian berstatus skrining yang bisa diselesaikan skriningnya.',
            ], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Skrining selesai, pasien diteruskan ke dokter.',
            'data'    => $antrian,
        ]);
    }

    /**
     * POST /api/admin/antrian/tutup-sesi
     * Menutup SATU sesi dokter hari ini. Hanya antrean berstatus menunggu di sesi itu yang dibatalkan.
     */
    public function tutupSesi(Request $request)
    {
        $data = $request->validate(['sesi_id' => 'required|integer'], [
            'sesi_id.required' => 'Pilih sesi dokter yang akan ditutup.',
        ]);

        return DB::transaction(function () use ($data) {
            $sesi = SesiAntrian::lockForUpdate()->find($data['sesi_id']);

            if (! $sesi) {
                return response()->json(['status' => 'error', 'message' => 'Sesi antrian tidak ditemukan.'], 404);
            }

            if (! Carbon::parse($sesi->tanggal)->isToday() || ! in_array($sesi->status, ['aktif', 'buka'], true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Sesi ini sudah ditutup atau bukan sesi hari ini.',
                ], 422);
            }

            $dibatalkan = Antrian::where('sesi_antrian_id', $sesi->id)
                ->where('status', 'menunggu')
                ->update([
                    'status'  => 'batal',
                    'catatan' => DB::raw("CONCAT(COALESCE(catatan, ''), IF(catatan IS NULL OR catatan = '', '', ' | '), 'Dibatalkan otomatis - sesi ditutup')"),
                ]);

            $sesi->update([
                'status'       => 'ditutup',
                'ditutup_oleh' => Auth::id(),
            ]);

            return response()->json([
                'status'     => 'success',
                'message'    => "Sesi berhasil ditutup. $dibatalkan antrian menunggu dibatalkan otomatis.",
                'dibatalkan' => $dibatalkan,
            ]);
        });
    }

    // PATCH /api/admin/antrian/{id}/lewati - pasien dipanggil tapi tidak hadir
    public function lewati($id)
    {
        $antrian = $this->pindahStatus($id, ['dipanggil'], ['status' => 'dilewati']);

        if (! $antrian) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Hanya antrian berstatus dipanggil yang bisa dilewati.',
            ], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Pasien dilewati.',
        ]);
    }

    /**
     * Ubah status hanya bila status saat ini termasuk $dari. Baris dikunci agar
     * dua permintaan bersamaan tidak saling menimpa. Mengembalikan null bila ditolak.
     */
    private function pindahStatus($id, array $dari, array $data): ?Antrian
    {
        return DB::transaction(function () use ($id, $dari, $data) {
            $antrian = Antrian::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! in_array($antrian->status, $dari, true)) {
                return null;
            }
            $antrian->update($data);

            return $antrian;
        });
    }
}