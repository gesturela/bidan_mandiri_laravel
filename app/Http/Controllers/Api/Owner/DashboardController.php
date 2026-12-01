<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\DetailPembelianObat;
use App\Models\DetailTransaksi;
use App\Models\Kunjungan;
use App\Models\KunjunganLayanan;
use App\Models\Layanan;
use App\Models\Obat;
use App\Models\Pasien;
use App\Models\PenyesuaianStok;
use App\Models\Transaksi;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/owner/dashboard?periode=7|30   (read-only)
 *
 * Hanya memakai model yang sudah ada (tanpa ubah / tambah model, tanpa relasi
 * baru). Nama kolom mengikuti skema bidan_mandiri.sql.
 *
 * Catatan skema:
 *  - tabel obat TIDAK punya kolom stok. Stok dihitung dari:
 *      pembelian (detail_pembelian_obat) + penyesuaian_stok (bertanda)
 *      - obat terjual (detail_transaksi jenis_item 'obat', transaksi lunas)
 *  - tabel pasien TIDAK punya tanggal daftar. "Pasien baru" = pasien yang
 *    kunjungan pertamanya (selain batal) jatuh di bulan berjalan.
 */
class DashboardController extends Controller
{
    // =========================================================================
    // PETA KOLOM  (sesuaikan dengan tabel sebenarnya)
    // =========================================================================

    // transaksi
    private const TRX_WAKTU_BAYAR  = 'waktu_bayar';   // datetime
    private const TRX_STATUS       = 'status';        // lunas / batal
    private const TRX_TOTAL        = 'total';
    private const TRX_METODE       = 'metode_bayar';  // tunai / transfer / qris
    private const TRX_NO           = 'no_transaksi';
    private const TRX_KUNJUNGAN_ID = 'kunjungan_id';

    // kunjungan
    private const KUN_TANGGAL    = 'tanggal';   // date
    private const KUN_STATUS     = 'status';    // menunggu/dipanggil/diperiksa/selesai/batal
    private const KUN_PASIEN_ID  = 'pasien_id';

    // pasien
    private const PAS_NAMA       = 'nama';

    // layanan
    private const LAY_NAMA       = 'nama_layanan';

    // obat
    private const OBAT_NAMA      = 'nama_obat';
    // Skema belum punya batas minimum per obat: stok <= ambang ini = menipis.
    private const AMBANG_STOK    = 10;

    // nilai status
    private const STATUS_LUNAS   = 'lunas';
    private const STATUS_BATAL   = 'batal';
    private const STATUS_SELESAI = 'selesai';

    // batas daftar
    private const LIMIT_TRANSAKSI = 5;
    private const LIMIT_OBAT      = 5;
    private const LIMIT_LAYANAN   = 6;

    // =========================================================================

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'periode' => ['nullable', 'integer', 'in:7,30'],
        ]);

        $periode = (int) $request->query('periode', 7);

        $hariIni = Carbon::today();
        $kemarin = $hariIni->copy()->subDay();
        $mulai   = $hariIni->copy()->subDays($periode - 1);

        [$trenLabel, $trenPendapatan] = $this->trenPendapatan($mulai, $hariIni);
        [$kunjunganLabel, $kunjunganNilai] = $this->trenKunjungan($mulai, $hariIni);

        $pendapatanHariIni = $this->pendapatanPada($hariIni);
        $pendapatanKemarin = $this->pendapatanPada($kemarin);

        $menipis = $this->obatMenipisSemua();

        $perubahan = $pendapatanKemarin > 0
            ? round((($pendapatanHariIni - $pendapatanKemarin) / $pendapatanKemarin) * 100, 1)
            : null;

        return response()->json([
            'data' => [
                'pendapatan_hari_ini'   => $pendapatanHariIni,
                'perubahan_pendapatan'  => $perubahan,
                'kunjungan_hari_ini'    => $this->kunjunganAktif()
                    ->whereDate(self::KUN_TANGGAL, $hariIni)->count(),
                'kunjungan_selesai'     => Kunjungan::query()
                    ->whereDate(self::KUN_TANGGAL, $hariIni)
                    ->where(self::KUN_STATUS, self::STATUS_SELESAI)->count(),
                'pasien_baru_bulan_ini' => $this->pasienBaruBulanIni($hariIni),
                'jumlah_obat_menipis'   => $menipis->count(),

                'tren_pendapatan' => $this->gabung($trenLabel, $trenPendapatan),
                'tren_kunjungan'  => $this->gabung($kunjunganLabel, $kunjunganNilai),

                'kunjungan_per_layanan' => $this->kunjunganPerLayanan($mulai, $hariIni),
                'metode_bayar'          => $this->metodeBayar($mulai, $hariIni),
                'transaksi_terbaru'     => $this->transaksiTerbaru(),
                'obat_menipis'          => $menipis->take(self::LIMIT_OBAT)
                    ->map(fn ($o) => [
                        'nama_obat' => $o['nama_obat'],
                        'stok'      => $o['stok'],
                        'satuan'    => '',
                    ])->values()->all(),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Query dasar
    // -------------------------------------------------------------------------

    private function transaksiLunas()
    {
        return Transaksi::query()->where(self::TRX_STATUS, self::STATUS_LUNAS);
    }

    /** Kunjungan yang tidak dibatalkan. */
    private function kunjunganAktif()
    {
        return Kunjungan::query()->where(self::KUN_STATUS, '!=', self::STATUS_BATAL);
    }

    private function pendapatanPada(Carbon $tanggal): float
    {
        return (float) $this->transaksiLunas()
            ->whereBetween(self::TRX_WAKTU_BAYAR, [
                $tanggal->copy()->startOfDay(),
                $tanggal->copy()->endOfDay(),
            ])
            ->sum(self::TRX_TOTAL);
    }

    // -------------------------------------------------------------------------
    // Grafik tren (hari tanpa data diisi 0 supaya grafik tidak bolong)
    // -------------------------------------------------------------------------

    /** @return array{0: string[], 1: float[]} */
    private function trenPendapatan(Carbon $mulai, Carbon $akhir): array
    {
        $kol = self::TRX_WAKTU_BAYAR;

        $perHari = $this->transaksiLunas()
            ->whereBetween($kol, [$mulai->copy()->startOfDay(), $akhir->copy()->endOfDay()])
            ->selectRaw("DATE($kol) as tgl, SUM(" . self::TRX_TOTAL . ") as jumlah")
            ->groupBy('tgl')
            ->pluck('jumlah', 'tgl');

        return $this->isiHari($mulai, $akhir, $perHari);
    }

    /** @return array{0: string[], 1: float[]} */
    private function trenKunjungan(Carbon $mulai, Carbon $akhir): array
    {
        $kol = self::KUN_TANGGAL;

        $perHari = $this->kunjunganAktif()
            ->whereDate($kol, '>=', $mulai)
            ->whereDate($kol, '<=', $akhir)
            ->selectRaw("DATE($kol) as tgl, COUNT(*) as jumlah")
            ->groupBy('tgl')
            ->pluck('jumlah', 'tgl');

        return $this->isiHari($mulai, $akhir, $perHari);
    }

    /** @return array{0: string[], 1: float[]} */
    private function isiHari(Carbon $mulai, Carbon $akhir, $perHari): array
    {
        $label = [];
        $nilai = [];

        foreach (CarbonPeriod::create($mulai, $akhir) as $hari) {
            $label[] = $hari->copy()->locale('id')->translatedFormat('d M');
            $nilai[] = (float) ($perHari[$hari->format('Y-m-d')] ?? 0);
        }

        return [$label, $nilai];
    }

    private function gabung(array $label, array $nilai): array
    {
        $hasil = [];
        foreach ($label as $i => $l) {
            $hasil[] = ['label' => $l, 'nilai' => $nilai[$i]];
        }
        return $hasil;
    }

    // -------------------------------------------------------------------------
    // Pie chart
    // -------------------------------------------------------------------------

    private function kunjunganPerLayanan(Carbon $mulai, Carbon $akhir): array
    {
        $idKunjungan = $this->kunjunganAktif()
            ->whereDate(self::KUN_TANGGAL, '>=', $mulai)
            ->whereDate(self::KUN_TANGGAL, '<=', $akhir)
            ->select('id');

        $baris = KunjunganLayanan::query()
            ->whereIn('kunjungan_id', $idKunjungan)
            ->selectRaw('layanan_id, COUNT(*) as jumlah')
            ->groupBy('layanan_id')
            ->orderByDesc('jumlah')
            ->limit(self::LIMIT_LAYANAN)
            ->get();

        $nama = Layanan::query()
            ->whereIn('id', $baris->pluck('layanan_id'))
            ->pluck(self::LAY_NAMA, 'id');

        return $baris->map(fn ($b) => [
            'label' => (string) ($nama[$b->layanan_id] ?? '-'),
            'nilai' => (int) $b->jumlah,
        ])->values()->all();
    }

    private function metodeBayar(Carbon $mulai, Carbon $akhir): array
    {
        $baris = $this->transaksiLunas()
            ->whereBetween(self::TRX_WAKTU_BAYAR, [
                $mulai->copy()->startOfDay(),
                $akhir->copy()->endOfDay(),
            ])
            ->selectRaw(self::TRX_METODE . ' as metode, COUNT(*) as jumlah')
            ->groupBy(self::TRX_METODE)
            ->orderByDesc('jumlah')
            ->get();

        return $baris->map(fn ($b) => [
            'label' => $this->labelMetode((string) $b->metode),
            'nilai' => (int) $b->jumlah,
        ])->values()->all();
    }

    private function labelMetode(string $metode): string
    {
        return match (strtolower($metode)) {
            'qris'  => 'QRIS',
            default => ucfirst(strtolower($metode)),
        };
    }

    // -------------------------------------------------------------------------
    // Daftar
    // -------------------------------------------------------------------------

    private function transaksiTerbaru(): array
    {
        $transaksi = Transaksi::query()
            ->orderByDesc(self::TRX_WAKTU_BAYAR)
            ->orderByDesc('id')
            ->limit(self::LIMIT_TRANSAKSI)
            ->get();

        // Nama pasien lewat kunjungan -> pasien (tanpa bergantung nama relasi).
        $pasienIdPerKunjungan = Kunjungan::query()
            ->whereIn('id', $transaksi->pluck(self::TRX_KUNJUNGAN_ID))
            ->pluck(self::KUN_PASIEN_ID, 'id');

        $namaPasien = Pasien::query()
            ->whereIn('id', $pasienIdPerKunjungan->values())
            ->pluck(self::PAS_NAMA, 'id');

        return $transaksi->map(function ($t) use ($pasienIdPerKunjungan, $namaPasien) {
            $pasienId = $pasienIdPerKunjungan[$t->{self::TRX_KUNJUNGAN_ID}] ?? null;
            $waktu    = $t->{self::TRX_WAKTU_BAYAR};

            return [
                'no_transaksi' => (string) $t->{self::TRX_NO},
                'nama_pasien'  => (string) ($namaPasien[$pasienId] ?? '-'),
                'metode_bayar' => (string) $t->{self::TRX_METODE},
                'status'       => (string) $t->{self::TRX_STATUS},
                'total'        => (float) $t->{self::TRX_TOTAL},
                'waktu_bayar'  => $waktu ? Carbon::parse($waktu)->format('Y-m-d H:i:s') : null,
            ];
        })->values()->all();
    }

    /** Pasien yang kunjungan pertamanya (selain batal) ada di bulan berjalan. */
    private function pasienBaruBulanIni(Carbon $hariIni): int
    {
        return $this->kunjunganAktif()
            ->select(self::KUN_PASIEN_ID)
            ->groupBy(self::KUN_PASIEN_ID)
            ->havingRaw('MIN(' . self::KUN_TANGGAL . ') >= ?', [
                $hariIni->copy()->startOfMonth()->toDateString(),
            ])
            ->get()
            ->count();
    }

    /**
     * Obat dengan stok <= ambang, urut stok terkecil.
     * Stok = pembelian + penyesuaian - terjual (transaksi lunas).
     *
     * @return \Illuminate\Support\Collection<int, array{nama_obat: string, stok: int}>
     */
    private function obatMenipisSemua()
    {
        $masuk = DetailPembelianObat::query()
            ->selectRaw('obat_id, SUM(jumlah) as total')
            ->groupBy('obat_id')
            ->pluck('total', 'obat_id');

        $penyesuaian = PenyesuaianStok::query()
            ->selectRaw('obat_id, SUM(jumlah) as total')
            ->groupBy('obat_id')
            ->pluck('total', 'obat_id');

        $keluar = DetailTransaksi::query()
            ->where('jenis_item', 'obat')
            ->whereIn('transaksi_id', $this->transaksiLunas()->select('id'))
            ->selectRaw('obat_id, SUM(jumlah) as total')
            ->groupBy('obat_id')
            ->pluck('total', 'obat_id');

        return Obat::query()
            ->get(['id', self::OBAT_NAMA])
            ->map(fn ($o) => [
                'nama_obat' => (string) $o->{self::OBAT_NAMA},
                'stok'      => (int) ($masuk[$o->id] ?? 0)
                             + (int) ($penyesuaian[$o->id] ?? 0)
                             - (int) ($keluar[$o->id] ?? 0),
            ])
            ->filter(fn ($o) => $o['stok'] <= self::AMBANG_STOK)
            ->sortBy('stok')
            ->values();
    }
}