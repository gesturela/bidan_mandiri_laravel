<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\Transaksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Transaksi (peran Admin, HANYA BACA): index & show.
 *
 * Route : Route::apiResource('transaksi', Admin\TransaksiController::class)->only(['index', 'show']);
 *
 * Catatan: controller ini hanya memakai query dasar dari model
 * (Transaksi & DetailTransaksi), tanpa relasi/method tambahan di model.
 */
class TransaksiController extends Controller
{
    /**
     * GET /api/admin/transaksi
     * Query: page, per_page, search (no_transaksi / catatan), status, metode_bayar
     *
     * Respons: { data: [...], meta: {...paginasi}, ringkasan: {...} }
     * 'ringkasan' dihitung dari SEMUA data sesuai filter (bukan hanya halaman ini).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'      => ['nullable', 'string', 'max:100'],
            'status'      => ['nullable', Rule::in(['lunas', 'batal'])],
            'metode_bayar' => ['nullable', Rule::in(['tunai', 'transfer', 'qris'])],
            'per_page'    => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Transaksi::query();

        if ($request->filled('search')) {
            $kata = trim($request->input('search'));
            $query->where(function ($q) use ($kata) {
                $q->where('no_transaksi', 'like', "%{$kata}%")
                  ->orWhere('catatan', 'like', "%{$kata}%");
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('metode_bayar')) {
            $query->where('metode_bayar', $request->input('metode_bayar'));
        }

        // Ringkasan KPI mengikuti filter yang sama (dihitung sebelum paginasi).
        $agregat = (clone $query)
            ->toBase()
            ->selectRaw("COALESCE(SUM(status = 'lunas'), 0) AS jumlah_lunas")
            ->selectRaw("COALESCE(SUM(status = 'batal'), 0) AS jumlah_batal")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'lunas' THEN total ELSE 0 END), 0) AS total_pendapatan")
            ->first();

        $halaman = $query
            ->select([
                'id', 'no_transaksi', 'kunjungan_id', 'dicatat_oleh',
                'metode_bayar', 'status', 'total', 'waktu_bayar', 'catatan',
            ])
            ->orderByDesc('waktu_bayar')
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 10))
            ->withQueryString();

        $data = $halaman->getCollection()->map(fn ($t) => [
            'id'           => $t->id,
            'no_transaksi' => $t->no_transaksi,
            'kunjungan_id' => $t->kunjungan_id,
            'dicatat_oleh' => $t->dicatat_oleh,
            'metode_bayar' => $t->metode_bayar,
            'status'       => $t->status,
            'total'        => (float) $t->total,
            'waktu_bayar'  => $t->waktu_bayar,
            'catatan'      => $t->catatan,
        ])->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $halaman->currentPage(),
                'last_page'    => $halaman->lastPage(),
                'per_page'     => $halaman->perPage(),
                'total'        => $halaman->total(),
            ],
            'ringkasan' => [
                'jumlah_lunas'     => (int) $agregat->jumlah_lunas,
                'jumlah_batal'     => (int) $agregat->jumlah_batal,
                'total_pendapatan' => (float) $agregat->total_pendapatan,
            ],
        ]);
    }

    /**
     * GET /api/admin/transaksi/{transaksi}
     * Respons: { data: { ...header transaksi, detail: [ ...baris detail_transaksi ] } }
     * ID tidak ditemukan -> 404 (route model binding).
     */
    public function show(Transaksi $transaksi): JsonResponse
    {
        $detail = DetailTransaksi::query()
            ->where('transaksi_id', $transaksi->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($d) => [
                'id'                 => $d->id,
                'transaksi_id'       => $d->transaksi_id,
                'jenis_item'         => $d->jenis_item,
                'layanan_id'         => $d->layanan_id,
                'obat_id'            => $d->obat_id,
                'jenis_imunisasi_id' => $d->jenis_imunisasi_id,
                'metode_kb_id'       => $d->metode_kb_id,
                'nama_item'          => $d->nama_item,
                'jumlah'             => (int) $d->jumlah,
                'harga_satuan'       => (float) $d->harga_satuan,
                'subtotal'           => (float) $d->subtotal,
            ])
            ->values();

        return response()->json([
            'data' => [
                'id'           => $transaksi->id,
                'no_transaksi' => $transaksi->no_transaksi,
                'kunjungan_id' => $transaksi->kunjungan_id,
                'dicatat_oleh' => $transaksi->dicatat_oleh,
                'metode_bayar' => $transaksi->metode_bayar,
                'status'       => $transaksi->status,
                'total'        => (float) $transaksi->total,
                'waktu_bayar'  => $transaksi->waktu_bayar,
                'catatan'      => $transaksi->catatan,
                'detail'       => $detail,
            ],
        ]);
    }
}
