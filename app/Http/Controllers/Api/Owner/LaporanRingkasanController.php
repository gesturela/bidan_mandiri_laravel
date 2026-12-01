<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\KunjunganLayanan;
use App\Models\DetailPembelianObat;
use App\Models\Obat;
use App\Models\Transaksi;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan laporan untuk halaman owner.
 *
 *   GET /api/owner/laporan/ringkasan?dari=YYYY-MM-DD&sampai=YYYY-MM-DD
 *
 * Tanpa query, periode = awal bulan ini s/d hari ini. Maksimal 366 hari.
 * Hanya membaca (read-only) lewat model yang sudah ada; tidak ada model baru.
 *
 * Bentuk respons (kunci dibaca langsung oleh view Flutter ringkasan):
 *   {
 *     "status": true,
 *     "message": "Ringkasan laporan berhasil dimuat.",
 *     "data": {
 *       "periode": {"dari": "...", "sampai": "..."},
 *       "pendapatan": 0, "pengeluaran": 0, "laba": 0,
 *       "jumlah_kunjungan": 0, "pasien_baru": 0,
 *       "transaksi_batal": 0, "stok_menipis": 0,
 *       "pendapatan_harian":     [{"label": "01/12", "nilai": 0}],
 *       "kunjungan_per_layanan": [{"label": "...",   "nilai": 0}],
 *       "metode_bayar":          [{"label": "Tunai", "nilai": 0}]
 *     }
 *   }
 */
class LaporanRingkasanController extends Controller
{
    /** Stok <= batas ini dihitung "menipis". */
    private const BATAS_STOK_MENIPIS = 10;

    /** Rentang periode terpanjang (hari). */
    private const MAKS_HARI = 366;

    /** Jumlah layanan teratas pada grafik. */
    private const TOP_LAYANAN = 6;

    public function index(Request $request): JsonResponse
    {
        // ---- Validasi & periode
        $request->validate([
            'dari'   => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $dari   = $request->filled('dari')
            ? Carbon::createFromFormat('Y-m-d', $request->query('dari'))->startOfDay()
            : Carbon::now()->startOfMonth();
        $sampai = $request->filled('sampai')
            ? Carbon::createFromFormat('Y-m-d', $request->query('sampai'))->endOfDay()
            : Carbon::now()->endOfDay();

        if ($sampai->lt($dari)) {
            return $this->gagalValidasi('sampai', 'Tanggal sampai tidak boleh sebelum tanggal dari.');
        }
        if ($dari->diffInDays($sampai) > self::MAKS_HARI) {
            return $this->gagalValidasi('sampai', 'Periode maksimal ' . self::MAKS_HARI . ' hari.');
        }

        $tglDari   = $dari->toDateString();
        $tglSampai = $sampai->toDateString();

        // ---- Angka utama
        $pendapatan  = (float) $this->transaksiLunas($dari, $sampai)->sum('total');
        $pengeluaran = (float) DetailPembelianObat::query()
            ->join('pembelian_obat', 'pembelian_obat.id', '=', 'detail_pembelian_obat.pembelian_id')
            ->whereBetween('pembelian_obat.tanggal', [$tglDari, $tglSampai])
            ->sum(DB::raw('detail_pembelian_obat.jumlah * detail_pembelian_obat.harga_beli'));

        return response()->json([
            'status'  => true,
            'message' => 'Ringkasan laporan berhasil dimuat.',
            'data'    => [
                'periode'          => ['dari' => $tglDari, 'sampai' => $tglSampai],
                'pendapatan'       => $pendapatan,
                'pengeluaran'      => $pengeluaran,
                'laba'             => $pendapatan - $pengeluaran,
                'jumlah_kunjungan' => $this->kunjunganAktif($tglDari, $tglSampai)->count(),
                'pasien_baru'      => $this->hitungPasienBaru($tglDari, $tglSampai),
                'transaksi_batal'  => Transaksi::query()
                    ->where('status', 'batal')
                    ->whereBetween('waktu_bayar', [$dari, $sampai])
                    ->count(),
                'stok_menipis'          => $this->hitungStokMenipis(),
                'pendapatan_harian'     => $this->pendapatanHarian($dari, $sampai),
                'kunjungan_per_layanan' => $this->kunjunganPerLayanan($tglDari, $tglSampai),
                'metode_bayar'          => $this->metodeBayar($dari, $sampai),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // QUERY DASAR
    // -------------------------------------------------------------------------

    /** Transaksi lunas dalam periode. */
    private function transaksiLunas(Carbon $dari, Carbon $sampai)
    {
        return Transaksi::query()
            ->where('status', 'lunas')
            ->whereBetween('waktu_bayar', [$dari, $sampai]);
    }

    /** Kunjungan yang tidak dibatalkan dalam periode. */
    private function kunjunganAktif(string $dari, string $sampai)
    {
        return Kunjungan::query()
            ->where('status', '!=', 'batal')
            ->whereBetween('tanggal', [$dari, $sampai]);
    }

    // -------------------------------------------------------------------------
    // PERHITUNGAN
    // -------------------------------------------------------------------------

    /**
     * Pasien baru = pasien yang kunjungan pertamanya (tidak batal) jatuh
     * dalam periode. (Tabel pasien tidak punya kolom tanggal daftar.)
     */
    private function hitungPasienBaru(string $dari, string $sampai): int
    {
        return Kunjungan::query()
            ->where('status', '!=', 'batal')
            ->select('pasien_id')
            ->groupBy('pasien_id')
            ->havingRaw('MIN(tanggal) BETWEEN ? AND ?', [$dari, $sampai])
            ->get()
            ->count();
    }

    /**
     * Stok terkini per obat = pembelian - terjual (transaksi lunas) + penyesuaian.
     * Obat dengan stok <= BATAS_STOK_MENIPIS dihitung menipis (tidak bergantung periode).
     */
    private function hitungStokMenipis(): int
    {
        $sql = '
            obat.id,
            (
                COALESCE((SELECT SUM(d.jumlah) FROM detail_pembelian_obat d
                          WHERE d.obat_id = obat.id), 0)
              - COALESCE((SELECT SUM(dt.jumlah) FROM detail_transaksi dt
                          JOIN transaksi t ON t.id = dt.transaksi_id
                          WHERE dt.obat_id = obat.id
                            AND dt.jenis_item = ? AND t.status = ?), 0)
              + COALESCE((SELECT SUM(p.jumlah) FROM penyesuaian_stok p
                          WHERE p.obat_id = obat.id), 0)
            ) AS stok
        ';

        return Obat::query()
            ->selectRaw($sql, ['obat', 'lunas'])
            ->get()
            ->filter(fn ($o) => (int) $o->stok <= self::BATAS_STOK_MENIPIS)
            ->count();
    }

    /** Pendapatan per hari; hari tanpa transaksi diisi 0 agar grafik utuh. */
    private function pendapatanHarian(Carbon $dari, Carbon $sampai): array
    {
        $baris = $this->transaksiLunas($dari, $sampai)
            ->selectRaw('DATE(waktu_bayar) AS tgl, SUM(total) AS nilai')
            ->groupBy('tgl')
            ->pluck('nilai', 'tgl');

        $hasil = [];
        for ($t = $dari->copy(); $t->lte($sampai); $t->addDay()) {
            $hasil[] = [
                'label' => $t->format('d/m'),
                'nilai' => (float) ($baris[$t->toDateString()] ?? 0),
            ];
        }
        return $hasil;
    }

    /** Layanan terbanyak pada kunjungan (tidak batal) dalam periode. */
    private function kunjunganPerLayanan(string $dari, string $sampai): array
    {
        return KunjunganLayanan::query()
            ->join('kunjungan', 'kunjungan.id', '=', 'kunjungan_layanan.kunjungan_id')
            ->join('layanan', 'layanan.id', '=', 'kunjungan_layanan.layanan_id')
            ->where('kunjungan.status', '!=', 'batal')
            ->whereBetween('kunjungan.tanggal', [$dari, $sampai])
            ->selectRaw('layanan.nama_layanan AS label, COUNT(*) AS nilai')
            ->groupBy('layanan.id', 'layanan.nama_layanan')
            ->orderByDesc('nilai')
            ->limit(self::TOP_LAYANAN)
            ->get()
            ->map(fn ($r) => ['label' => $r->label, 'nilai' => (int) $r->nilai])
            ->values()
            ->all();
    }

    /** Jumlah transaksi lunas per metode bayar. */
    private function metodeBayar(Carbon $dari, Carbon $sampai): array
    {
        $nama = ['tunai' => 'Tunai', 'transfer' => 'Transfer', 'qris' => 'QRIS'];

        return $this->transaksiLunas($dari, $sampai)
            ->selectRaw('metode_bayar, COUNT(*) AS nilai')
            ->groupBy('metode_bayar')
            ->get()
            ->map(fn ($r) => [
                'label' => $nama[$r->metode_bayar] ?? $r->metode_bayar,
                'nilai' => (int) $r->nilai,
            ])
            ->values()
            ->all();
    }

    // -------------------------------------------------------------------------

    /** 422 dengan format yang sama seperti validasi Laravel (dibaca ApiException). */
    private function gagalValidasi(string $field, string $pesan): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => $pesan,
            'errors'  => [$field => [$pesan]],
        ], 422);
    }
}
