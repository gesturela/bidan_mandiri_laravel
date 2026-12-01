<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DetailPembelianObat;
use App\Models\DetailTransaksi;
use App\Models\Obat;
use App\Models\PenyesuaianStok;
use App\Models\Transaksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ObatStokController extends Controller
{
    /**
     * GET /admin/obat-stok
     *
     * stok = total pembelian + penyesuaian (bertanda) - obat terjual (transaksi lunas)
     */
    public function __invoke(Request $request): JsonResponse
    {
        $perHalaman = min(max($request->integer('per_page', 100), 1), 500);
        $tabelObat = (new Obat())->getTable();

        $masuk = DetailPembelianObat::query()
            ->selectRaw('COALESCE(SUM(jumlah), 0)')
            ->whereColumn('obat_id', "{$tabelObat}.id");

        $koreksi = PenyesuaianStok::query()
            ->selectRaw('COALESCE(SUM(jumlah), 0)')
            ->whereColumn('obat_id', "{$tabelObat}.id");

        $keluar = DetailTransaksi::query()
            ->selectRaw('COALESCE(SUM(jumlah), 0)')
            ->where('jenis_item', 'obat')
            ->whereColumn('obat_id', "{$tabelObat}.id")
            ->whereIn(
                'transaksi_id',
                Transaksi::query()->select('id')->where('status', 'lunas')
            );

        $hasil = Obat::query()
            ->select(["{$tabelObat}.id", "{$tabelObat}.nama_obat", "{$tabelObat}.harga_jual"])
            ->addSelect([
                'stok_masuk'   => $masuk,
                'stok_koreksi' => $koreksi,
                'stok_keluar'  => $keluar,
            ])
            ->orderBy("{$tabelObat}.nama_obat")
            ->paginate($perHalaman)
            ->through(fn ($obat) => [
                'id'         => $obat->id,
                'nama_obat'  => $obat->nama_obat,
                'harga_jual' => $obat->harga_jual,
                'stok'       => (int) $obat->stok_masuk
                              + (int) $obat->stok_koreksi
                              - (int) $obat->stok_keluar,
            ]);

        return response()->json($hasil);
    }
}