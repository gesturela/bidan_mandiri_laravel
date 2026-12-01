<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Katalog laporan untuk menu owner (6 grup, bukan 34 menu datar).
 *
 *   GET /api/owner/laporan
 *
 * Katalog hanyalah daftar menu/navigasi, bukan data dari tabel mana pun,
 * jadi controller ini tidak memakai Model dan tidak mengakses database.
 * Tiap 'path' adalah endpoint laporan yang terdaftar di routes/api.php
 * (relatif terhadap /api), dan sama dengan path halaman Flutter owner.
 *
 * Bentuk respons:
 *   {
 *     "status": true,
 *     "message": "Katalog laporan berhasil dimuat.",
 *     "data": [
 *       {
 *         "kunci": "keuangan",
 *         "judul": "Keuangan",
 *         "deskripsi": "...",
 *         "item": [ { "judul": "...", "deskripsi": "...", "path": "/owner/laporan/..." } ]
 *       }
 *     ]
 *   }
 */
class LaporanKatalogController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'status'  => true,
            'message' => 'Katalog laporan berhasil dimuat.',
            'data'    => $this->katalog(),
        ]);
    }

    /**
     * Daftar grup laporan. Urutan = urutan tampil di menu.
     */
    private function katalog(): array
    {
        return [
            $this->grup('keuangan', 'Keuangan', 'Pendapatan, pengeluaran, dan laba rugi klinik.', [
                $this->laporan('Pendapatan Harian', 'Total pemasukan per hari.', 'keuangan/pendapatan-harian'),
                $this->laporan('Pendapatan Bulanan', 'Total pemasukan per bulan.', 'keuangan/pendapatan-bulanan'),
                $this->laporan('Pendapatan Tahunan', 'Total pemasukan per tahun.', 'keuangan/pendapatan-tahunan'),
                $this->laporan('Per Layanan', 'Pendapatan dari tiap jenis layanan.', 'keuangan/per-layanan'),
                $this->laporan('Per Obat', 'Pendapatan dari penjualan obat.', 'keuangan/per-obat'),
                $this->laporan('Per Metode Bayar', 'Tunai, transfer, dan QRIS.', 'keuangan/per-metode-bayar'),
                $this->laporan('Per Kasir', 'Pendapatan menurut petugas kasir.', 'keuangan/per-kasir'),
                $this->laporan('Daftar Transaksi', 'Seluruh transaksi yang tercatat.', 'keuangan/transaksi'),
                $this->laporan('Transaksi Batal', 'Transaksi yang dibatalkan.', 'keuangan/transaksi-batal'),
                $this->laporan('Pengeluaran Pembelian', 'Biaya pembelian obat dari supplier.', 'keuangan/pengeluaran-pembelian'),
                $this->laporan('Laba Rugi', 'Selisih pendapatan dan pengeluaran.', 'keuangan/laba-rugi'),
            ]),

            $this->grup('kunjungan', 'Kunjungan', 'Jumlah, jam sibuk, dan waktu tunggu pasien.', [
                $this->laporan('Kunjungan Harian', 'Jumlah kunjungan per hari.', 'kunjungan/harian'),
                $this->laporan('Kunjungan Bulanan', 'Jumlah kunjungan per bulan.', 'kunjungan/bulanan'),
                $this->laporan('Per Layanan', 'Kunjungan menurut jenis layanan.', 'kunjungan/per-layanan'),
                $this->laporan('Per Status', 'Menunggu, diperiksa, selesai, batal.', 'kunjungan/per-status'),
                $this->laporan('Jam Sibuk', 'Jam dengan kunjungan terbanyak.', 'kunjungan/jam-sibuk'),
                $this->laporan('Waktu Tunggu', 'Rata-rata lama pasien menunggu.', 'kunjungan/waktu-tunggu'),
            ]),

            $this->grup('pasien', 'Pasien', 'Pasien baru, kunjungan ulang, dan demografi.', [
                $this->laporan('Pasien Baru', 'Pasien yang baru terdaftar.', 'pasien/baru'),
                $this->laporan('Kunjungan Ulang', 'Pasien yang kembali berkunjung.', 'pasien/kunjungan-ulang'),
                $this->laporan('Demografi Pasien', 'Sebaran usia dan wilayah pasien.', 'pasien/demografi'),
            ]),

            $this->grup('klinis', 'Klinis', 'Imunisasi, KB, kehamilan, dan diagnosa.', [
                $this->laporan('Imunisasi', 'Pemberian imunisasi per jenis.', 'klinis/imunisasi'),
                $this->laporan('Pelayanan KB', 'Pemakaian metode KB.', 'klinis/kb'),
                $this->laporan('Kehamilan', 'Kehamilan berjalan dan selesai.', 'klinis/kehamilan'),
                $this->laporan('Diagnosa Terbanyak', 'Diagnosa yang paling sering muncul.', 'klinis/diagnosa-terbanyak'),
                $this->laporan('Jadwal Kontrol', 'Pasien yang dijadwalkan kontrol.', 'klinis/jadwal-kontrol'),
            ]),

            $this->grup('kinerja', 'Kinerja', 'Capaian kerja bidan dan staf.', [
                $this->laporan('Kinerja Bidan', 'Jumlah pemeriksaan per bidan.', 'kinerja/bidan'),
                $this->laporan('Kinerja Staf', 'Pendaftaran dan transaksi per staf.', 'kinerja/staf'),
            ]),

            $this->grup('obat', 'Obat & Stok', 'Stok, obat terlaris, pembelian, dan penyesuaian.', [
                $this->laporan('Stok Obat', 'Stok terkini seluruh obat.', 'obat/stok'),
                $this->laporan('Stok Menipis', 'Obat yang hampir habis.', 'obat/stok-menipis'),
                $this->laporan('Obat Terlaris', 'Obat dengan penjualan tertinggi.', 'obat/terlaris'),
                $this->laporan('Pembelian Obat', 'Riwayat pembelian dari supplier.', 'obat/pembelian'),
                $this->laporan('Per Supplier', 'Pembelian dikelompokkan per supplier.', 'obat/per-supplier'),
                $this->laporan('Penyesuaian Stok', 'Log koreksi stok (rusak, kedaluwarsa).', 'obat/penyesuaian-stok'),
            ]),
        ];
    }

    private function grup(string $kunci, string $judul, string $deskripsi, array $item): array
    {
        return [
            'kunci'     => $kunci,
            'judul'     => $judul,
            'deskripsi' => $deskripsi,
            'item'      => $item,
        ];
    }

    private function laporan(string $judul, string $deskripsi, string $segmen): array
    {
        return [
            'judul'     => $judul,
            'deskripsi' => $deskripsi,
            'path'      => '/owner/laporan/' . $segmen,
        ];
    }
}
