<?php

namespace App\Http\Controllers\Api\Owner\Keuangan;

use App\Http\Controllers\Controller;
use App\Models\DetailPembelianObat;
use App\Models\DetailTransaksi;
use App\Models\PembelianObat;
use App\Models\Transaksi;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Laporan Laba Rugi (Owner, read-only).
 *
 *   GET /api/owner/laporan/keuangan/laba-rugi?dari=yyyy-MM-dd&sampai=yyyy-MM-dd
 *
 * Controller ini hanya MENGAMBIL baris tabel pada periode terpilih.
 * Semua perhitungan (total, laba, rincian per bulan) dilakukan di aplikasi
 * Flutter (LabaRugiViewModel), jadi respons berisi empat array yang kolomnya
 * sama persis dengan tabel database:
 *
 *   data.transaksi              -> tabel transaksi (hanya status 'lunas')
 *   data.detail_transaksi       -> tabel detail_transaksi milik transaksi di atas
 *   data.pembelian_obat         -> tabel pembelian_obat (kolom tanggal dalam periode)
 *   data.detail_pembelian_obat  -> tabel detail_pembelian_obat milik pembelian di atas
 *
 * Tanpa parameter periode, dipakai bulan berjalan.
 */
class LabaRugiController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate([
            'dari'   => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
        ]);

        $dari = isset($input['dari'])
            ? Carbon::createFromFormat('Y-m-d', $input['dari'])->startOfDay()
            : now()->startOfMonth();

        $sampai = isset($input['sampai'])
            ? Carbon::createFromFormat('Y-m-d', $input['sampai'])->endOfDay()
            : now()->endOfMonth();

        // ---- Pendapatan: transaksi lunas (yang batal bukan pendapatan)
        $transaksi = Transaksi::query()
            ->where('status', 'lunas')
            ->whereBetween('waktu_bayar', [$dari, $sampai])
            ->orderBy('waktu_bayar')
            ->get();

        $detailTransaksi = DetailTransaksi::query()
            ->whereIn('transaksi_id', $transaksi->pluck('id'))
            ->get();

        // ---- Pengeluaran: pembelian obat pada periode (kolom tanggal bertipe date)
        $pembelian = PembelianObat::query()
            ->whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])
            ->orderBy('tanggal')
            ->get();

        $detailPembelian = DetailPembelianObat::query()
            ->whereIn('pembelian_id', $pembelian->pluck('id'))
            ->get();

        return response()->json([
            'status'  => true,
            'message' => 'Laporan laba rugi berhasil diambil.',
            'data'    => [
                'transaksi'             => $this->mentah($transaksi),
                'detail_transaksi'      => $this->mentah($detailTransaksi),
                'pembelian_obat'        => $this->mentah($pembelian),
                'detail_pembelian_obat' => $this->mentah($detailPembelian),
            ],
        ]);
    }

    /**
     * Koleksi model -> array nilai asli kolom database (tanpa cast).
     * Dipakai agar tanggal/waktu tidak berubah format atau zona waktu
     * (mis. menjadi ISO "…Z") sehingga pengelompokan per bulan di Flutter tetap tepat.
     */
    private function mentah($koleksi): array
    {
        return $koleksi->map(fn ($model) => $model->getAttributes())->values()->all();
    }
}