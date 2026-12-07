<?php

namespace App\Http\Controllers\Api\Dokter;

use App\Http\Controllers\Controller;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Obat;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PemeriksaanController extends Controller
{
    /** Antrean hanya boleh diakses oleh dokter pemiliknya. */
    private function antrianMilik(Request $request, int $id): Antrian
    {
        $dokter = Dokter::where('user_id', $request->user()->id)->first();
        abort_if(! $dokter, 404, 'Akun ini belum terhubung dengan data dokter.');

        return Antrian::with(['pasien', 'resepObat.obat'])
            ->where('id', $id)
            ->where('dokter_id', $dokter->id)
            ->firstOrFail();
    }

    /** Resep bersifat opsional: kunci "resep" boleh tidak dikirim atau berisi array kosong. */
    private function aturanResep(Antrian $antrian): array
    {
        // Obat nonaktif tetap sah jika sudah ada di resep antrean ini (bukan penambahan baru).
        $tercatat = $antrian->resepObat->pluck('obat_id')->filter()->values()->all();

        return [
            'resep'                => ['sometimes', 'array', 'max:20'],
            'resep.*.obat_id'      => ['required', 'integer', 'distinct', Rule::exists('obat', 'id')->where(fn ($q) => $q->where('aktif', true)->orWhereIn('id', $tercatat))],
            'resep.*.dosis'        => ['required', 'string', 'max:100'],
            'resep.*.jumlah'       => ['required', 'integer', 'min:1', 'max:999'],
            'resep.*.aturan_pakai' => ['required', 'string', 'max:255'],
            'resep.*.keterangan'   => ['nullable', 'string', 'max:500'],
        ];
    }

    private function pesanResep(): array
    {
        return [
            'resep.array'                   => 'Format resep tidak valid.',
            'resep.max'                     => 'Resep maksimal 20 obat.',
            'resep.*.obat_id.required'      => 'Pilih obat pada setiap baris resep.',
            'resep.*.obat_id.integer'       => 'Obat yang dipilih tidak valid.',
            'resep.*.obat_id.distinct'      => 'Obat yang sama tidak boleh dipilih dua kali.',
            'resep.*.obat_id.exists'        => 'Obat tidak ditemukan atau sudah dinonaktifkan.',
            'resep.*.dosis.required'        => 'Dosis wajib diisi pada setiap obat.',
            'resep.*.dosis.max'             => 'Dosis maksimal 100 karakter.',
            'resep.*.jumlah.required'       => 'Jumlah wajib diisi pada setiap obat.',
            'resep.*.jumlah.integer'        => 'Jumlah harus berupa angka bulat.',
            'resep.*.jumlah.min'            => 'Jumlah minimal 1.',
            'resep.*.jumlah.max'            => 'Jumlah maksimal 999.',
            'resep.*.aturan_pakai.required' => 'Aturan pakai wajib diisi pada setiap obat.',
            'resep.*.aturan_pakai.max'      => 'Aturan pakai maksimal 255 karakter.',
            'resep.*.keterangan.max'        => 'Keterangan maksimal 500 karakter.',
        ];
    }

    /** Ganti seluruh resep antrean ini (dipanggil di dalam transaksi). nama_obat lama dipertahankan; obat baru disalin dari master. */
    private function sinkronResep(Antrian $antrian, array $items): void
    {
        // Snapshot nama obat yang sudah tersimpan dipertahankan; hanya obat baru yang disalin dari master.
        $lama = $antrian->resepObat()->get()->keyBy('obat_id');
        $antrian->resepObat()->delete();
        if (! $items) {
            return;
        }

        $master = Obat::whereIn('id', collect($items)->pluck('obat_id')->all())->get()->keyBy('id');

        foreach ($items as $item) {
            $obat = $master[$item['obat_id']];
            $antrian->resepObat()->create([
                'obat_id'      => $obat->id,
                'nama_obat'    => $lama->get($obat->id)?->nama_obat ?? $obat->nama_obat,
                'dosis'        => $item['dosis'],
                'jumlah'       => $item['jumlah'],
                'aturan_pakai' => $item['aturan_pakai'],
                'keterangan'   => $item['keterangan'] ?? null,
            ]);
        }
    }

    private function format(Antrian $a): array
    {
        return [
            'id'                  => $a->id,
            'nomor'               => $a->kode_antrian . '-' . str_pad((string) $a->nomor_antrian, 3, '0', STR_PAD_LEFT),
            'status'              => $a->status,
            'jenis_kunjungan'     => $a->jenis_kunjungan,
            'jenis_pasien'        => $a->jenis_pasien,
            'keluhan'             => $a->catatan,
            'catatan_dokter'      => $a->catatan_dokter,
            'waktu_daftar'        => $a->waktu_daftar,
            'waktu_mulai_periksa' => $a->waktu_mulai_periksa,
            'waktu_selesai'       => $a->waktu_selesai,
            'pasien'              => [
                'nama'          => $a->pasien?->nama,
                'no_rm'         => $a->pasien?->no_rm,
                'no_bpjs'       => $a->pasien?->no_bpjs,
                'jenis_kelamin' => $a->pasien?->jenis_kelamin,
                'umur'          => $a->pasien?->tanggal_lahir ? Carbon::parse($a->pasien->tanggal_lahir)->age : null,
            ],
            'resep'               => $a->resepObat->sortBy('id')->map(fn ($r) => [
                'id'           => $r->id,
                'obat_id'      => $r->obat_id,
                'nama_obat'    => $r->nama_obat,
                'satuan'       => $r->obat?->satuan,
                'dosis'        => $r->dosis,
                'jumlah'       => $r->jumlah,
                'aturan_pakai' => $r->aturan_pakai,
                'keterangan'   => $r->keterangan,
            ])->values()->all(),
        ];
    }

    /** Daftar obat aktif dari master untuk pilihan resep. */
    public function obat(Request $request)
    {
        abort_if(
            ! Dokter::where('user_id', $request->user()->id)->exists(),
            404,
            'Akun ini belum terhubung dengan data dokter.'
        );

        $q = trim((string) $request->query('q', ''));

        $obat = Obat::where('aktif', true)
            ->when($q !== '', fn ($w) => $w->where('nama_obat', 'like', '%' . $q . '%'))
            ->orderBy('nama_obat')
            ->get(['id', 'kode_obat', 'nama_obat', 'satuan']);

        return response()->json(['data' => $obat]);
    }

    public function show(Request $request, int $id)
    {
        return response()->json(['data' => $this->format($this->antrianMilik($request, $id))]);
    }

    public function mulai(Request $request, int $id)
    {
        $antrian = $this->antrianMilik($request, $id);

        $hasil = DB::transaction(function () use ($antrian) {
            $a = Antrian::whereKey($antrian->id)->lockForUpdate()->first();
            if ($a->status !== 'siap_diperiksa') {
                return null;
            }
            $a->update(['status' => 'diperiksa', 'waktu_mulai_periksa' => now()]);
            return $a;
        });

        if (! $hasil) {
            return response()->json(['message' => 'Pasien belum siap diperiksa atau sudah ditangani.'], 422);
        }

        return response()->json([
            'message' => 'Pemeriksaan dimulai.',
            'data'    => $this->format($hasil->load(['pasien', 'resepObat.obat'])),
        ]);
    }

    public function catatan(Request $request, int $id)
    {
        $antrian = $this->antrianMilik($request, $id);

        $data = $request->validate(
            array_merge(['catatan_dokter' => 'nullable|string|max:2000'], $this->aturanResep($antrian)),
            $this->pesanResep()
        );

        $hasil = DB::transaction(function () use ($antrian, $data, $request) {
            $a = Antrian::whereKey($antrian->id)->lockForUpdate()->first();
            if ($a->status !== 'diperiksa') {
                return null;
            }
            if ($request->has('resep')) {
                $this->sinkronResep($a, $data['resep'] ?? []);
            }
            // Timpa catatan hanya bila field dikirim; null eksplisit berarti mengosongkan.
            if (array_key_exists('catatan_dokter', $data)) {
                $a->update(['catatan_dokter' => $data['catatan_dokter']]);
            }
            return $a;
        });

        if (! $hasil) {
            return response()->json(['message' => 'Catatan hanya bisa diisi saat pasien sedang diperiksa.'], 422);
        }

        return response()->json([
            'message' => 'Catatan tersimpan.',
            'data'    => $this->format($hasil->fresh(['pasien', 'resepObat.obat'])),
        ]);
    }

    public function selesai(Request $request, int $id)
    {
        $antrian = $this->antrianMilik($request, $id);

        $data = $request->validate(
            array_merge(['catatan_dokter' => 'required|string|max:2000'], $this->aturanResep($antrian)),
            array_merge(['catatan_dokter.required' => 'Catatan pemeriksaan wajib diisi.'], $this->pesanResep())
        );

        $hasil = DB::transaction(function () use ($antrian, $data, $request) {
            $a = Antrian::whereKey($antrian->id)->lockForUpdate()->first();
            if ($a->status !== 'diperiksa') {
                return null;
            }
            // Resep disimpan lebih dulu; bila gagal, status tidak berubah (transaksi dibatalkan).
            if ($request->has('resep')) {
                $this->sinkronResep($a, $data['resep'] ?? []);
            }
            $a->update([
                'catatan_dokter' => $data['catatan_dokter'],
                'status'         => 'selesai',
                'waktu_selesai'  => now(),
            ]);
            return $a;
        });

        if (! $hasil) {
            return response()->json(['message' => 'Pasien belum diperiksa atau sudah selesai.'], 422);
        }

        return response()->json([
            'message' => 'Pemeriksaan selesai.',
            'data'    => $this->format($hasil->fresh(['pasien', 'resepObat.obat'])),
        ]);
    }
}