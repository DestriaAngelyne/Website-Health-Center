<?php

namespace App\Http\Controllers\Api\Loket;

use App\Http\Controllers\Controller;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\JadwalDokter;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Services\SesiSlotService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AntrianController extends Controller
{
    public function __construct(private readonly SesiSlotService $slots)
    {
    }

    // GET /api/loket/dashboard
    public function dashboard()
    {
        $today = Carbon::today();
        $hariIni = $today->locale('id')->isoFormat('dddd');

        $totalAntrian = Antrian::whereDate('tanggal', $today)->count();
        $menunggu     = Antrian::whereDate('tanggal', $today)->where('status', 'menunggu')->count();
        $dilayani     = Antrian::whereDate('tanggal', $today)->where('status', 'selesai')->count();
        $sesiAktif    = SesiAntrian::whereDate('tanggal', $today)->whereIn('status', ['aktif', 'buka'])->count();

        $antrianPerPoli = Antrian::whereDate('tanggal', $today)
            ->join('poli', 'antrian.poli_id', '=', 'poli.id')
            ->select('poli.nama as poli', DB::raw('count(*) as total'))
            ->groupBy('poli.nama')
            ->get();

        return response()->json([
            'statistik' => [
                'total_antrian' => $totalAntrian,
                'menunggu'      => $menunggu,
                'dilayani'      => $dilayani,
                'sesi_aktif'    => $sesiAktif,
            ],
            'antrian_per_poli' => $antrianPerPoli,
            'hari_ini'         => $hariIni,
        ]);
    }

    // GET /api/loket/sesi - semua sesi hari ini
    public function getSesi()
    {
        $sesi = SesiAntrian::whereDate('tanggal', today())
            ->with(['poli', 'dokter', 'dibukaOleh', 'ditutupOleh'])
            ->orderBy('jam_buka')
            ->get()
            ->map(function ($s) {
                $terpakai = $s->antrian()->whereNotIn('status', ['batal'])->count();
                return [
                    'id'          => $s->id,
                    'poli_id'     => $s->poli_id,
                    'dokter_id'   => $s->dokter_id,
                    'poli'        => $s->poli?->nama,
                    'dokter'      => $s->dokter?->nama,
                    'jam_buka'    => substr($s->jam_buka,  0, 5),
                    'jam_tutup'   => substr($s->jam_tutup, 0, 5),
                    'kuota'       => $s->kuota,
                    'terpakai'    => $terpakai,
                    'sisa'        => max(0, $s->kuota - $terpakai),
                    'status'      => $s->status,
                    'dibuka_oleh' => $s->dibukaOleh?->name,
                    'ditutup_oleh'=> $s->ditutupOleh?->name,
                ];
            });

        return response()->json(['data' => $sesi]);
    }

    // POST /api/loket/sesi/buka - buka sesi dari jadwal
    public function bukaSesi(Request $request)
    {
        $request->validate([
            'dokter_id' => 'required|exists:dokter,id',
            'poli_id'   => 'required|exists:poli,id',
            'jam_buka'  => 'required|date_format:H:i',
            'jam_tutup' => 'required|date_format:H:i',
            'kuota'     => 'required|integer|min:1',
        ]);

        return DB::transaction(function () use ($request) {
            $poli = Poli::whereKey($request->poli_id)->lockForUpdate()->first();
            if (!$poli || !$poli->is_active) {
                return response()->json(['message' => 'Poli tidak ditemukan atau sudah nonaktif.'], 422);
            }

            $dokter = Dokter::whereKey($request->dokter_id)
                ->where('poli_id', $poli->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();
            if (!$dokter) {
                return response()->json(['message' => 'Dokter aktif tidak sesuai dengan poli yang dipilih.'], 422);
            }

            $sesiSlot = $this->cariSesiSlot($poli->id, $dokter->id, today()->toDateString(), $request->jam_buka, $request->jam_tutup);

            if ($sesiSlot) {
                $pesan = $sesiSlot->status === 'ditutup'
                    ? "Sesi {$request->jam_buka}–{$request->jam_tutup} untuk dokter ini sudah ditutup dan tidak dapat dibuka kembali."
                    : "Sesi {$request->jam_buka}–{$request->jam_tutup} untuk dokter ini sudah pernah dibuka.";

                return response()->json(['message' => $pesan], 422);
            }

            // Sesi harus mengikuti jadwal dokter yang aktif, sama seperti sesi yang
            // dibuka otomatis. Tanpa ini sesi tidak akan bisa dipakai pasien.
            $jadwal = JadwalDokter::where('dokter_id', $dokter->id)
                ->where('poli_id', $poli->id)
                ->where('hari', $this->hariIni())
                ->where('is_active', true)
                ->where('kuota', '>', 0)
                ->get()
                ->first(fn (JadwalDokter $j) => SesiSlotService::waktu($j->jam_mulai) === SesiSlotService::waktu($request->jam_buka)
                    && SesiSlotService::waktu($j->jam_selesai) === SesiSlotService::waktu($request->jam_tutup));

            if (!$jadwal) {
                return response()->json([
                    'message' => 'Dokter ini tidak memiliki jadwal aktif pada jam tersebut.',
                ], 422);
            }

            $sesi = SesiAntrian::create([
                'poli_id'        => $poli->id,
                'dokter_id'      => $dokter->id,
                'tanggal'        => today(),
                'jam_buka'       => $request->jam_buka . ':00',
                'jam_tutup'      => $request->jam_tutup . ':00',
                'kuota'          => $request->kuota,
                'nomor_terakhir' => 0,
                'status'         => 'aktif',
                'dibuka_oleh'    => Auth::id(),
            ]);

            return response()->json(['message' => 'Sesi antrian berhasil dibuka.', 'data' => $sesi], 201);
        });
    }

    // POST /api/loket/sesi/buka-semua - buka semua sesi dari jadwal hari ini
    public function bukaSesiOtomatis()
    {
        $tanggal = Carbon::today();
        $hariIni = strtolower($tanggal->copy()->locale('id')->isoFormat('dddd'));
        $jadwals = JadwalDokter::where('hari', $hariIni)
            ->where('is_active', true)
            ->where('kuota', '>', 0)
            ->whereHas('poli', fn ($query) => $query->where('is_active', true))
            ->whereHas('dokter', fn ($query) => $query
                ->where('is_active', true)
                ->whereColumn('dokter.poli_id', 'jadwal_dokter.poli_id'))
            ->with(['dokter', 'poli'])
            ->orderBy('poli_id')
            ->orderBy('jam_mulai')
            ->orderBy('dokter_id')
            ->orderBy('id')
            ->get();

        $dibuka = 0;
        foreach ($jadwals as $jadwal) {
            $dibuka += DB::transaction(function () use ($jadwal, $tanggal, $hariIni) {
                $poli = Poli::whereKey($jadwal->poli_id)->lockForUpdate()->first();
                if (!$poli || !$poli->is_active) {
                    return 0;
                }

                $jadwalAktif = JadwalDokter::whereKey($jadwal->id)
                    ->where('poli_id', $poli->id)
                    ->where('hari', $hariIni)
                    ->where('is_active', true)
                    ->where('kuota', '>', 0)
                    ->lockForUpdate()
                    ->first();
                $dokter = Dokter::whereKey($jadwal->dokter_id)
                    ->where('poli_id', $poli->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();
                if (!$jadwalAktif || !$dokter) {
                    return 0;
                }

                // Satu sesi per dokter per slot jam. Dokter lain pada poli dan slot yang
                // sama tetap mendapat sesinya sendiri, begitu pula sesi yang sudah
                // ditutup tidak dibuka kembali.
                $ada = $this->cariSesiSlot(
                    $poli->id,
                    $dokter->id,
                    $tanggal->toDateString(),
                    SesiSlotService::waktu($jadwalAktif->jam_mulai),
                    SesiSlotService::waktu($jadwalAktif->jam_selesai),
                );
                if ($ada) {
                    return 0;
                }

                SesiAntrian::create([
                    'poli_id'        => $poli->id,
                    'dokter_id'      => $dokter->id,
                    'tanggal'        => $tanggal->toDateString(),
                    'jam_buka'       => $jadwalAktif->jam_mulai,
                    'jam_tutup'      => $jadwalAktif->jam_selesai,
                    'kuota'          => $jadwalAktif->kuota,
                    'nomor_terakhir' => 0,
                    'status'         => 'aktif',
                    'dibuka_oleh'    => Auth::id(),
                ]);

                return 1;
            });
        }

        return response()->json(['message' => "$dibuka sesi berhasil dibuka otomatis."]);
    }

    /**
     * Cari sesi yang sudah ada untuk satu dokter pada poli, tanggal, dan slot jam tertentu.
     */
    private function cariSesiSlot(int $poliId, int $dokterId, string $tanggal, ?string $jamBuka, ?string $jamTutup): ?SesiAntrian
    {
        return SesiAntrian::where('poli_id', $poliId)
            ->where('dokter_id', $dokterId)
            ->whereDate('tanggal', $tanggal)
            ->orderBy('id')
            ->get()
            ->first(function (SesiAntrian $sesi) use ($jamBuka, $jamTutup) {
                return SesiSlotService::waktu($sesi->jam_buka) === $jamBuka
                    && SesiSlotService::waktu($sesi->jam_tutup) === $jamTutup;
            });
    }

    /** Nama hari bahasa Indonesia (senin..minggu) untuk hari ini. */
    private function hariIni(): string
    {
        return strtolower(Carbon::today()->locale('id')->isoFormat('dddd'));
    }

    // PATCH /api/loket/sesi/{id}/tutup
    public function tutupSesi($id)
    {
        return DB::transaction(function () use ($id) {
            $sesi = SesiAntrian::findOrFail($id);

            $dibatalkan = Antrian::where('sesi_antrian_id', $sesi->id)
                ->where('status', 'menunggu')
                ->update([
                    'status'   => 'batal',
                    'catatan'  => DB::raw("CONCAT(COALESCE(catatan, ''), IF(catatan IS NULL OR catatan = '', '', ' | '), 'Dibatalkan otomatis - sesi ditutup')"),
                ]);

            $sesi->update([
                'status'       => 'ditutup',
                'ditutup_oleh' => Auth::id(),
            ]);

            return response()->json([
                'message'    => "Sesi antrian berhasil ditutup. $dibatalkan antrian menunggu dibatalkan otomatis.",
                'dibatalkan' => $dibatalkan,
            ]);
        });
    }

    // GET /api/loket/antrian - antrian hari ini
    public function getAntrian(Request $request)
    {
        $query = Antrian::whereDate('tanggal', today())
            ->with(['pasien', 'poli', 'dokter'])
            ->orderBy('nomor_antrian');

        if ($request->poli_id)  $query->where('poli_id',  $request->poli_id);
        if ($request->status)   $query->where('status',   $request->status);
        if ($request->search) {
            $query->whereHas('pasien', fn($q) =>
                $q->where('nama', 'like', '%' . $request->search . '%')
                  ->orWhere('no_rm', 'like', '%' . $request->search . '%')
            );
        }

        $antrian = $query->get()->map(fn($a) => [
            'id'            => $a->id,
            'nomor_display' => $a->kode_antrian . '-' . str_pad($a->nomor_antrian, 3, '0', STR_PAD_LEFT),
            'pasien'        => $a->pasien?->nama,
            'no_rm'         => $a->pasien?->no_rm,
            'poli'          => $a->poli?->nama,
            'dokter'        => $a->dokter?->nama,
            'status'        => $a->status,
            'jenis_pasien'  => $a->jenis_pasien,
            'waktu_daftar'  => $a->waktu_daftar?->format('H:i'),
        ]);

        return response()->json(['data' => $antrian]);
    }

    // GET /api/admin/antrian/{id} - detail satu antrian (untuk cetak tiket)
    public function show($id)
    {
        $a = Antrian::with(['pasien', 'poli', 'dokter', 'sesiAntrian'])->findOrFail($id);

        return response()->json(['data' => [
            'id'            => $a->id,
            'nomor_display' => $a->kode_antrian . '-' . str_pad($a->nomor_antrian, 3, '0', STR_PAD_LEFT),
            'pasien'        => $a->pasien?->nama,
            'no_rm'         => $a->pasien?->no_rm,
            'poli'          => $a->poli?->nama,
            'dokter'        => $a->dokter?->nama,
            'status'        => $a->status,
            'jenis_pasien'  => $a->jenis_pasien,
            'jam_buka'      => $a->sesiAntrian?->jam_buka  ? substr($a->sesiAntrian->jam_buka, 0, 5)  : null,
            'jam_tutup'     => $a->sesiAntrian?->jam_tutup ? substr($a->sesiAntrian->jam_tutup, 0, 5) : null,
            'tanggal_fmt'   => $a->tanggal ? \Carbon\Carbon::parse($a->tanggal)->format('d/m/Y') : null,
            'waktu_daftar'  => $a->waktu_daftar?->format('H:i'),
        ]]);
    }
    // POST /api/loket/antrian/daftar - daftarkan pasien manual
    public function daftarManual(Request $request)
    {
        $request->validate([
            'pasien_id'  => 'required|exists:pasien,id',
            'sesi_id'    => 'required|exists:sesi_antrian,id',
            'poli_id'    => 'required|exists:poli,id',
            'dokter_id'  => 'required|exists:dokter,id',
            'jenis_pasien'=> 'nullable|in:bpjs,umum',
            'catatan'    => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($request) {
            $sesi   = SesiAntrian::with(['poli', 'dokter'])->findOrFail($request->sesi_id);
            $pasien = Pasien::findOrFail($request->pasien_id);

            // Urutan penguncian: poli → sesi, sama dengan jalur pendaftaran pasien,
            // sehingga tidak ada deadlock antara kedua jalur.
            Poli::whereKey($sesi->poli_id)->lockForUpdate()->first();

            $sesi = SesiAntrian::with(['poli', 'dokter'])->lockForUpdate()->findOrFail($request->sesi_id);

            if (!in_array($sesi->status, ['aktif', 'buka'])) {
                return response()->json(['message' => 'Sesi antrian sudah ditutup.'], 422);
            }

            // Sesi lain pada slot yang sama ikut diperiksa agar pasien tidak punya
            // dua antrean pada jam yang sama di poli yang sama.
            $sesiSlot = $this->slots->sesiSlot(
                $sesi->poli_id,
                $sesi->tanggal->toDateString(),
                SesiSlotService::waktu($sesi->jam_buka),
                SesiSlotService::waktu($sesi->jam_tutup),
            );

            if ($this->slots->sudahTerdaftar($pasien->id, $sesiSlot)) {
                return response()->json(['message' => 'Pasien sudah terdaftar pada sesi jam ini.'], 422);
            }

            $terpakai = $sesi->antrian()->whereNotIn('status', ['batal'])->count();
            if ($terpakai >= $sesi->kuota) {
                return response()->json(['message' => 'Kuota antrian sudah penuh.'], 422);
            }

            $nomorUrut   = $this->slots->nomorBerikut($sesi);
            $kodeAntrian = strtoupper($sesi->poli->singkatan ?? $sesi->poli->kode ?? 'A');
            $sesi->nomor_terakhir = $nomorUrut;
            $sesi->save();

            $antrian = Antrian::create([
                'sesi_antrian_id' => $sesi->id,
                'pasien_id'       => $pasien->id,
                'poli_id'         => $sesi->poli_id,
                'dokter_id'       => $sesi->dokter_id,
                'loket_user_id'   => Auth::id(),
                'kode_antrian'    => $kodeAntrian,
                'nomor_antrian'   => $nomorUrut,
                'tanggal'         => $sesi->tanggal,
                'jenis_kunjungan' => 'baru',
                'jenis_pasien'    => $request->jenis_pasien ?? 'umum',
                'status'          => 'menunggu',
                'waktu_daftar'    => now(),
                'catatan'         => $request->catatan,
            ]);

            return response()->json([
                'message' => 'Pasien berhasil didaftarkan.',
                'antrian' => [
                    'id'            => $antrian->id,
                    'nomor_display' => $kodeAntrian . '-' . str_pad($nomorUrut, 3, '0', STR_PAD_LEFT),
                    'pasien'        => $pasien->nama,
                    'poli'          => $sesi->poli->nama,
                    'dokter'        => $sesi->dokter->nama,
                    'status'        => 'menunggu',
                ],
            ], 201);
        });
    }

    // PATCH /api/loket/antrian/{id}/batalkan
    public function batalkan($id)
    {
        $antrian = Antrian::findOrFail($id);
        if (!in_array($antrian->status, ['menunggu'])) {
            return response()->json(['message' => 'Antrian tidak dapat dibatalkan.'], 422);
        }
        $antrian->update(['status' => 'batal']);
        // nomor_terakhir tidak dikurangi: nomor yang dibatalkan tidak dipakai ulang.
        return response()->json(['message' => 'Antrian berhasil dibatalkan.']);
    }

    // GET /api/loket/pasien - cari pasien
    public function cariPasien(Request $request)
    {
        $request->validate(['q' => 'required|string|min:2']);

        $pasien = Pasien::where('nama',  'like', '%' . $request->q . '%')
            ->orWhere('no_rm',   'like', '%' . $request->q . '%')
            ->orWhere('nik',     'like', '%' . $request->q . '%')
            ->orWhere('no_hp',   'like', '%' . $request->q . '%')
            ->take(10)
            ->get()
            ->map(fn($p) => [
                'id'    => $p->id,
                'no_rm' => $p->no_rm,
                'nama'  => $p->nama,
                'nik'   => $p->nik,
                'no_hp' => $p->no_hp,
                'jenis_pasien' => $p->jenis_pasien,
                'punya_akun'   => $p->user_id !== null,
            ]);

        return response()->json(['data' => $pasien]);
    }

    // POST /api/admin/pendaftaran/pasien-baru
    // Daftar pasien baru (data belum ada) + langsung daftarkan ke antrian
    public function pasienBaru(Request $request)
    {
        $request->validate([
            'nama'            => 'required|string|max:255',
            'nik'            => 'nullable|string|max:16',
            'tanggal_lahir'  => 'nullable|date',
            'jenis_kelamin'  => 'nullable|in:L,P',
            'no_hp'          => 'nullable|string|max:20',
            'no_bpjs'        => 'nullable|string|max:20',
            'alamat'         => 'nullable|string',
            'sesi_id'        => 'required|exists:sesi_antrian,id',
            'poli_id'        => 'nullable|exists:poli,id',
            'dokter_id'      => 'nullable|exists:dokter,id',
            'jenis_pasien'   => 'nullable|in:bpjs,umum',
        ]);

        return DB::transaction(function () use ($request) {
            $sesi = SesiAntrian::with(['poli', 'dokter'])->findOrFail($request->sesi_id);

            // Urutan penguncian: poli → sesi, sama dengan jalur pendaftaran pasien.
            Poli::whereKey($sesi->poli_id)->lockForUpdate()->first();

            $sesi = SesiAntrian::with(['poli', 'dokter'])->lockForUpdate()->findOrFail($request->sesi_id);

            if (!in_array($sesi->status, ['aktif', 'buka'])) {
                return response()->json(['message' => 'Sesi antrian sudah ditutup.'], 422);
            }

            // Cek kuota
            $terpakai = $sesi->antrian()->whereNotIn('status', ['batal'])->count();
            if ($terpakai >= $sesi->kuota) {
                return response()->json(['message' => 'Kuota antrian sudah penuh.'], 422);
            }

            // Cek NIK dobel
            if ($request->filled('nik')) {
                $existing = Pasien::where('nik', $request->nik)->first();
                if ($existing) {
                    return response()->json([
                        'message' => "Pasien dengan NIK {$request->nik} sudah terdaftar (No. RM: {$existing->no_rm}).",
                    ], 422);
                }
            }

            // Generate no_rm: Ymd + 4 digit random
            $noRm = date('Ymd') . '-' . str_pad(random_int(1, 9999), 4, '0', STR_PAD_LEFT);

            // Buat data pasien
            $pasien = Pasien::create([
                'no_rm'          => $noRm,
                'nik'            => $request->nik,
                'nama'           => $request->nama,
                'tanggal_lahir'  => $request->tanggal_lahir,
                'jenis_kelamin'  => $request->jenis_kelamin,
                'alamat'         => $request->alamat,
                'no_hp'          => $request->no_hp,
                'no_bpjs'        => $request->no_bpjs,
                'jenis_pasien'   => $request->jenis_pasien ?? 'umum',
            ]);

            // Daftarkan ke antrian
            $nomorUrut   = $this->slots->nomorBerikut($sesi);
            $kodeAntrian = strtoupper($sesi->poli->singkatan ?? $sesi->poli->kode ?? 'A');
            $sesi->nomor_terakhir = $nomorUrut;
            $sesi->save();

            $antrian = Antrian::create([
                'sesi_antrian_id' => $sesi->id,
                'pasien_id'       => $pasien->id,
                'poli_id'         => $sesi->poli_id,
                'dokter_id'       => $sesi->dokter_id,
                'loket_user_id'   => Auth::id(),
                'kode_antrian'    => $kodeAntrian,
                'nomor_antrian'   => $nomorUrut,
                'tanggal'         => $sesi->tanggal,
                'jenis_kunjungan' => 'baru',
                'jenis_pasien'    => $pasien->jenis_pasien,
                'status'          => 'menunggu',
                'waktu_daftar'    => now(),
            ]);

            return response()->json([
                'message' => 'Pasien berhasil didaftarkan.',
                'antrian' => [
                    'id'            => $antrian->id,
                    'no_rm'         => $pasien->no_rm,
                    'nomor_display' => $kodeAntrian . '-' . str_pad($nomorUrut, 3, '0', STR_PAD_LEFT),
                    'pasien'        => $pasien->nama,
                    'poli'          => $sesi->poli->nama,
                    'dokter'        => $sesi->dokter->nama,
                    'status'        => 'menunggu',
                ],
            ], 201);
        });
    }
}
