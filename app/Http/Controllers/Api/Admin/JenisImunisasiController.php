<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\JenisImunisasi;
use App\Models\PemberianImunisasi;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD Jenis Imunisasi (admin).
 *
 * Route::apiResource('jenis-imunisasi', ...)->parameters(['jenis-imunisasi' => 'jenis_imunisasi'])
 *
 * Controller ini hanya berisi method CRUD. Model dipakai apa adanya
 * (tanpa method tambahan), sehingga pengecekan "masih dipakai" dilakukan
 * lewat query langsung ke model tabel yang mereferensikan.
 */
class JenisImunisasiController extends Controller
{
    /** GET /admin/jenis-imunisasi?search=&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $perHalaman = min(max((int) $request->query('per_page', 15), 1), 100);
        $cari = trim((string) $request->query('search', ''));

        $query = JenisImunisasi::query();

        if ($cari !== '') {
            $query->where('nama_imunisasi', 'like', '%' . $cari . '%');
        }

        // Respons paginate Laravel: data + current_page, last_page, per_page, total
        // (format yang dibaca ApiPage.fromJson di Flutter).
        $halaman = $query->orderBy('nama_imunisasi')->paginate($perHalaman);

        return response()->json($halaman);
    }

    /** POST /admin/jenis-imunisasi */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama_imunisasi' => ['required', 'string', 'max:100', 'unique:jenis_imunisasi,nama_imunisasi'],
            'harga'          => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
        ], $this->pesan());

        $jenis = new JenisImunisasi();
        $jenis->nama_imunisasi = trim($data['nama_imunisasi']);
        $jenis->harga = $data['harga'];
        $jenis->save();

        return response()->json([
            'status'  => true,
            'message' => 'Jenis imunisasi berhasil ditambahkan.',
            'data'    => $jenis->fresh(),
        ], 201);
    }

    /** GET /admin/jenis-imunisasi/{jenis_imunisasi} */
    public function show(JenisImunisasi $jenis_imunisasi): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data'   => $jenis_imunisasi,
        ]);
    }

    /** PUT/PATCH /admin/jenis-imunisasi/{jenis_imunisasi} */
    public function update(Request $request, JenisImunisasi $jenis_imunisasi): JsonResponse
    {
        $data = $request->validate([
            'nama_imunisasi' => [
                'required', 'string', 'max:100',
                Rule::unique('jenis_imunisasi', 'nama_imunisasi')->ignore($jenis_imunisasi->id),
            ],
            'harga'          => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
        ], $this->pesan());

        $jenis_imunisasi->nama_imunisasi = trim($data['nama_imunisasi']);
        $jenis_imunisasi->harga = $data['harga'];
        $jenis_imunisasi->save();

        return response()->json([
            'status'  => true,
            'message' => 'Jenis imunisasi berhasil diperbarui.',
            'data'    => $jenis_imunisasi->fresh(),
        ]);
    }

    /** DELETE /admin/jenis-imunisasi/{jenis_imunisasi}  (409 bila sudah dipakai) */
    public function destroy(JenisImunisasi $jenis_imunisasi): JsonResponse
    {
        $dipakai = PemberianImunisasi::where('jenis_imunisasi_id', $jenis_imunisasi->id)->exists()
            || DetailTransaksi::where('jenis_imunisasi_id', $jenis_imunisasi->id)->exists();

        if ($dipakai) {
            return $this->konflik();
        }

        try {
            $jenis_imunisasi->delete();
        } catch (QueryException $e) {
            // Pengaman bila ada data baru yang memakai jenis ini sesaat setelah pengecekan.
            if ($e->getCode() === '23000') {
                return $this->konflik();
            }
            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Jenis imunisasi berhasil dihapus.',
        ]);
    }

    private function konflik(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Jenis imunisasi tidak dapat dihapus karena sudah dipakai pada data pemeriksaan atau transaksi.',
        ], 409);
    }

    /** @return array<string, string> */
    private function pesan(): array
    {
        return [
            'nama_imunisasi.required' => 'Nama imunisasi wajib diisi.',
            'nama_imunisasi.max'      => 'Nama imunisasi maksimal 100 karakter.',
            'nama_imunisasi.unique'   => 'Nama imunisasi sudah terdaftar.',
            'harga.required'          => 'Harga wajib diisi.',
            'harga.numeric'           => 'Harga harus berupa angka.',
            'harga.min'               => 'Harga tidak boleh negatif.',
            'harga.max'               => 'Harga terlalu besar.',
        ];
    }
}