<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\JenisImunisasi;
use App\Models\Kunjungan;
use App\Models\KunjunganLayanan;
use App\Models\Layanan;
use App\Models\MetodeKb;
use App\Models\Obat;
use App\Models\Pasien;
use App\Models\PelayananKb;
use App\Models\PemberianImunisasi;
use App\Models\Pemeriksaan;
use App\Models\ResepObat;
use App\Models\Transaksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Kasir - Tagihan (peran staf). Read-only.
 *
 *   GET /api/staf/tagihan               index  (?page=&per_page=&cari=)
 *   GET /api/staf/tagihan/{kunjungan}   show   (id = kunjungan.id)
 *
 * Tagihan BUKAN tabel. Tagihan = kunjungan yang sudah selesai diperiksa tetapi
 * belum punya transaksi. Rincian biayanya dikumpulkan dari empat sumber
 * (sama dengan jenis_item pada detail_transaksi):
 *
 *   layanan   : kunjungan_layanan  (harga disalin saat layanan ditambahkan)
 *   obat      : resep_obat         (lewat pemeriksaan; jumlah x harga_satuan)
 *   imunisasi : pemberian_imunisasi (lewat pemeriksaan; harga)
 *   kb        : pelayanan_kb        (lewat pemeriksaan; harga)
 *
 * Hanya memakai model yang sudah ada (tanpa mengubahnya). Nama tabel diambil
 * dari model (getTable), sehingga controller tidak bergantung pada nama relasi.
 *
 * Aturan:
 *  - index : kunjungan status 'selesai' TANPA baris transaksi sama sekali.
 *            (transaksi.kunjungan_id UNIQUE: kunjungan dengan transaksi batal
 *            tidak bisa ditagih ulang, jadi tidak muncul di daftar.)
 *  - show  : kunjungan status 'selesai' yang belum punya transaksi ATAU
 *            transaksinya 'lunas'. Bila sudah lunas, rincian & total diambil
 *            dari detail_transaksi / transaksi (salinan saat pembayaran) dan
 *            transaksi_id terisi. Selain itu -> 404.
 */
class TagihanController extends Controller
{
    private const STATUS_SIAP_BAYAR = 'selesai';
    private const PER_HALAMAN_BAWAAN = 15;
    private const PER_HALAMAN_MAKS = 100;

    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'cari'     => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::PER_HALAMAN_MAKS],
        ]);

        $tK = $this->tabel(Kunjungan::class);
        $tP = $this->tabel(Pasien::class);
        $tT = $this->tabel(Transaksi::class);

        $query = Kunjungan::query()
            ->toBase()
            ->join($tP, "{$tP}.id", '=', "{$tK}.pasien_id")
            ->where("{$tK}.status", self::STATUS_SIAP_BAYAR)
            ->whereNotExists(function ($q) use ($tT, $tK) {
                $q->selectRaw('1')
                    ->from($tT)
                    ->whereColumn("{$tT}.kunjungan_id", "{$tK}.id");
            })
            ->select([
                "{$tK}.id",
                "{$tK}.no_antrian",
                "{$tK}.tanggal",
                "{$tP}.nama as nama_pasien",
            ])
            ->orderBy("{$tK}.tanggal")
            ->orderBy("{$tK}.no_antrian");

        // Pencarian: nama pasien (mengandung) atau nomor antrian (persis).
        $cari = trim((string) $request->query('cari', ''));
        if ($cari !== '') {
            $like = '%' . addcslashes($cari, '\\%_') . '%';
            $query->where(function ($q) use ($tP, $tK, $like, $cari) {
                $q->where("{$tP}.nama", 'like', $like);
                if (ctype_digit($cari)) {
                    $q->orWhere("{$tK}.no_antrian", (int) $cari);
                }
            });
        }

        $perHalaman = (int) $request->query('per_page', self::PER_HALAMAN_BAWAAN);
        $halaman = $query->paginate($perHalaman);

        // Rincian untuk seluruh kunjungan di halaman ini (4 query, bukan 4 x N).
        $ids = collect($halaman->items())->pluck('id')->all();
        $rincianPerKunjungan = $this->rincianBelumBayar($ids);

        $halaman->through(function ($baris) use ($rincianPerKunjungan) {
            /** @var Collection $rincian */
            $rincian = $rincianPerKunjungan->get($baris->id, collect());

            return [
                'id'          => $baris->id,
                'no_antrian'  => $baris->no_antrian,
                'nama_pasien' => $baris->nama_pasien,
                'tanggal'     => $baris->tanggal,
                'jumlah_item' => $rincian->count(),
                'total'       => $rincian->sum('subtotal'),
            ];
        });

        // Format paginate Laravel (data + current_page/last_page/per_page/total)
        // dibaca langsung oleh ApiPage.fromJson di Flutter.
        return response()->json($halaman);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show(Kunjungan $kunjungan): JsonResponse
    {
        $id = $kunjungan->getKey();

        if ($kunjungan->status !== self::STATUS_SIAP_BAYAR) {
            return $this->tidakDitemukan();
        }

        $transaksi = Transaksi::query()
            ->where('kunjungan_id', $id)
            ->first();

        // Transaksi batal -> bukan tagihan lagi.
        if ($transaksi !== null && $transaksi->status !== 'lunas') {
            return $this->tidakDitemukan();
        }

        $namaPasien = Pasien::query()
            ->whereKey($kunjungan->pasien_id)
            ->value('nama');

        if ($transaksi !== null) {
            // Sudah dibayar: pakai salinan saat pembayaran.
            $rincian = DetailTransaksi::query()
                ->where('transaksi_id', $transaksi->getKey())
                ->orderBy('id')
                ->get(['jenis_item', 'nama_item', 'jumlah', 'harga_satuan', 'subtotal'])
                ->map(fn ($d) => [
                    'jenis_item'   => $d->jenis_item,
                    'nama_item'    => $d->nama_item,
                    'jumlah'       => (int) $d->jumlah,
                    'harga_satuan' => (float) $d->harga_satuan,
                    'subtotal'     => (float) $d->subtotal,
                ])
                ->values();

            $total = (float) $transaksi->total;
            $transaksiId = $transaksi->getKey();
        } else {
            $rincian = $this->rincianBelumBayar([$id])->get($id, collect())->values();
            $total = (float) $rincian->sum('subtotal');
            $transaksiId = null;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data tagihan berhasil diambil.',
            'data'    => [
                'id'           => $id,
                'no_antrian'   => $kunjungan->no_antrian,
                'nama_pasien'  => $namaPasien,
                'tanggal'      => $kunjungan->getRawOriginal('tanggal'),
                'status'       => $kunjungan->status,
                'total'        => $total,
                'transaksi_id' => $transaksiId,
                'rincian'      => $rincian,
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // RINCIAN TAGIHAN (belum dibayar)
    // -------------------------------------------------------------------------

    /**
     * Mengumpulkan rincian biaya untuk beberapa kunjungan sekaligus.
     * Hasil: Collection dikelompokkan per kunjungan_id; tiap isi:
     *   [jenis_item, nama_item, jumlah, harga_satuan, subtotal]
     *
     * @param  array<int, int|string>  $kunjunganIds
     */
    private function rincianBelumBayar(array $kunjunganIds): Collection
    {
        if (empty($kunjunganIds)) {
            return collect();
        }

        $tKL = $this->tabel(KunjunganLayanan::class);
        $tL  = $this->tabel(Layanan::class);
        $tPm = $this->tabel(Pemeriksaan::class);
        $tR  = $this->tabel(ResepObat::class);
        $tO  = $this->tabel(Obat::class);
        $tPI = $this->tabel(PemberianImunisasi::class);
        $tJI = $this->tabel(JenisImunisasi::class);
        $tKB = $this->tabel(PelayananKb::class);
        $tMK = $this->tabel(MetodeKb::class);

        $semua = collect();

        // ---- Layanan
        $layanan = KunjunganLayanan::query()->toBase()
            ->join($tL, "{$tL}.id", '=', "{$tKL}.layanan_id")
            ->whereIn("{$tKL}.kunjungan_id", $kunjunganIds)
            ->orderBy("{$tKL}.id")
            ->get([
                "{$tKL}.kunjungan_id",
                "{$tL}.nama_layanan as nama",
                "{$tKL}.harga as harga",
            ]);
        foreach ($layanan as $r) {
            $semua->push($this->baris($r->kunjungan_id, 'layanan', $r->nama, 1, $r->harga));
        }

        // ---- Obat (resep)
        $obat = ResepObat::query()->toBase()
            ->join($tPm, "{$tPm}.id", '=', "{$tR}.pemeriksaan_id")
            ->join($tO, "{$tO}.id", '=', "{$tR}.obat_id")
            ->whereIn("{$tPm}.kunjungan_id", $kunjunganIds)
            ->orderBy("{$tR}.id")
            ->get([
                "{$tPm}.kunjungan_id",
                "{$tO}.nama_obat as nama",
                "{$tR}.jumlah as jumlah",
                "{$tR}.harga_satuan as harga",
            ]);
        foreach ($obat as $r) {
            $semua->push($this->baris($r->kunjungan_id, 'obat', $r->nama, $r->jumlah, $r->harga));
        }

        // ---- Imunisasi
        $imunisasi = PemberianImunisasi::query()->toBase()
            ->join($tPm, "{$tPm}.id", '=', "{$tPI}.pemeriksaan_id")
            ->join($tJI, "{$tJI}.id", '=', "{$tPI}.jenis_imunisasi_id")
            ->whereIn("{$tPm}.kunjungan_id", $kunjunganIds)
            ->orderBy("{$tPI}.id")
            ->get([
                "{$tPm}.kunjungan_id",
                "{$tJI}.nama_imunisasi as nama",
                "{$tPI}.dosis_ke as dosis_ke",
                "{$tPI}.harga as harga",
            ]);
        foreach ($imunisasi as $r) {
            $semua->push($this->baris(
                $r->kunjungan_id,
                'imunisasi',
                "{$r->nama} (dosis ke-{$r->dosis_ke})",
                1,
                $r->harga
            ));
        }

        // ---- KB
        $kb = PelayananKb::query()->toBase()
            ->join($tPm, "{$tPm}.id", '=', "{$tKB}.pemeriksaan_id")
            ->join($tMK, "{$tMK}.id", '=', "{$tKB}.metode_kb_id")
            ->whereIn("{$tPm}.kunjungan_id", $kunjunganIds)
            ->orderBy("{$tKB}.id")
            ->get([
                "{$tPm}.kunjungan_id",
                "{$tMK}.nama_metode as nama",
                "{$tKB}.harga as harga",
            ]);
        foreach ($kb as $r) {
            $semua->push($this->baris($r->kunjungan_id, 'kb', $r->nama, 1, $r->harga));
        }

        return $semua->groupBy('kunjungan_id')->map(
            fn (Collection $baris) => $baris->map(function (array $b) {
                unset($b['kunjungan_id']);
                return $b;
            })
        );
    }

    // -------------------------------------------------------------------------
    // FUNGSI BANTU
    // -------------------------------------------------------------------------

    private function baris($kunjunganId, string $jenis, string $nama, $jumlah, $harga): array
    {
        $jumlah = (int) $jumlah;
        $harga = (float) $harga;

        return [
            'kunjungan_id' => (int) $kunjunganId,
            'jenis_item'   => $jenis,
            'nama_item'    => $nama,
            'jumlah'       => $jumlah,
            'harga_satuan' => $harga,
            'subtotal'     => $jumlah * $harga,
        ];
    }

    /** Nama tabel dari kelas model (tanpa menebak nama tabel). */
    private function tabel(string $modelClass): string
    {
        return (new $modelClass())->getTable();
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Tagihan tidak ditemukan. Mungkin sudah dibatalkan atau belum selesai diperiksa.',
        ], 404);
    }
}