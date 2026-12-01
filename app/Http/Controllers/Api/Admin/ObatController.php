<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DetailPembelianObat;
use App\Models\DetailTransaksi;
use App\Models\Obat;
use App\Models\PenyesuaianStok;
use App\Models\ResepObat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ObatController extends Controller
{
    /** GET /admin/obat */
    public function index(Request $request): JsonResponse
    {
        $perHalaman = min(max($request->integer('per_page', 100), 1), 500);

        $hasil = Obat::query()
            ->orderBy('nama_obat')
            ->paginate($perHalaman);

        return response()->json($hasil);
    }

    /** POST /admin/obat */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validasi($request);

        // Tidak memakai mass assignment agar tidak bergantung pada $fillable.
        $obat = new Obat();
        $obat->nama_obat = $data['nama_obat'];
        $obat->harga_jual = $data['harga_jual'];
        $obat->save();

        return response()->json(['data' => $obat->fresh()], 201);
    }

    /** GET /admin/obat/{obat} */
    public function show(Obat $obat): JsonResponse
    {
        return response()->json(['data' => $obat]);
    }

    /** PUT/PATCH /admin/obat/{obat} */
    public function update(Request $request, Obat $obat): JsonResponse
    {
        $data = $this->validasi($request);

        $obat->nama_obat = $data['nama_obat'];
        $obat->harga_jual = $data['harga_jual'];
        $obat->save();

        return response()->json(['data' => $obat->fresh()]);
    }

    /** DELETE /admin/obat/{obat} */
    public function destroy(Obat $obat): JsonResponse
    {
        $sudahDipakai =
            ResepObat::query()->where('obat_id', $obat->id)->exists()
            || DetailPembelianObat::query()->where('obat_id', $obat->id)->exists()
            || DetailTransaksi::query()->where('obat_id', $obat->id)->exists()
            || PenyesuaianStok::query()->where('obat_id', $obat->id)->exists();

        if ($sudahDipakai) {
            return response()->json([
                'message' => 'Obat tidak dapat dihapus karena sudah dipakai pada resep, pembelian, transaksi, atau penyesuaian stok.',
            ], 409);
        }

        $obat->delete();

        return response()->json(null, 204);
    }

    private function validasi(Request $request): array
    {
        return $request->validate([
            'nama_obat'  => ['required', 'string', 'max:150'],
            'harga_jual' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
        ]);
    }
}