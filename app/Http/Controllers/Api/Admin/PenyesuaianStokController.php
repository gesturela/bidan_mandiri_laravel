<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PenyesuaianStok;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penyesuaian stok (ADMIN, read-only): hanya index & show.
 *
 * Route:
 *   Route::apiResource('penyesuaian-stok', Admin\PenyesuaianStokController::class)
 *       ->only(['index', 'show'])
 *       ->parameters(['penyesuaian-stok' => 'penyesuaian_stok']);
 *
 * Model PenyesuaianStok dipakai apa adanya (tanpa method tambahan). Nama obat
 * dan nama pencatat diambil lewat join di query, sehingga tidak bergantung
 * pada relasi di model.
 *
 * Bentuk respons (cocok dengan Flutter ApiPage / ApiClient.ambilData):
 *   index : paginate Laravel -> { data: [...], current_page, last_page, per_page, total, ... }
 *   show  : { data: {...} }
 *   item  : id, obat_id, dicatat_oleh, jumlah, alasan, waktu, nama_obat, nama_pencatat
 *
 * Query index (semua opsional):
 *   ?page=1  ?per_page=10 (maks 100)  ?search=kata (nama obat / alasan)  ?obat_id=5
 */
class PenyesuaianStokController extends Controller
{
    /**
     * GET /api/admin/penyesuaian-stok
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search'   => ['nullable', 'string', 'max:100'],
            'obat_id'  => ['nullable', 'integer', 'exists:obat,id'],
        ]);

        $perHalaman = (int) $request->input('per_page', 10);
        $kata       = trim((string) $request->input('search', ''));

        $query = PenyesuaianStok::query()
            ->join('obat', 'obat.id', '=', 'penyesuaian_stok.obat_id')
            ->join('pengguna', 'pengguna.id', '=', 'penyesuaian_stok.dicatat_oleh')
            ->select([
                'penyesuaian_stok.id',
                'penyesuaian_stok.obat_id',
                'penyesuaian_stok.dicatat_oleh',
                'penyesuaian_stok.jumlah',
                'penyesuaian_stok.alasan',
                'penyesuaian_stok.waktu',
                'obat.nama_obat as nama_obat',
                'pengguna.nama as nama_pencatat',
            ]);

        if ($request->filled('obat_id')) {
            $query->where('penyesuaian_stok.obat_id', $request->input('obat_id'));
        }

        if ($kata !== '') {
            $query->where(function ($q) use ($kata) {
                $q->where('obat.nama_obat', 'like', '%' . $kata . '%')
                  ->orWhere('penyesuaian_stok.alasan', 'like', '%' . $kata . '%');
            });
        }

        $hasil = $query
            ->orderByDesc('penyesuaian_stok.waktu')
            ->orderByDesc('penyesuaian_stok.id')
            ->paginate($perHalaman);

        return response()->json($hasil);
    }

    /**
     * GET /api/admin/penyesuaian-stok/{penyesuaian_stok}
     *
     * Parameter route dibaca sebagai id biasa (bukan route-model binding)
     * agar join nama obat & pencatat ikut terbawa.
     */
    public function show(string $penyesuaian_stok): JsonResponse
    {
        $data = PenyesuaianStok::query()
            ->join('obat', 'obat.id', '=', 'penyesuaian_stok.obat_id')
            ->join('pengguna', 'pengguna.id', '=', 'penyesuaian_stok.dicatat_oleh')
            ->where('penyesuaian_stok.id', $penyesuaian_stok)
            ->select([
                'penyesuaian_stok.id',
                'penyesuaian_stok.obat_id',
                'penyesuaian_stok.dicatat_oleh',
                'penyesuaian_stok.jumlah',
                'penyesuaian_stok.alasan',
                'penyesuaian_stok.waktu',
                'obat.nama_obat as nama_obat',
                'pengguna.nama as nama_pencatat',
            ])
            ->first();

        if ($data === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Data penyesuaian stok tidak ditemukan.',
            ], 404);
        }

        return response()->json(['data' => $data]);
    }
}
