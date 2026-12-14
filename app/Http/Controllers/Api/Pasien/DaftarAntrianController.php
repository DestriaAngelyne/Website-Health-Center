<?php

namespace App\Http\Controllers\Api\Pasien;

use App\Http\Controllers\Controller;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\JadwalDokter;
use App\Models\Poli;
use App\Models\SesiAntrian;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DaftarAntrianController extends Controller
{
    // GET /api/pasien/pendaftaran/poli
    public function getPoli()
    {
        $poli = Poli::where('is_active', true)
            ->orderBy('nama')
            ->get()
            ->map(fn($p) => [
                'id'         => $p->id,
                'nama'       => $p->nama,
                'kode'       => $p->kode,
                'singkatan'  => $p->singkatan,
                'keterangan' => $p->keterangan ?? null,
            ]);

        return response()->json(['data' => $poli]);
    }

    // GET /api/pasien/pendaftaran/dokter/{poliId}
    public function getDokterByPoli($poliId)
    {
        $dokter = Dokter::where('poli_id', $poliId)
            ->where('is_active', true)
            ->get()
            ->map(fn($d) => [
                'id'        => $d->id,
                'nama'      => $d->nama,
                'spesialis' => $d->spesialis ?? null,
                'foto'      => $d->foto ?? null,
            ]);

        return response()->json(['data' => $dokter]);
    }

    // GET /api/pasien/pendaftaran/sesi?poli_id=&tanggal_mulai=&tanggal_selesai=
    public function getSesi(Request $request)
    {
        $request->validate([
            'poli_id'        => 'required|integer|exists:poli,id',
            'tanggal_mulai'  => 'required|date_format:Y-m-d|after_or_equal:today',
            'tanggal_selesai' => 'required|date_format:Y-m-d|after_or_equal:tanggal_mulai',
        ]);

        $mulai = Carbon::parse($request->tanggal_mulai)->startOfDay();
        $selesai = Carbon::parse($request->tanggal_selesai)->startOfDay();

        if ($mulai->diffInDays($selesai) > 30) {
            return response()->json([
                'message' => 'Rentang tanggal pencarian maksimal 31 hari.',
            ], 422);
        }

        $sesi = SesiAntrian::where('poli_id', $request->poli_id)
            ->whereDate('tanggal', '>=', $mulai->toDateString())
            ->whereDate('tanggal', '<=', $selesai->toDateString())
            ->whereDate('tanggal', '>=', today()->toDateString())
            ->whereIn('status', ['aktif', 'buka'])
            ->where('kuota', '>', 0)
            ->whereHas('poli', fn ($query) => $query->where('is_active', true))
            ->orderBy('tanggal')
            ->orderBy('jam_buka')
            ->orderBy('id')
            ->get();

        $data = $sesi->map(function ($s) {
            $penugasan = $this->jadwalTerpilih($s);
            if (!$penugasan) {
                return null;
            }

            $terpakai = array_sum($penugasan['terpakai']);
            $sisa = max(0, $s->kuota - $terpakai);
            $dokter = $penugasan['jadwal']->dokter;

            return [
                'id'          => $s->id,
                'tanggal'     => $s->tanggal->format('Y-m-d'),
                'tanggal_fmt' => $s->tanggal->locale('id')->isoFormat('dddd, D MMMM Y'),
                'hari'        => $s->tanggal->locale('id')->isoFormat('dddd'),
                'jam_buka'    => substr($s->jam_buka, 0, 5),
                'jam_tutup'   => substr($s->jam_tutup, 0, 5),
                'kuota'       => $s->kuota,
                'terpakai'    => $terpakai,
                'sisa'        => $sisa,
                'is_full'     => $sisa <= 0,
                'dokter'      => $dokter->nama,
                'spesialis'   => $dokter->spesialis,
            ];
        })->filter()->values();

        return response()->json(['data' => $data]);
    }

    // POST /api/pasien/pendaftaran/daftar
    public function daftar(Request $request)
    {
        $request->validate([
            'poli_id'  => 'required|integer|exists:poli,id',
            'sesi_id'  => 'required|integer|exists:sesi_antrian,id',
            'tanggal'  => 'required|date_format:Y-m-d|after_or_equal:today',
            'jaminan'  => 'required|string|in:BPJS,Umum',
            'keluhan'  => 'required|string|max:500',
        ], [
            'keluhan.required' => 'Keluhan wajib diisi.',
        ]);

        $user   = Auth::user();
        $pasien = $user->pasien;

        if (!$pasien) {
            return response()->json([
                'message' => 'Data pasien tidak ditemukan. Hubungi administrator.',
            ], 422);
        }

        return DB::transaction(function () use ($request, $pasien) {
            $sesi = SesiAntrian::with('poli')
                ->lockForUpdate()
                ->findOrFail($request->sesi_id);

            if ((int) $sesi->poli_id !== (int) $request->poli_id) {
                return response()->json(['message' => 'Sesi antrian tidak sesuai dengan poli yang dipilih.'], 422);
            }

            if ($sesi->tanggal->toDateString() !== $request->tanggal) {
                return response()->json(['message' => 'Sesi antrian tidak sesuai dengan tanggal yang dipilih.'], 422);
            }

            if (!$sesi->poli || !$sesi->poli->is_active) {
                return response()->json(['message' => 'Poli pada sesi ini sudah tidak aktif.'], 422);
            }

            if ($sesi->tanggal->toDateString() < today()->toDateString()) {
                return response()->json(['message' => 'Sesi antrian tersebut sudah lewat.'], 422);
            }

            if (!in_array($sesi->status, ['aktif', 'buka'])) {
                return response()->json([
                    'message' => 'Sesi antrian sudah ditutup.',
                ], 422);
            }

            $penugasan = $this->jadwalTerpilih($sesi);
            if (!$penugasan) {
                return response()->json([
                    'message' => 'Tidak ada dokter aktif dengan jadwal yang sesuai untuk sesi ini.',
                ], 422);
            }

            $dokter = $penugasan['jadwal']->dokter;

            $sudahDaftar = Antrian::where('pasien_id',       $pasien->id)
                ->where('sesi_antrian_id', $sesi->id)
                ->whereNotIn('status', ['batal'])
                ->exists();

            if ($sudahDaftar) {
                return response()->json([
                    'message' => 'Anda sudah terdaftar di sesi antrian ini.',
                ], 422);
            }

            $terpakai = $sesi->antrian()->whereNotIn('status', ['batal'])->count();
            if ($terpakai >= $sesi->kuota) {
                return response()->json([
                    'message' => 'Maaf, kuota antrian sudah penuh.',
                ], 422);
            }

            $nomorTerakhirTersimpan = (int) Antrian::where('sesi_antrian_id', $sesi->id)
                ->max('nomor_antrian');
            $nomorUrut = max((int) $sesi->nomor_terakhir, $nomorTerakhirTersimpan) + 1;
            $kodeAntrian = strtoupper($sesi->poli->singkatan ?? $sesi->poli->kode ?? 'A');

            $sesi->nomor_terakhir = $nomorUrut;
            $sesi->save();

            $antrian = Antrian::create([
                'sesi_antrian_id' => $sesi->id,
                'pasien_id'       => $pasien->id,
                'poli_id'         => $sesi->poli_id,
                'dokter_id'       => $dokter->id,
                'kode_antrian'    => $kodeAntrian,
                'nomor_antrian'   => $nomorUrut,
                'tanggal'         => $sesi->tanggal,
                'jenis_kunjungan' => 'baru',
                'jenis_pasien'    => $request->jaminan ? strtolower($request->jaminan) : ($pasien->jenis_pasien ?? 'umum'),
                'status'          => 'menunggu',
                'waktu_daftar'    => now(),
                'catatan'         => $request->keluhan,
            ]);

            return response()->json([
                'message' => 'Pendaftaran antrian berhasil!',
                'antrian' => [
                    'id'            => $antrian->id,
                    'kode_antrian'  => $kodeAntrian,
                    'nomor_antrian' => $nomorUrut,
                    'nomor_display' => $kodeAntrian . '-' . str_pad($nomorUrut, 3, '0', STR_PAD_LEFT),
                    'status'        => $antrian->status,
                    'poli'          => $sesi->poli->nama,
                    'dokter'        => $dokter->nama,
                    'tanggal'       => $sesi->tanggal->format('Y-m-d'),
                    'tanggal_fmt'   => $sesi->tanggal->locale('id')->isoFormat('dddd, D MMMM Y'),
                    'jam_buka'      => substr($sesi->jam_buka, 0, 5),
                    'jam_tutup'     => substr($sesi->jam_tutup, 0, 5),
                    'pasien'        => $pasien->nama,
                    'no_rm'         => $pasien->no_rm ?? null,
                ],
            ], 201);
        });
    }

    /**
     * Pilih dokter aktif dengan jadwal yang tepat untuk sesi operasional ini.
     * Beban dibagi menurut rasio antrean/kuota jadwal; seri dipecahkan dengan ID dokter.
     */
    private function jadwalTerpilih(SesiAntrian $sesi): ?array
    {
        if (!$sesi->poli?->is_active || !$sesi->jam_buka || !$sesi->jam_tutup) {
            return null;
        }

        $hari = strtolower(Carbon::parse($sesi->tanggal)->locale('id')->isoFormat('dddd'));
        $jadwal = JadwalDokter::where('poli_id', $sesi->poli_id)
            ->where('hari', $hari)
            ->where('jam_mulai', substr((string) $sesi->jam_buka, 0, 8))
            ->where('jam_selesai', substr((string) $sesi->jam_tutup, 0, 8))
            ->where('kuota', '>', 0)
            ->where('is_active', true)
            ->whereHas('dokter', fn ($query) => $query
                ->where('poli_id', $sesi->poli_id)
                ->where('is_active', true))
            ->with('dokter')
            ->orderBy('dokter_id')
            ->get();

        if ($jadwal->isEmpty()) {
            return null;
        }

        $terpakai = Antrian::where('sesi_antrian_id', $sesi->id)
            ->whereNotIn('status', ['batal'])
            ->selectRaw('dokter_id, COUNT(*) as jumlah')
            ->groupBy('dokter_id')
            ->pluck('jumlah', 'dokter_id')
            ->all();

        $jadwalTerpilih = $jadwal->sort(function ($a, $b) use ($terpakai) {
            $jumlahA = (int) ($terpakai[$a->dokter_id] ?? 0);
            $jumlahB = (int) ($terpakai[$b->dokter_id] ?? 0);
            $rasio = ($jumlahA * (int) $b->kuota) <=> ($jumlahB * (int) $a->kuota);

            return $rasio ?: ($a->dokter_id <=> $b->dokter_id);
        })->first();

        return ['jadwal' => $jadwalTerpilih, 'terpakai' => $terpakai];
    }

    // GET /api/pasien/pendaftaran/cek-antrian-aktif
    public function cekAntrianAktif()
    {
        $pasien  = Auth::user()->pasien;
        $antrian = Antrian::where('pasien_id', $pasien?->id)
            ->whereDate('tanggal', today())
            ->whereNotIn('status', ['batal', 'selesai'])
            ->with(['poli', 'dokter', 'sesiAntrian'])
            ->first();

        return response()->json([
            'has_antrian' => !is_null($antrian),
            'data'        => $antrian,
            'antrian'     => $antrian ? [
                'id'            => $antrian->id,
                'nomor_display' => $antrian->kode_antrian . '-' . str_pad($antrian->nomor_antrian, 3, '0', STR_PAD_LEFT),
                'poli'          => $antrian->poli->nama,
                'dokter'        => $antrian->dokter->nama,
                'status'        => $antrian->status,
                'jam_buka'      => $antrian->sesiAntrian?->jam_buka,
            ] : null,
        ]);
    }

    // PATCH /api/pasien/pendaftaran/{antrianId}/batalkan
    public function batalkan($antrianId)
    {
        $pasien  = Auth::user()->pasien;
        $antrian = Antrian::where('id',        $antrianId)
            ->where('pasien_id', $pasien?->id)
            ->firstOrFail();

        if ($antrian->status !== 'menunggu') {
            return response()->json([
                'message' => 'Antrian tidak dapat dibatalkan karena sudah diproses.',
            ], 422);
        }

        $antrian->update(['status' => 'batal']);

        return response()->json(['message' => 'Antrian berhasil dibatalkan.']);
    }
}
