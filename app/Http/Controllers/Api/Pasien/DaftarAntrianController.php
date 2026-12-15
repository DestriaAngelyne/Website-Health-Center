<?php

namespace App\Http\Controllers\Api\Pasien;

use App\Http\Controllers\Controller;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Services\SesiSlotService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DaftarAntrianController extends Controller
{
    public function __construct(private readonly SesiSlotService $slots)
    {
    }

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
            ->whereIn('status', SesiSlotService::STATUS_TERBUKA)
            ->where('kuota', '>', 0)
            ->whereHas('poli', fn ($query) => $query->where('is_active', true))
            ->orderBy('tanggal')
            ->orderBy('jam_buka')
            ->orderBy('id')
            ->get();

        // Sesi hanya layak dipakai bila dokter dan jadwalnya masih aktif.
        $sesi = $this->slots->layakPendaftaran($sesi);

        $terpakai = $this->slots->terpakai($sesi);

        // Satu slot = poli + tanggal + jam buka + jam tutup. Beberapa sesi dokter pada
        // slot yang sama digabung menjadi satu pilihan dengan sisa kuota gabungan.
        $data = $sesi->groupBy(fn (SesiAntrian $s) => $this->slotKey($s))
            ->map(function (Collection $group) use ($terpakai) {
                $awal = $group->first();

                $kuotaSlot    = 0;
                $terpakaiSlot = 0;
                $sisaSlot     = 0;

                foreach ($group as $sesi) {
                    $terpakaiSesi = (int) ($terpakai[$sesi->id] ?? 0);
                    $kuotaSlot    += (int) $sesi->kuota;
                    $terpakaiSlot += $terpakaiSesi;
                    $sisaSlot     += max(0, (int) $sesi->kuota - $terpakaiSesi);
                }

                return [
                    'slot_key'      => $this->slotKey($awal),
                    'poli_id'       => $awal->poli_id,
                    'tanggal'       => $awal->tanggal->toDateString(),
                    'tanggal_fmt'   => $awal->tanggal->locale('id')->isoFormat('dddd, D MMMM Y'),
                    'hari'          => $awal->tanggal->locale('id')->isoFormat('dddd'),
                    'jam_buka'      => SesiSlotService::waktu($awal->jam_buka),
                    'jam_tutup'     => SesiSlotService::waktu($awal->jam_tutup),
                    'kuota'         => $kuotaSlot,
                    'terpakai'      => $terpakaiSlot,
                    'sisa'          => $sisaSlot,
                    'is_full'       => $sisaSlot <= 0,
                    'jumlah_dokter' => $group->count(),
                ];
            })
            ->values();

        return response()->json(['data' => $data]);
    }

    private function slotKey(SesiAntrian $sesi): string
    {
        return $sesi->poli_id . '|'
            . $sesi->tanggal->toDateString() . '|'
            . SesiSlotService::waktu($sesi->jam_buka) . '|'
            . SesiSlotService::waktu($sesi->jam_tutup);
    }

    /**
     * Pesan yang jelas saat tidak ada satu pun sesi yang bisa dipakai pada slot ini.
     */
    private function pesanKandidatKosong(Collection $sesiSlot): string
    {
        if ($sesiSlot->isEmpty()) {
            return 'Sesi antrian untuk jam ini belum dibuka.';
        }

        $adaYangTerbuka = $sesiSlot->contains(
            fn (SesiAntrian $sesi) => in_array($sesi->status, SesiSlotService::STATUS_TERBUKA, true)
        );

        if (!$adaYangTerbuka) {
            return 'Sesi antrian untuk jam ini sudah ditutup.';
        }

        return 'Tidak ada dokter aktif dengan jadwal yang sesuai untuk jam ini.';
    }

    // POST /api/pasien/pendaftaran/daftar
    public function daftar(Request $request)
    {
        $request->validate([
            'poli_id'   => 'required|integer|exists:poli,id',
            'tanggal'   => 'required|date_format:Y-m-d|after_or_equal:today',
            'jam_buka'  => 'required|date_format:H:i',
            'jam_tutup' => 'required|date_format:H:i',
            'jaminan'   => 'required|string|in:BPJS,Umum',
            'keluhan'   => 'required|string|max:500',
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
            // Kunci poli lebih dulu: semua pen-jaulan pada poli yang sama memakai urutan
            // penguncian yang sama (poli → sesi), sehingga tidak ada deadlock dan satu
            // pasien tidak bisa terdaftar dua kali pada slot yang sama.
            $poli = Poli::whereKey($request->poli_id)->lockForUpdate()->first();

            if (!$poli || !$poli->is_active) {
                return response()->json(['message' => 'Poli pada sesi ini sudah tidak aktif.'], 422);
            }

            $jamBuka  = SesiSlotService::waktu($request->jam_buka);
            $jamTutup = SesiSlotService::waktu($request->jam_tutup);

            if ($jamBuka >= $jamTutup) {
                return response()->json([
                    'message' => 'Jam tutup sesi harus lebih besar dari jam buka.',
                ], 422);
            }

            // Semua sesi pada slot ini, termasuk sesi yang sudah ditutup, dipakai untuk
            // mendeteksi pendaftaran ganda pasien pada slot yang sama.
            $sesiSlot = $this->slots->sesiSlot($poli->id, $request->tanggal, $jamBuka, $jamTutup);

            if ($this->slots->sudahTerdaftar($pasien->id, $sesiSlot)) {
                return response()->json([
                    'message' => 'Anda sudah terdaftar pada sesi jam ini. Pilih jam lain.',
                ], 422);
            }

            // Aturan pendaftaran ganda lain yang sudah ada: satu antrean per poli per tanggal.
            if ($this->slots->sudahTerdaftarDiPoliTanggal($pasien->id, $poli->id, $request->tanggal)) {
                return response()->json([
                    'message' => 'Anda sudah terdaftar di poli ini pada tanggal tersebut.',
                ], 422);
            }

            // Kandidat dihitung ulang di server: sesi yang masih aktif, dokter dan
            // jadwalnya masih sesuai, serta kuotanya belum terpakai.
            $kandidat = $this->slots->layakPendaftaran(
                $this->slots->kandidatTerkunci($poli->id, $request->tanggal, $jamBuka, $jamTutup)
            );

            if ($kandidat->isEmpty()) {
                return response()->json(['message' => $this->pesanKandidatKosong($sesiSlot)], 422);
            }

            $terpakai = $this->slots->terpakai($kandidat);
            $sesi     = $this->slots->pilihBebanTerendah($kandidat, $terpakai);

            if (!$sesi) {
                return response()->json([
                    'message' => 'Maaf, kuota antrian pada jam ini sudah penuh. Silakan pilih jam lain.',
                ], 422);
            }

            $dokter = $sesi->dokter;

            $nomorUrut   = $this->slots->nomorBerikut($sesi);
            $kodeAntrian = strtoupper($poli->singkatan ?? $poli->kode ?? 'A');

            $sesi->nomor_terakhir = $nomorUrut;
            $sesi->save();

            $antrian = Antrian::create([
                'sesi_antrian_id' => $sesi->id,
                'pasien_id'       => $pasien->id,
                'poli_id'         => $sesi->poli_id,
                'dokter_id'       => $sesi->dokter_id,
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
                    'poli'          => $poli->nama,
                    'dokter'        => $dokter?->nama ?? '-',
                    'spesialis'     => $dokter?->spesialis ?? null,
                    'tanggal'       => $sesi->tanggal->format('Y-m-d'),
                    'tanggal_fmt'   => $sesi->tanggal->locale('id')->isoFormat('dddd, D MMMM Y'),
                    'jam_buka'      => SesiSlotService::waktu($sesi->jam_buka),
                    'jam_tutup'     => SesiSlotService::waktu($sesi->jam_tutup),
                    'pasien'        => $pasien->nama,
                    'no_rm'         => $pasien->no_rm ?? null,
                ],
            ], 201);
        });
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
