<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PembelianObat;
use App\Models\Supplier;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD supplier (Admin).
 *
 *   GET    /api/admin/supplier         index    daftar berhalaman + pencarian
 *   POST   /api/admin/supplier         store    tambah
 *   GET    /api/admin/supplier/{id}    show     detail
 *   PUT    /api/admin/supplier/{id}    update   ubah
 *   DELETE /api/admin/supplier/{id}    destroy  hapus (409 bila sudah dipakai pembelian obat)
 *
 * Controller resource hanya berisi method CRUD. Model Supplier & PembelianObat
 * dipakai apa adanya (tanpa method tambahan di model).
 *
 * Format respons (dibaca ApiClient / ApiPage di Flutter):
 *   {"status": true, "message": "...", "data": ...}
 *   index menambah "meta": {current_page, last_page, per_page, total}
 *   gagal validasi (422) memakai format bawaan Laravel: {"message", "errors"}
 */
class SupplierController extends Controller
{
    /** Kolom yang dikirim ke klien. */
    private const KOLOM = ['id', 'nama_supplier', 'no_hp', 'alamat'];

    /** Jumlah data per halaman (bawaan & batas atas). */
    private const PER_HALAMAN = 10;
    private const PER_HALAMAN_MAKS = 100;

    /**
     * Daftar supplier. Query: ?page=1&search=kata&per_page=10
     * 'search' mencocokkan nama, no. HP, atau alamat.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'   => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::PER_HALAMAN_MAKS],
        ]);

        $perHalaman = (int) $request->query('per_page', self::PER_HALAMAN);
        $kataCari = trim((string) $request->query('search', ''));

        $query = Supplier::query()->orderBy('nama_supplier');

        if ($kataCari !== '') {
            // Karakter khusus LIKE (% _ \) dianggap teks biasa.
            $pola = '%' . addcslashes($kataCari, '\\%_') . '%';

            $query->where(function ($q) use ($pola) {
                $q->where('nama_supplier', 'like', $pola)
                    ->orWhere('no_hp', 'like', $pola)
                    ->orWhere('alamat', 'like', $pola);
            });
        }

        $hasil = $query->paginate($perHalaman);

        return response()->json([
            'status'  => true,
            'message' => 'Data supplier berhasil diambil.',
            'data'    => $hasil->getCollection()
                ->map(fn (Supplier $s) => $s->only(self::KOLOM))
                ->values(),
            'meta'    => [
                'current_page' => $hasil->currentPage(),
                'last_page'    => $hasil->lastPage(),
                'per_page'     => $hasil->perPage(),
                'total'        => $hasil->total(),
            ],
        ]);
    }

    /** Tambah supplier. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            [
                'nama_supplier' => [
                    'required', 'string', 'min:3', 'max:150',
                    Rule::unique('supplier', 'nama_supplier'),
                ],
                'no_hp'  => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s]+$/'],
                'alamat' => ['nullable', 'string', 'max:65535'],
            ],
            $this->pesan()
        );

        // Diisi satu per satu (tidak bergantung pada $fillable di model).
        $supplier = new Supplier();
        $supplier->nama_supplier = $data['nama_supplier'];
        $supplier->no_hp = $data['no_hp'] ?? null;
        $supplier->alamat = $data['alamat'] ?? null;
        $supplier->save();

        return response()->json([
            'status'  => true,
            'message' => 'Supplier berhasil ditambahkan.',
            'data'    => $supplier->only(self::KOLOM),
        ], 201);
    }

    /** Detail satu supplier. */
    public function show(string $id): JsonResponse
    {
        $supplier = Supplier::find($id);
        if ($supplier === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data supplier berhasil diambil.',
            'data'    => $supplier->only(self::KOLOM),
        ]);
    }

    /** Ubah supplier. */
    public function update(Request $request, string $id): JsonResponse
    {
        $supplier = Supplier::find($id);
        if ($supplier === null) {
            return $this->tidakDitemukan();
        }

        $data = $request->validate(
            [
                'nama_supplier' => [
                    'required', 'string', 'min:3', 'max:150',
                    Rule::unique('supplier', 'nama_supplier')->ignore($supplier->id),
                ],
                'no_hp'  => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s]+$/'],
                'alamat' => ['nullable', 'string', 'max:65535'],
            ],
            $this->pesan()
        );

        $supplier->nama_supplier = $data['nama_supplier'];
        $supplier->no_hp = $data['no_hp'] ?? null;
        $supplier->alamat = $data['alamat'] ?? null;
        $supplier->save();

        return response()->json([
            'status'  => true,
            'message' => 'Supplier berhasil diperbarui.',
            'data'    => $supplier->only(self::KOLOM),
        ]);
    }

    /** Hapus supplier. 409 bila sudah dipakai pada pembelian obat (FK). */
    public function destroy(string $id): JsonResponse
    {
        $supplier = Supplier::find($id);
        if ($supplier === null) {
            return $this->tidakDitemukan();
        }

        $pesanDipakai = 'Supplier ini sudah dipakai pada data pembelian obat sehingga tidak dapat dihapus.';

        if (PembelianObat::where('supplier_id', $supplier->id)->exists()) {
            return response()->json(['status' => false, 'message' => $pesanDipakai], 409);
        }

        try {
            $supplier->delete();
        } catch (QueryException $e) {
            // Pengaman bila data baru dipakai tepat saat proses hapus (pelanggaran FK).
            if ($e->getCode() === '23000') {
                return response()->json(['status' => false, 'message' => $pesanDipakai], 409);
            }
            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Supplier berhasil dihapus.',
        ]);
    }

    // -------------------------------------------------------------------------
    // Pembantu privat (bukan endpoint)
    // -------------------------------------------------------------------------

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Data supplier tidak ditemukan.',
        ], 404);
    }

    /** Pesan validasi berbahasa Indonesia. */
    private function pesan(): array
    {
        return [
            'nama_supplier.required' => 'Nama supplier wajib diisi.',
            'nama_supplier.min'      => 'Nama supplier minimal 3 karakter.',
            'nama_supplier.max'      => 'Nama supplier maksimal 150 karakter.',
            'nama_supplier.unique'   => 'Nama supplier sudah terdaftar.',
            'no_hp.max'              => 'No. HP maksimal 20 karakter.',
            'no_hp.regex'            => 'No. HP hanya boleh berisi angka, spasi, tanda + dan -.',
        ];
    }
}