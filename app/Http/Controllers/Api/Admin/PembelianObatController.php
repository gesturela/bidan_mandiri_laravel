<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DetailPembelianObat;
use App\Models\Obat;
use App\Models\PembelianObat;
use App\Models\Pengguna;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Pembelian obat untuk peran Admin (READ-ONLY: index & show).
 *
 * Route (routes/api.php, grup admin):
 *   Route::apiResource('pembelian-obat', Admin\PembelianObatController::class)
 *       ->only(['index', 'show'])
 *       ->parameters(['pembelian-obat' => 'pembelian_obat']);
 *
 * Catatan desain:
 * - Model hanya dipakai sebagai pintu query (tanpa menambah method / relasi di
 *   model). Nama tabel diambil dari model, sehingga tidak ditulis ulang manual.
 * - Tabel pembelian_obat tidak punya kolom total. Total dihitung di sini:
 *   SUM(jumlah * harga_beli) dari detail_pembelian_obat.
 * - detail_pembelian_obat tidak punya route sendiri: dikirim bersama header (show).
 *
 * Bentuk respons (sesuai PembelianObatService di Flutter):
 *   index : { status, data: [ {id, supplier_id, dicatat_oleh, no_faktur, tanggal,
 *             catatan, nama_supplier, nama_pencatat, total} ],
 *             current_page, last_page, per_page, total, ...,
 *             ringkasan: { jumlah_bulan_ini, total_nilai, nilai_tertinggi } }
 *   show  : { status, data: { ...kolom index..., no_hp_supplier, alamat_supplier,
 *             detail: [ {pembelian_id, obat_id, nama_obat, jumlah, harga_beli} ] } }
 */
class PembelianObatController extends Controller
{
    /**
     * GET /admin/pembelian-obat?page=1&per_page=15&search=...
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search'   => ['nullable', 'string', 'max:100'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $pembelian = (new PembelianObat)->getTable();
        $detail    = (new DetailPembelianObat)->getTable();
        $supplier  = (new Supplier)->getTable();
        $pengguna  = (new Pengguna)->getTable();

        // Subquery: total nilai per faktur.
        $totalPerFaktur = DetailPembelianObat::query()
            ->selectRaw("COALESCE(SUM({$detail}.jumlah * {$detail}.harga_beli), 0)")
            ->whereColumn("{$detail}.pembelian_id", "{$pembelian}.id");

        $query = PembelianObat::query()
            ->join($supplier, "{$supplier}.id", '=', "{$pembelian}.supplier_id")
            ->join($pengguna, "{$pengguna}.id", '=', "{$pembelian}.dicatat_oleh")
            ->select([
                "{$pembelian}.id",
                "{$pembelian}.supplier_id",
                "{$pembelian}.dicatat_oleh",
                "{$pembelian}.no_faktur",
                "{$pembelian}.tanggal",
                "{$pembelian}.catatan",
                "{$supplier}.nama_supplier",
                "{$pengguna}.nama as nama_pencatat",
            ])
            ->selectSub($totalPerFaktur, 'total');

        // Pencarian: no. faktur atau nama supplier.
        $cari = trim((string) $request->query('search', ''));
        if ($cari !== '') {
            $query->where(function ($q) use ($cari, $pembelian, $supplier) {
                $q->where("{$pembelian}.no_faktur", 'like', "%{$cari}%")
                    ->orWhere("{$supplier}.nama_supplier", 'like', "%{$cari}%");
            });
        }

        $halaman = $query
            ->orderByDesc("{$pembelian}.tanggal")
            ->orderByDesc("{$pembelian}.id")
            ->paginate((int) $request->query('per_page', 15))
            ->through(fn ($baris) => [
                'id'            => $baris->id,
                'supplier_id'   => $baris->supplier_id,
                'dicatat_oleh'  => $baris->dicatat_oleh,
                'no_faktur'     => $baris->no_faktur,
                'tanggal'       => Carbon::parse($baris->tanggal)->toDateString(),
                'catatan'       => $baris->catatan,
                'nama_supplier' => $baris->nama_supplier,
                'nama_pencatat' => $baris->nama_pencatat,
                'total'         => (float) $baris->total,
            ]);

        // ---- Ringkasan KPI (seluruh data, tidak terpengaruh pencarian) ----
        $awalBulan  = now()->startOfMonth()->toDateString();
        $akhirBulan = now()->endOfMonth()->toDateString();

        $jumlahBulanIni = PembelianObat::query()
            ->whereBetween('tanggal', [$awalBulan, $akhirBulan])
            ->count();

        $totalNilai = (float) DetailPembelianObat::query()
            ->selectRaw('COALESCE(SUM(jumlah * harga_beli), 0) as nilai')
            ->first()
            ?->nilai;

        // Faktur dengan total terbesar.
        $tertinggi = DetailPembelianObat::query()
            ->selectRaw('pembelian_id, SUM(jumlah * harga_beli) as total')
            ->groupBy('pembelian_id')
            ->orderByDesc('total')
            ->first();

        return response()->json(array_merge($halaman->toArray(), [
            'status'    => true,
            'ringkasan' => [
                'jumlah_bulan_ini' => $jumlahBulanIni,
                'total_nilai'      => $totalNilai,
                'nilai_tertinggi'  => $tertinggi ? (float) $tertinggi->total : null,
            ],
        ]));
    }

    /**
     * GET /admin/pembelian-obat/{pembelian_obat}
     * Satu faktur beserta daftar obat yang dibeli.
     */
    public function show(string $pembelian_obat): JsonResponse
    {
        $tidakDitemukan = response()->json([
            'status'  => false,
            'message' => 'Data pembelian obat tidak ditemukan.',
        ], 404);

        // Id bukan angka -> pasti tidak ada.
        if (! ctype_digit($pembelian_obat)) {
            return $tidakDitemukan;
        }

        $pembelian = (new PembelianObat)->getTable();
        $detail    = (new DetailPembelianObat)->getTable();
        $supplier  = (new Supplier)->getTable();
        $pengguna  = (new Pengguna)->getTable();
        $obat      = (new Obat)->getTable();

        $totalPerFaktur = DetailPembelianObat::query()
            ->selectRaw("COALESCE(SUM({$detail}.jumlah * {$detail}.harga_beli), 0)")
            ->whereColumn("{$detail}.pembelian_id", "{$pembelian}.id");

        $header = PembelianObat::query()
            ->join($supplier, "{$supplier}.id", '=', "{$pembelian}.supplier_id")
            ->join($pengguna, "{$pengguna}.id", '=', "{$pembelian}.dicatat_oleh")
            ->select([
                "{$pembelian}.id",
                "{$pembelian}.supplier_id",
                "{$pembelian}.dicatat_oleh",
                "{$pembelian}.no_faktur",
                "{$pembelian}.tanggal",
                "{$pembelian}.catatan",
                "{$supplier}.nama_supplier",
                "{$supplier}.no_hp as no_hp_supplier",
                "{$supplier}.alamat as alamat_supplier",
                "{$pengguna}.nama as nama_pencatat",
            ])
            ->selectSub($totalPerFaktur, 'total')
            ->where("{$pembelian}.id", $pembelian_obat)
            ->first();

        if ($header === null) {
            return $tidakDitemukan;
        }

        $baris = DetailPembelianObat::query()
            ->join($obat, "{$obat}.id", '=', "{$detail}.obat_id")
            ->where("{$detail}.pembelian_id", $header->id)
            ->select([
                "{$detail}.pembelian_id",
                "{$detail}.obat_id",
                "{$obat}.nama_obat",
                "{$detail}.jumlah",
                "{$detail}.harga_beli",
            ])
            ->orderBy("{$obat}.nama_obat")
            ->get()
            ->map(fn ($b) => [
                'pembelian_id' => $b->pembelian_id,
                'obat_id'      => $b->obat_id,
                'nama_obat'    => $b->nama_obat,
                'jumlah'       => (int) $b->jumlah,
                'harga_beli'   => (float) $b->harga_beli,
            ])
            ->values();

        return response()->json([
            'status' => true,
            'data'   => [
                'id'              => $header->id,
                'supplier_id'     => $header->supplier_id,
                'dicatat_oleh'    => $header->dicatat_oleh,
                'no_faktur'       => $header->no_faktur,
                'tanggal'         => Carbon::parse($header->tanggal)->toDateString(),
                'catatan'         => $header->catatan,
                'nama_supplier'   => $header->nama_supplier,
                'no_hp_supplier'  => $header->no_hp_supplier,
                'alamat_supplier' => $header->alamat_supplier,
                'nama_pencatat'   => $header->nama_pencatat,
                'total'           => (float) $header->total,
                'detail'          => $baris,
            ],
        ]);
    }
}
