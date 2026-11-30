<?php

namespace App\Http\Controllers\Api\Master;

use App\Http\Controllers\Controller;
use App\Models\Obat;
use App\Models\ResepObat;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Master obat (data demonstrasi UKK, bukan rekomendasi klinis).
 */
class ObatController extends Controller
{
    private function pesan(): array
    {
        return [
            'kode_obat.required' => 'Kode obat wajib diisi.',
            'kode_obat.unique'   => 'Kode obat sudah dipakai.',
            'kode_obat.max'      => 'Kode obat maksimal 20 karakter.',
            'nama_obat.required' => 'Nama obat wajib diisi.',
            'nama_obat.max'      => 'Nama obat maksimal 150 karakter.',
            'satuan.required'    => 'Satuan wajib diisi.',
            'satuan.max'         => 'Satuan maksimal 30 karakter.',
        ];
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $data = Obat::query()
            ->when($q !== '', fn ($w) => $w->where(
                fn ($x) => $x->where('nama_obat', 'like', '%' . $q . '%')
                             ->orWhere('kode_obat', 'like', '%' . $q . '%')
            ))
            ->orderBy('nama_obat')
            ->get();

        return response()->json(['data' => $data]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'kode_obat' => 'required|string|max:20|unique:obat,kode_obat',
            'nama_obat' => 'required|string|max:150',
            'satuan'    => 'required|string|max:30',
            'aktif'     => 'sometimes|boolean',
        ], $this->pesan());

        $obat = Obat::create($data + ['aktif' => true]);

        return response()->json(['message' => 'Obat ditambahkan.', 'data' => $obat], 201);
    }

    public function update(Request $request, int $id)
    {
        $obat = Obat::findOrFail($id);

        $data = $request->validate([
            'kode_obat' => ['required', 'string', 'max:20', Rule::unique('obat', 'kode_obat')->ignore($obat->id)],
            'nama_obat' => 'required|string|max:150',
            'satuan'    => 'required|string|max:30',
            'aktif'     => 'sometimes|boolean',
        ], $this->pesan());

        $obat->update($data);

        return response()->json(['message' => 'Obat diperbarui.', 'data' => $obat->fresh()]);
    }

    public function toggleActive(int $id)
    {
        $obat = Obat::findOrFail($id);
        $obat->update(['aktif' => ! $obat->aktif]);

        return response()->json([
            'message' => $obat->aktif ? 'Obat diaktifkan.' : 'Obat dinonaktifkan.',
            'data'    => $obat->fresh(),
        ]);
    }

    public function destroy(int $id)
    {
        $obat = Obat::findOrFail($id);

        if (ResepObat::where('obat_id', $obat->id)->exists()) {
            return response()->json([
                'message' => 'Obat sudah pernah diresepkan. Nonaktifkan saja agar riwayat tetap utuh.',
            ], 422);
        }

        $obat->delete();

        return response()->json(['message' => 'Obat dihapus.']);
    }
}