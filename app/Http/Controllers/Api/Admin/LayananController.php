<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\KunjunganLayanan;
use App\Models\Layanan;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD layanan (master data) - peran Admin.
 *
 *   GET    /api/admin/layanan        index   (?page=&per_page=&search=)
 *   POST   /api/admin/layanan        store
 *   GET    /api/admin/layanan/{id}   show
 *   PUT    /api/admin/layanan/{id}   update
 *   DELETE /api/admin/layanan/{id}   destroy (409 bila sudah dipakai kunjungan)
 *
 * Aktif / nonaktif ada di LayananAktifController.
 *
 * Catatan: model Layanan dipakai apa adanya (tanpa method tambahan). Kolom diisi
 * lewat penugasan atribut langsung, sehingga tidak bergantung pada $fillable.
 */
class LayananController extends Controller
{
    /** Daftar layanan berhalaman, bisa dicari berdasarkan nama. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'   => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Layanan::query()->orderBy('id');

        $cari = trim((string) $request->query('search', ''));
        if ($cari !== '') {
            $query->where('nama_layanan', 'like', '%' . $cari . '%');
        }

        $perHalaman = (int) $request->query('per_page', 10);

        // Format paginate Laravel: data, current_page, last_page, per_page, total.
        $halaman = $query->paginate($perHalaman)
            ->through(fn (Layanan $layanan) => $this->bentuk($layanan));

        return response()->json($halaman);
    }

    /** Tambah layanan baru. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->aturan(), $this->pesan());

        $layanan = new Layanan();
        $layanan->nama_layanan = trim($data['nama_layanan']);
        $layanan->tarif        = $data['tarif'];
        $layanan->aktif        = $data['aktif'] ?? true;
        $layanan->save();

        return response()->json([
            'status'  => true,
            'message' => 'Layanan berhasil ditambahkan.',
            'data'    => $this->bentuk($layanan),
        ], 201);
    }

    /** Detail satu layanan. */
    public function show(string $id): JsonResponse
    {
        $layanan = Layanan::find($id);
        if ($layanan === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status' => true,
            'data'   => $this->bentuk($layanan),
        ]);
    }

    /** Ubah layanan. */
    public function update(Request $request, string $id): JsonResponse
    {
        $layanan = Layanan::find($id);
        if ($layanan === null) {
            return $this->tidakDitemukan();
        }

        $data = $request->validate($this->aturan($layanan->id), $this->pesan());

        $layanan->nama_layanan = trim($data['nama_layanan']);
        $layanan->tarif        = $data['tarif'];
        if (array_key_exists('aktif', $data)) {
            $layanan->aktif = $data['aktif'];
        }
        $layanan->save();

        return response()->json([
            'status'  => true,
            'message' => 'Layanan berhasil diperbarui.',
            'data'    => $this->bentuk($layanan),
        ]);
    }

    /** Hapus layanan. Layanan yang sudah dipakai kunjungan tidak bisa dihapus. */
    public function destroy(string $id): JsonResponse
    {
        $layanan = Layanan::find($id);
        if ($layanan === null) {
            return $this->tidakDitemukan();
        }

        $pesanKonflik = 'Layanan sudah dipakai pada data kunjungan sehingga tidak '
            . 'bisa dihapus. Nonaktifkan saja agar tidak muncul di pilihan baru.';

        // Pemeriksaan di depan (pesan jelas) ...
        if (KunjunganLayanan::where('layanan_id', $layanan->id)->exists()) {
            return response()->json(['status' => false, 'message' => $pesanKonflik], 409);
        }

        // ... dan pengaman terakhir bila ada tabel lain yang memakai layanan (FK).
        try {
            $layanan->delete();
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                return response()->json(['status' => false, 'message' => $pesanKonflik], 409);
            }
            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Layanan berhasil dihapus.',
        ]);
    }

    // -------------------------------------------------------------------------
    // BANTU
    // -------------------------------------------------------------------------

    /** Aturan validasi store/update. $ignoreId dipakai agar nama sendiri tidak dianggap kembar. */
    private function aturan(?int $ignoreId = null): array
    {
        return [
            'nama_layanan' => [
                'required', 'string', 'max:150',
                Rule::unique('layanan', 'nama_layanan')->ignore($ignoreId),
            ],
            'tarif' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'aktif' => ['sometimes', 'boolean'],
        ];
    }

    private function pesan(): array
    {
        return [
            'nama_layanan.required' => 'Nama layanan wajib diisi.',
            'nama_layanan.max'      => 'Nama layanan maksimal 150 karakter.',
            'nama_layanan.unique'   => 'Nama layanan sudah digunakan.',
            'tarif.required'        => 'Tarif wajib diisi.',
            'tarif.numeric'         => 'Tarif harus berupa angka.',
            'tarif.min'             => 'Tarif tidak boleh negatif.',
            'tarif.max'             => 'Tarif terlalu besar.',
            'aktif.boolean'         => 'Status aktif harus benar atau salah.',
        ];
    }

    /** Bentuk JSON satu layanan (tarif angka, aktif boolean). */
    private function bentuk(Layanan $layanan): array
    {
        return [
            'id'           => (int) $layanan->id,
            'nama_layanan' => $layanan->nama_layanan,
            'tarif'        => (float) $layanan->tarif,
            'aktif'        => (bool) $layanan->aktif,
        ];
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Layanan tidak ditemukan.',
        ], 404);
    }
}