<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use App\Models\Peran;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD Peran (khusus admin).
 *
 *   GET    /api/admin/peran          index    daftar berhalaman (?page=&search=&per_page=)
 *   POST   /api/admin/peran          store    tambah
 *   GET    /api/admin/peran/{id}     show     detail
 *   PUT    /api/admin/peran/{id}     update   ubah
 *   DELETE /api/admin/peran/{id}     destroy  hapus
 *
 * Aturan pengaman:
 *  - Peran bawaan (admin, bidan, staf, owner) tidak boleh diganti nama
 *    (422) dan tidak boleh dihapus (403), karena namanya dipakai langsung oleh
 *    role.filter & router Flutter. Keterangannya tetap boleh diubah.
 *  - Peran yang masih dipakai pengguna tidak boleh dihapus (409).
 *
 * Controller ini hanya memakai model apa adanya (Peran, Pengguna): tidak ada
 * method relasi / scope tambahan, sehingga pengecekan "dipakai pengguna"
 * dilakukan lewat query langsung ke Pengguna.
 */
class PeranController extends Controller
{
    /** Nama peran bawaan sistem (huruf kecil). */
    private const BAWAAN = ['admin', 'bidan', 'staf', 'owner'];

    /**
     * Daftar peran berhalaman.
     * Query: page, per_page (default 15, maks 100), search (nama / keterangan).
     */
    public function index(Request $request): JsonResponse
    {
        $perHalaman = (int) $request->query('per_page', 15);
        $perHalaman = max(1, min($perHalaman, 100));

        $query = Peran::query()->select('id', 'nama_peran', 'keterangan');

        $cari = trim((string) $request->query('search', ''));
        if ($cari !== '') {
            // Escape karakter khusus LIKE agar pencarian "%" / "_" tidak meluas.
            $kata = '%' . addcslashes($cari, '\\%_') . '%';
            $query->where(function ($q) use ($kata) {
                $q->where('nama_peran', 'like', $kata)
                  ->orWhere('keterangan', 'like', $kata);
            });
        }

        // Format paginate Laravel (current_page, last_page, per_page, total, data)
        // dibaca langsung oleh ApiPage.fromJson di Flutter.
        return response()->json(
            $query->orderBy('id')->paginate($perHalaman)
        );
    }

    /**
     * Tambah peran baru.
     * Body: nama_peran (wajib, unik), keterangan (opsional).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            [
                'nama_peran' => ['required', 'string', 'max:50', Rule::unique('peran', 'nama_peran')],
                'keterangan' => ['nullable', 'string', 'max:255'],
            ],
            [
                'nama_peran.required' => 'Nama peran wajib diisi.',
                'nama_peran.max'      => 'Nama peran maksimal 50 karakter.',
                'nama_peran.unique'   => 'Nama peran sudah dipakai.',
                'keterangan.max'      => 'Keterangan maksimal 255 karakter.',
            ]
        );

        $peran = new Peran();
        $peran->nama_peran = trim($data['nama_peran']);
        $peran->keterangan = isset($data['keterangan']) ? trim($data['keterangan']) : null;
        $peran->save();

        return response()->json([
            'status'  => true,
            'message' => 'Peran berhasil ditambahkan.',
            'data'    => $peran->only(['id', 'nama_peran', 'keterangan']),
        ], 201);
    }

    /**
     * Detail satu peran.
     */
    public function show(string $peran): JsonResponse
    {
        $data = Peran::query()
            ->select('id', 'nama_peran', 'keterangan')
            ->find($peran);

        if ($data === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Peran tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data'   => $data,
        ]);
    }

    /**
     * Ubah peran.
     * Body: nama_peran (wajib, unik), keterangan (opsional).
     * Peran bawaan: nama tidak boleh berubah, hanya keterangan.
     */
    public function update(Request $request, string $peran): JsonResponse
    {
        $data = Peran::find($peran);

        if ($data === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Peran tidak ditemukan.',
            ], 404);
        }

        $input = $request->validate(
            [
                'nama_peran' => [
                    'required', 'string', 'max:50',
                    Rule::unique('peran', 'nama_peran')->ignore($data->id),
                ],
                'keterangan' => ['nullable', 'string', 'max:255'],
            ],
            [
                'nama_peran.required' => 'Nama peran wajib diisi.',
                'nama_peran.max'      => 'Nama peran maksimal 50 karakter.',
                'nama_peran.unique'   => 'Nama peran sudah dipakai.',
                'keterangan.max'      => 'Keterangan maksimal 255 karakter.',
            ]
        );

        $namaBaru = trim($input['nama_peran']);
        $bawaan   = in_array(strtolower($data->nama_peran), self::BAWAAN, true);

        if ($bawaan) {
            // Nama peran bawaan dikunci (dibandingkan tanpa membedakan huruf besar/kecil).
            if (strtolower($namaBaru) !== strtolower($data->nama_peran)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Nama peran bawaan tidak dapat diubah.',
                    'errors'  => [
                        'nama_peran' => ['Nama peran bawaan tidak dapat diubah.'],
                    ],
                ], 422);
            }
            // Nama tetap seperti semula; hanya keterangan yang diperbarui.
        } else {
            // Peran kustom tidak boleh diganti menjadi nama peran bawaan.
            if (in_array(strtolower($namaBaru), self::BAWAAN, true)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Nama tersebut dipakai peran bawaan.',
                    'errors'  => [
                        'nama_peran' => ['Nama tersebut dipakai peran bawaan.'],
                    ],
                ], 422);
            }
            $data->nama_peran = $namaBaru;
        }

        $data->keterangan = isset($input['keterangan']) ? trim($input['keterangan']) : null;
        $data->save();

        return response()->json([
            'status'  => true,
            'message' => 'Peran berhasil diperbarui.',
            'data'    => $data->only(['id', 'nama_peran', 'keterangan']),
        ]);
    }

    /**
     * Hapus peran.
     *  403 : peran bawaan
     *  409 : masih dipakai pengguna
     */
    public function destroy(string $peran): JsonResponse
    {
        $data = Peran::find($peran);

        if ($data === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Peran tidak ditemukan.',
            ], 404);
        }

        if (in_array(strtolower($data->nama_peran), self::BAWAAN, true)) {
            return response()->json([
                'status'  => false,
                'message' => 'Peran bawaan sistem tidak dapat dihapus.',
            ], 403);
        }

        if (Pengguna::where('peran_id', $data->id)->exists()) {
            return response()->json([
                'status'  => false,
                'message' => 'Peran tidak dapat dihapus karena masih digunakan oleh pengguna.',
            ], 409);
        }

        try {
            $data->delete();
        } catch (QueryException $e) {
            // Jaga-jaga bila ada pengguna baru yang memakai peran ini
            // di antara pengecekan di atas dan proses hapus (foreign key).
            return response()->json([
                'status'  => false,
                'message' => 'Peran tidak dapat dihapus karena masih digunakan.',
            ], 409);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Peran berhasil dihapus.',
        ]);
    }
}