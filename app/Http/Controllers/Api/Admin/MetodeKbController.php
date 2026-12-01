<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\MetodeKb;
use App\Models\PelayananKb;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD Metode KB (peran admin).
 *
 *   GET    /api/admin/metode-kb              index   (?page=&search=)
 *   POST   /api/admin/metode-kb              store
 *   GET    /api/admin/metode-kb/{metode_kb}  show
 *   PUT    /api/admin/metode-kb/{metode_kb}  update
 *   DELETE /api/admin/metode-kb/{metode_kb}  destroy (409 bila masih dipakai)
 *
 * Tabel `metode_kb`: id, nama_metode (unik, maks 100), harga (decimal 12,2).
 * Hanya berisi method CRUD, sesuai konvensi di routes/api.php.
 * Model MetodeKb dipakai apa adanya (tanpa method tambahan).
 */
class MetodeKbController extends Controller
{
    private const PESAN = [
        'nama_metode.required' => 'Nama metode wajib diisi.',
        'nama_metode.string'   => 'Nama metode harus berupa teks.',
        'nama_metode.max'      => 'Nama metode maksimal 100 karakter.',
        'nama_metode.unique'   => 'Nama metode sudah digunakan.',
        'harga.required'       => 'Harga wajib diisi (isi 0 jika belum ditentukan).',
        'harga.integer'        => 'Harga harus berupa angka bulat.',
        'harga.min'            => 'Harga tidak boleh negatif.',
        'harga.max'            => 'Harga terlalu besar.',
    ];

    /**
     * Daftar berhalaman. Respons berformat paginate Laravel
     * (data + current_page, last_page, per_page, total di root),
     * sesuai yang dibaca ApiPage di Flutter.
     */
    public function index(Request $request): JsonResponse
    {
        $cari = trim((string) $request->query('search', ''));

        $daftar = MetodeKb::query()
            ->when($cari !== '', function ($query) use ($cari) {
                $query->where('nama_metode', 'like', '%' . $cari . '%');
            })
            ->orderBy('nama_metode')
            ->paginate(10)
            ->withQueryString();

        return response()->json($daftar);
    }

    /**
     * Tambah data baru.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama_metode' => ['required', 'string', 'max:100', Rule::unique('metode_kb', 'nama_metode')],
            'harga'       => ['required', 'integer', 'min:0', 'max:9999999999'],
        ], self::PESAN);

        // Diisi satu per satu agar tidak bergantung pada $fillable di model.
        $metode = new MetodeKb();
        $metode->nama_metode = $data['nama_metode'];
        $metode->harga = $data['harga'];
        $metode->save();

        return response()->json([
            'status'  => true,
            'message' => 'Metode KB berhasil ditambahkan.',
            'data'    => $metode->fresh(),
        ], 201);
    }

    /**
     * Detail satu data.
     */
    public function show(MetodeKb $metode_kb): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data'   => $metode_kb,
        ]);
    }

    /**
     * Ubah data.
     */
    public function update(Request $request, MetodeKb $metode_kb): JsonResponse
    {
        $data = $request->validate([
            'nama_metode' => [
                'required', 'string', 'max:100',
                Rule::unique('metode_kb', 'nama_metode')->ignore($metode_kb->id),
            ],
            'harga'       => ['required', 'integer', 'min:0', 'max:9999999999'],
        ], self::PESAN);

        $metode_kb->nama_metode = $data['nama_metode'];
        $metode_kb->harga = $data['harga'];
        $metode_kb->save();

        return response()->json([
            'status'  => true,
            'message' => 'Metode KB berhasil diperbarui.',
            'data'    => $metode_kb->fresh(),
        ]);
    }

    /**
     * Hapus data. Ditolak (409) bila sudah dipakai pelayanan KB atau detail transaksi.
     */
    public function destroy(MetodeKb $metode_kb): JsonResponse
    {
        $dipakai = PelayananKb::where('metode_kb_id', $metode_kb->id)->exists()
            || DetailTransaksi::where('metode_kb_id', $metode_kb->id)->exists();

        if ($dipakai) {
            return response()->json([
                'status'  => false,
                'message' => 'Metode KB tidak dapat dihapus karena sudah digunakan pada data pelayanan atau transaksi.',
            ], 409);
        }

        try {
            $metode_kb->delete();
        } catch (QueryException $e) {
            // Pengaman terakhir bila ada relasi FK lain yang belum terduga.
            if ($e->getCode() === '23000') {
                return response()->json([
                    'status'  => false,
                    'message' => 'Metode KB tidak dapat dihapus karena masih digunakan.',
                ], 409);
            }
            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Metode KB berhasil dihapus.',
        ]);
    }
}