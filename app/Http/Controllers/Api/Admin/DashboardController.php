<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Kehamilan;
use App\Models\Kunjungan;
use App\Models\Obat;
use App\Models\Pasien;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;

/**
 * Dashboard Admin  ->  GET /api/admin/dashboard   (read-only)
 *
 * Hanya memakai model yang sudah ada (tanpa menambah method apa pun di model).
 * Tabel tanpa relasi di model digabung lewat join pada query model.
 *
 * Bentuk respons (dibaca Flutter: services/admin/dashboard_service.dart):
 * {
 *   "status": true,
 *   "message": "Data dashboard berhasil diambil.",
 *   "data": {
 *     "ringkasan": { total_pasien, pengguna_aktif, obat_stok_menipis,
 *                    kunjungan_hari_ini, antrian_aktif, pasien_baru_bulan_ini,
 *                    kehamilan_aktif, pendapatan_hari_ini },
 *     "grafik":    { label_hari[], kunjungan_harian[], pendapatan_harian[],
 *                    metode_bayar[{label,jumlah}], status_kunjungan[{label,jumlah}] },
 *     "kunjungan_terbaru": [ {id, no_antrian, nama_pasien, status, tanggal} ],
 *     "stok_menipis":      [ {id, nama_obat, stok} ]
 *   }
 * }
 */
class DashboardController extends Controller
{
    /** Obat dianggap menipis bila stok <= angka ini. */
    private const BATAS_STOK_MENIPIS = 10;

    /** Jumlah hari pada grafik harian (termasuk hari ini). */
    private const JUMLAH_HARI_GRAFIK = 7;

    /** Jumlah baris pada daftar "terbaru" / "stok menipis". */
    private const JUMLAH_BARIS_DAFTAR = 5;

    public function index(): JsonResponse
    {
        $hariIni = Carbon::today();

        return response()->json([
            'status'  => true,
            'message' => 'Data dashboard berhasil diambil.',
            'data'    => [
                'ringkasan'         => $this->ringkasan($hariIni),
                'grafik'            => $this->grafik($hariIni),
                'kunjungan_terbaru' => $this->kunjunganTerbaru(),
                'stok_menipis'      => $this->stokMenipis(),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // KARTU KPI
    // -------------------------------------------------------------------------

    private function ringkasan(Carbon $hariIni): array
    {
        $tanggal   = $hariIni->toDateString();
        $awalBulan = $hariIni->copy()->startOfMonth()->toDateString();

        // Pasien belum punya kolom tanggal daftar, jadi "pasien baru" dihitung
        // dari pasien yang KUNJUNGAN PERTAMANYA terjadi bulan ini.
        $pasienBaru = Kunjungan::query()
            ->select('pasien_id')
            ->groupBy('pasien_id')
            ->havingRaw('MIN(tanggal) >= ?', [$awalBulan])
            ->get()
            ->count();

        $pendapatan = Transaksi::query()
            ->where('status', 'lunas')
            ->whereBetween('waktu_bayar', [
                $hariIni->copy()->startOfDay()->toDateTimeString(),
                $hariIni->copy()->endOfDay()->toDateTimeString(),
            ])
            ->sum('total');

        return [
            'total_pasien'          => Pasien::query()->count(),
            'pengguna_aktif'        => Pengguna::query()->where('aktif', 1)->count(),
            'obat_stok_menipis'     => $this->queryStokMenipis()->count(),
            'kunjungan_hari_ini'    => Kunjungan::query()
                ->where('tanggal', $tanggal)
                ->where('status', '<>', 'batal')
                ->count(),
            'antrian_aktif'         => Kunjungan::query()
                ->where('tanggal', $tanggal)
                ->whereIn('status', ['menunggu', 'dipanggil', 'diperiksa'])
                ->count(),
            'pasien_baru_bulan_ini' => $pasienBaru,
            'kehamilan_aktif'       => Kehamilan::query()->whereNull('tanggal_berakhir')->count(),
            'pendapatan_hari_ini'   => (float) $pendapatan,
        ];
    }

    // -------------------------------------------------------------------------
    // GRAFIK
    // -------------------------------------------------------------------------

    private function grafik(Carbon $hariIni): array
    {
        $mulai     = $hariIni->copy()->subDays(self::JUMLAH_HARI_GRAFIK - 1);
        $awalBulan = $hariIni->copy()->startOfMonth();

        // ---- Kunjungan per hari (tidak termasuk yang batal)
        $kunjunganPerHari = Kunjungan::query()
            ->where('status', '<>', 'batal')
            ->whereBetween('tanggal', [$mulai->toDateString(), $hariIni->toDateString()])
            ->selectRaw("DATE_FORMAT(tanggal, '%Y-%m-%d') as hari, COUNT(*) as jumlah")
            ->groupBy('hari')
            ->pluck('jumlah', 'hari');

        // ---- Pendapatan per hari (hanya transaksi lunas)
        $pendapatanPerHari = Transaksi::query()
            ->where('status', 'lunas')
            ->whereBetween('waktu_bayar', [
                $mulai->copy()->startOfDay()->toDateTimeString(),
                $hariIni->copy()->endOfDay()->toDateTimeString(),
            ])
            ->selectRaw("DATE_FORMAT(waktu_bayar, '%Y-%m-%d') as hari, SUM(total) as jumlah")
            ->groupBy('hari')
            ->pluck('jumlah', 'hari');

        // Hari tanpa data tetap ditampilkan dengan nilai 0.
        $labelHari  = [];
        $kunjungan  = [];
        $pendapatan = [];
        for ($i = 0; $i < self::JUMLAH_HARI_GRAFIK; $i++) {
            $hari         = $mulai->copy()->addDays($i)->toDateString();
            $labelHari[]  = $hari;
            $kunjungan[]  = (int) ($kunjunganPerHari[$hari] ?? 0);
            $pendapatan[] = (float) ($pendapatanPerHari[$hari] ?? 0);
        }

        // ---- Metode pembayaran (bulan ini, transaksi lunas)
        $metodeBayar = Transaksi::query()
            ->where('status', 'lunas')
            ->whereBetween('waktu_bayar', [
                $awalBulan->copy()->startOfDay()->toDateTimeString(),
                $hariIni->copy()->endOfDay()->toDateTimeString(),
            ])
            ->selectRaw('metode_bayar as label, COUNT(*) as jumlah')
            ->groupBy('metode_bayar')
            ->get();

        // ---- Status kunjungan (bulan ini)
        $statusKunjungan = Kunjungan::query()
            ->whereBetween('tanggal', [$awalBulan->toDateString(), $hariIni->toDateString()])
            ->selectRaw('status as label, COUNT(*) as jumlah')
            ->groupBy('status')
            ->get();

        return [
            'label_hari'        => $labelHari,
            'kunjungan_harian'  => $kunjungan,
            'pendapatan_harian' => $pendapatan,
            'metode_bayar'      => $this->keProporsi($metodeBayar),
            'status_kunjungan'  => $this->keProporsi($statusKunjungan),
        ];
    }

    /** Mengubah hasil (label, jumlah) menjadi array sederhana untuk JSON. */
    private function keProporsi($hasil): array
    {
        $daftar = [];
        foreach ($hasil as $baris) {
            $daftar[] = [
                'label'  => (string) $baris->getAttribute('label'),
                'jumlah' => (int) $baris->getAttribute('jumlah'),
            ];
        }
        return $daftar;
    }

    // -------------------------------------------------------------------------
    // DAFTAR
    // -------------------------------------------------------------------------

    private function kunjunganTerbaru(): array
    {
        $hasil = Kunjungan::query()
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->select('kunjungan.id', 'kunjungan.no_antrian', 'kunjungan.status', 'pasien.nama as nama_pasien')
            ->selectRaw("DATE_FORMAT(kunjungan.tanggal, '%Y-%m-%d') as tanggal_teks")
            ->orderByDesc('kunjungan.tanggal')
            ->orderByDesc('kunjungan.id')
            ->limit(self::JUMLAH_BARIS_DAFTAR)
            ->get();

        $daftar = [];
        foreach ($hasil as $k) {
            $daftar[] = [
                'id'          => $k->getAttribute('id'),
                'no_antrian'  => (int) $k->getAttribute('no_antrian'),
                'nama_pasien' => $k->getAttribute('nama_pasien'),
                'status'      => (string) $k->getAttribute('status'),
                'tanggal'     => $k->getAttribute('tanggal_teks'),
            ];
        }
        return $daftar;
    }

    private function stokMenipis(): array
    {
        $hasil = $this->queryStokMenipis()
            ->select('obat.id', 'obat.nama_obat')
            ->selectRaw($this->rumusStok() . ' as stok')
            ->orderBy('stok')
            ->orderBy('obat.nama_obat')
            ->limit(self::JUMLAH_BARIS_DAFTAR)
            ->get();

        $daftar = [];
        foreach ($hasil as $o) {
            $daftar[] = [
                'id'        => $o->getAttribute('id'),
                'nama_obat' => $o->getAttribute('nama_obat'),
                'stok'      => (int) $o->getAttribute('stok'),
            ];
        }
        return $daftar;
    }

    // -------------------------------------------------------------------------
    // STOK OBAT
    // -------------------------------------------------------------------------

    /** Query obat yang stoknya <= batas. Dipakai untuk hitungan KPI dan daftar. */
    private function queryStokMenipis()
    {
        return Obat::query()->whereRaw($this->rumusStok() . ' <= ?', [self::BATAS_STOK_MENIPIS]);
    }

    /**
     * Tabel obat tidak punya kolom stok, jadi stok dihitung:
     *   pembelian (detail_pembelian_obat)
     * + penyesuaian (penyesuaian_stok, bertanda +/-)
     * - pemakaian resep (resep_obat, kunjungan batal tidak dihitung)
     */
    private function rumusStok(): string
    {
        return "(
            COALESCE((SELECT SUM(dpo.jumlah) FROM detail_pembelian_obat dpo
                       WHERE dpo.obat_id = obat.id), 0)
          + COALESCE((SELECT SUM(ps.jumlah) FROM penyesuaian_stok ps
                       WHERE ps.obat_id = obat.id), 0)
          - COALESCE((SELECT SUM(ro.jumlah) FROM resep_obat ro
                        JOIN pemeriksaan pe ON pe.id = ro.pemeriksaan_id
                        JOIN kunjungan k ON k.id = pe.kunjungan_id
                       WHERE ro.obat_id = obat.id AND k.status <> 'batal'), 0)
        )";
    }
}