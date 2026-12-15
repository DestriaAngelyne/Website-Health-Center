<?php

namespace App\Services;

use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\JadwalDokter;
use App\Models\SesiAntrian;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Pencarian dan pemilihan sesi operasional untuk satu slot
 * (poli + tanggal + jam buka + jam tutup).
 *
 * Sesi bersifat per dokter: satu slot dapat dipegang beberapa dokter, masing-masing
 * dengan antrean dan kuotanya sendiri. Pasien memilih slot, server yang menetapkan
 * dokter, sehingga payload klien tidak pernah menentukan dokter.
 */
class SesiSlotService
{
    public const STATUS_TERBUKA = ['aktif', 'buka'];

    /**
     * Normalisasi jam menjadi HH:MM agar perbandingan tidak bergantung format penyimpanan.
     */
    public static function waktu(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 5);
    }

    /**
     * Semua sesi pada poli/tanggal dengan slot jam yang sama, apa pun statusnya.
     * Dipakai untuk mendeteksi sesi ganda dan pendaftaran ganda pasien.
     */
    public function sesiSlot(int $poliId, string $tanggal, string $jamBuka, string $jamTutup): Collection
    {
        return SesiAntrian::where('poli_id', $poliId)
            ->whereDate('tanggal', $tanggal)
            ->orderBy('id')
            ->get()
            ->filter(fn (SesiAntrian $sesi) => self::waktu($sesi->jam_buka) === $jamBuka
                && self::waktu($sesi->jam_tutup) === $jamTutup)
            ->values();
    }

    /**
     * Kandidat sesi yang masih menerima pendaftaran pada satu slot.
     *
     * Baris dikunci berdasarkan id secara menaik supaya semua pen-jaulan memakai
     * urutan penguncian yang sama (menghindari deadlock antar transaksi).
     */
    public function kandidatTerkunci(int $poliId, string $tanggal, string $jamBuka, string $jamTutup): Collection
    {
        $ids = $this->sesiSlot($poliId, $tanggal, $jamBuka, $jamTutup)
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return collect();
        }

        return SesiAntrian::whereIn('id', $ids)
            ->whereIn('status', self::STATUS_TERBUKA)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Jumlah antrian yang masih memakai kuota tiap sesi (antrian batal tidak dihitung).
     *
     * @return array<int, int>
     */
    public function terpakai(Collection $sesi): array
    {
        $ids = $sesi->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        return Antrian::whereIn('sesi_antrian_id', $ids)
            ->whereNotIn('status', ['batal'])
            ->selectRaw('sesi_antrian_id, COUNT(*) AS jumlah')
            ->groupBy('sesi_antrian_id')
            ->pluck('jumlah', 'sesi_antrian_id')
            ->map(fn ($jumlah) => (int) $jumlah)
            ->all();
    }

    /**
     * Pilih sesi dengan beban relatif terhadap kuota paling rendah.
     *
     * Beban = terpakai / kuota, dibandingkan dengan perkalian silang bilangan bulat
     * agar tidak terkena galat pembulatan floating point. Seriali diselesaikan dengan
     * jumlah terpakai, lalu id sesi terkecil, sehingga hasilnya deterministik dan tidak
     * bergantung urutan query.
     */
    public function pilihBebanTerendah(Collection $kandidat, array $terpakai): ?SesiAntrian
    {
        $terpilih       = null;
        $terpakaiDipilih = 0;
        $kuotaDipilih    = 0;

        foreach ($kandidat as $sesi) {
            $terpakaiSesi = (int) ($terpakai[$sesi->id] ?? 0);
            $kuotaSesi    = (int) $sesi->kuota;

            if ($kuotaSesi <= 0 || $terpakaiSesi >= $kuotaSesi) {
                continue;
            }

            if ($terpilih === null) {
                $terpilih        = $sesi;
                $terpakaiDipilih = $terpakaiSesi;
                $kuotaDipilih    = $kuotaSesi;

                continue;
            }

            if ($this->bebanLebihRendah($terpakaiSesi, $kuotaSesi, $terpakaiDipilih, $kuotaDipilih)) {
                $terpilih        = $sesi;
                $terpakaiDipilih = $terpakaiSesi;
                $kuotaDipilih    = $kuotaSesi;

                continue;
            }

            // Beban sama: pakai jumlah terpakai, lalu id sesi terkecil.
            if ($terpakaiSesi === $terpakaiDipilih && (int) $sesi->id < (int) $terpilih->id) {
                $terpilih = $sesi;
            }
        }

        return $terpilih;
    }

    /**
     * Apakah pasien sudah terdaftar pada slot yang sama (dengan sesi dokter mana pun).
     */
    public function sudahTerdaftar(int $pasienId, Collection $sesiSlot): bool
    {
        $ids = $sesiSlot->pluck('id')->all();

        if ($ids === []) {
            return false;
        }

        return Antrian::where('pasien_id', $pasienId)
            ->whereIn('sesi_antrian_id', $ids)
            ->whereNotIn('status', ['batal'])
            ->exists();
    }

    /**
     * Apakah pasien sudah punya antrean di poli dan tanggal yang sama, di slot mana pun.
     * Aturan ini berlaku juga untuk sesi dokter lain pada slot yang sama.
     */
    public function sudahTerdaftarDiPoliTanggal(int $pasienId, int $poliId, string $tanggal): bool
    {
        return Antrian::where('pasien_id', $pasienId)
            ->where('poli_id', $poliId)
            ->whereDate('tanggal', $tanggal)
            ->whereNotIn('status', ['batal'])
            ->exists();
    }

    /**
     * Nomor antrean berikutnya pada sesi, memakai counter sesi dan nomor tersimpan
     * (agar nomor tidak pernah dipakai ulang).
     */
    public function nomorBerikut(SesiAntrian $sesi): int
    {
        $terbesar = (int) Antrian::where('sesi_antrian_id', $sesi->id)
            ->max('nomor_antrian');

        return max((int) $sesi->nomor_terakhir, $terbesar) + 1;
    }

    /**
     * Sesi yang layak dipakai pasien: dokternya masih aktif dan punya jadwal aktif
     * yang cocok dengan poli, hari, serta slot jam sesi tersebut.
     */
    public function layakPendaftaran(Collection $sesi): Collection
    {
        if ($sesi->isEmpty()) {
            return collect();
        }

        $dokterAktif = Dokter::whereIn('id', $sesi->pluck('dokter_id')->unique())
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        return $sesi
            ->filter(fn (SesiAntrian $s) => in_array((int) $s->dokter_id, array_map('intval', $dokterAktif), true))
            ->filter(fn (SesiAntrian $s) => $this->punyaJadwalCocok($s))
            ->values();
    }

    private function punyaJadwalCocok(SesiAntrian $sesi): bool
    {
        $hari = strtolower(Carbon::parse($sesi->tanggal)->locale('id')->isoFormat('dddd'));

        return JadwalDokter::where('dokter_id', $sesi->dokter_id)
            ->where('poli_id', $sesi->poli_id)
            ->where('hari', $hari)
            ->where('is_active', true)
            ->where('kuota', '>', 0)
            ->get()
            ->contains(function (JadwalDokter $jadwal) use ($sesi) {
                return self::waktu($jadwal->jam_mulai) === self::waktu($sesi->jam_buka)
                    && self::waktu($jadwal->jam_selesai) === self::waktu($sesi->jam_tutup);
            });
    }

    /**
     * True bila beban sesi A lebih rendah daripada sesi B.
     *
     * Beban dibandingkan dengan perkalian silang (terpakai × kuota) agar bebas dari
     * galat pembulatan floating point.
     */
    private function bebanLebihRendah(int $terpakaiA, int $kuotaA, int $terpakaiB, int $kuotaB): bool
    {
        return $terpakaiA * $kuotaB < $terpakaiB * $kuotaA;
    }
}
