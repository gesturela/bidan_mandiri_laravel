<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\Kunjungan;
use App\Models\KunjunganLayanan;
use App\Models\PelayananKb;
use App\Models\PemberianImunisasi;
use App\Models\Pemeriksaan;
use App\Models\ResepObat;
use App\Models\Transaksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transaksi (kasir) - peran Staf.
 *
 *   GET  /staf/transaksi        index  (paginate; ?page=&cari=&status=&metode_bayar=)
 *   POST /staf/transaksi        store  (kunjungan_id, metode_bayar, catatan?)
 *   GET  /staf/transaksi/{id}   show   (header + rincian)
 *
 * Tanpa update/destroy: transaksi dibatalkan lewat TransaksiBatalController.
 * detail_transaksi tidak punya route sendiri: dibaca/ditulis bersama header.
 */
class TransaksiController extends Controller
{
    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'cari'         => ['nullable', 'string', 'max:100'],
            'status'       => ['nullable', 'in:lunas,batal'],
            'metode_bayar' => ['nullable', 'in:tunai,transfer,qris'],
            'per_page'     => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->queryHeader();

        if ($request->filled('status')) {
            $query->where('transaksi.status', $request->input('status'));
        }
        if ($request->filled('metode_bayar')) {
            $query->where('transaksi.metode_bayar', $request->input('metode_bayar'));
        }
        if ($request->filled('cari')) {
            $kata = '%' . $request->input('cari') . '%';
            $query->where(function ($q) use ($kata) {
                $q->where('transaksi.no_transaksi', 'like', $kata)
                  ->orWhere('pasien.nama', 'like', $kata);
            });
        }

        $hasil = $query
            ->orderByDesc('transaksi.waktu_bayar')
            ->orderByDesc('transaksi.id')
            ->paginate((int) $request->input('per_page', 15));

        return response()->json($hasil);
    }

    // -------------------------------------------------------------------------
    // STORE
    // -------------------------------------------------------------------------

    /**
     * Catat pembayaran dari sebuah kunjungan (tagihan).
     *
     * Rincian dikumpulkan dari kunjungan_layanan, resep_obat,
     * pemberian_imunisasi, dan pelayanan_kb; nama & harga disalin ke
     * detail_transaksi saat ini juga. total dihitung server.
     *
     * Ditolak: kunjungan belum 'selesai' (422), tidak ada item ditagih (422),
     * kunjungan sudah punya transaksi (409, uq_transaksi_kunjungan).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kunjungan_id' => ['required', 'integer', 'exists:kunjungan,id'],
            'metode_bayar' => ['required', 'in:tunai,transfer,qris'],
            'catatan'      => ['nullable', 'string', 'max:255'],
        ]);

        $transaksiId = DB::transaction(function () use ($data, $request) {
            // Kunci kunjungan agar tidak terbayar dua kali bersamaan.
            $kunjungan = Kunjungan::query()
                ->whereKey($data['kunjungan_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($kunjungan->status !== 'selesai') {
                throw ValidationException::withMessages([
                    'kunjungan_id' => 'Kunjungan belum selesai diperiksa, belum bisa dibayar.',
                ]);
            }

            if (Transaksi::query()->where('kunjungan_id', $kunjungan->id)->exists()) {
                abort(409, 'Kunjungan ini sudah memiliki transaksi.');
            }

            $rincian = $this->kumpulkanRincian((int) $kunjungan->id);
            if (count($rincian) === 0) {
                throw ValidationException::withMessages([
                    'kunjungan_id' => 'Kunjungan ini tidak memiliki item yang bisa ditagih.',
                ]);
            }

            $total = 0;
            foreach ($rincian as $baris) {
                $total += $baris['subtotal'];
            }

            $transaksi = Transaksi::create([
                'no_transaksi' => $this->buatNomor(),
                'kunjungan_id' => $kunjungan->id,
                'dicatat_oleh' => $request->user()->id,
                'metode_bayar' => $data['metode_bayar'],
                'status'       => 'lunas',
                'total'        => $total,
                'waktu_bayar'  => now(),
                'catatan'      => $data['catatan'] ?? null,
            ]);

            foreach ($rincian as $baris) {
                $baris['transaksi_id'] = $transaksi->id;
                DetailTransaksi::create($baris);
            }

            return $transaksi->id;
        });

        return response()->json(['data' => $this->detail((int) $transaksiId)], 201);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->detail((int) $id)]);
    }

    // -------------------------------------------------------------------------
    // FUNGSI BANTU
    // -------------------------------------------------------------------------

    /**
     * Header transaksi + nama pasien, no antrian, tanggal kunjungan & nama kasir.
     * Memakai join (nama tabel sesuai skema) supaya tidak bergantung pada nama relasi.
     */
    private function queryHeader()
    {
        return Transaksi::query()
            ->join('kunjungan', 'kunjungan.id', '=', 'transaksi.kunjungan_id')
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->join('pengguna as kasir', 'kasir.id', '=', 'transaksi.dicatat_oleh')
            ->select([
                'transaksi.*',
                'pasien.nama as nama_pasien',
                'kunjungan.no_antrian',
                'kunjungan.tanggal as tanggal_kunjungan',
                'kasir.nama as nama_kasir',
            ]);
    }

    /** Satu transaksi lengkap (kolom transaksi + nama + rincian). 404 bila tidak ada. */
    private function detail(int $id): array
    {
        $header = $this->queryHeader()
            ->where('transaksi.id', $id)
            ->firstOrFail();

        $rincian = DetailTransaksi::query()
            ->where('transaksi_id', $id)
            ->orderBy('id')
            ->get();

        $data = $header->toArray();
        $data['rincian'] = $rincian->toArray();

        return $data;
    }

    /** Format TRX-YYYYMMDD-0001 (urut per hari); no_transaksi unik di database. */
    private function buatNomor(): string
    {
        $awalan = 'TRX-' . now()->format('Ymd') . '-';

        $terakhir = Transaksi::query()
            ->where('no_transaksi', 'like', $awalan . '%')
            ->orderByDesc('no_transaksi')
            ->lockForUpdate()
            ->value('no_transaksi');

        $urutan = 1;
        if ($terakhir !== null) {
            $urutan = (int) substr($terakhir, strlen($awalan)) + 1;
        }

        return $awalan . str_pad((string) $urutan, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Kumpulkan baris detail_transaksi (tanpa transaksi_id) dari satu kunjungan.
     *
     * @return array<int, array<string, mixed>>
     */
    private function kumpulkanRincian(int $kunjunganId): array
    {
        $hasil = [];

        // Layanan: harga yang disalin saat layanan ditambahkan ke kunjungan.
        $layanan = KunjunganLayanan::query()
            ->join('layanan', 'layanan.id', '=', 'kunjungan_layanan.layanan_id')
            ->where('kunjungan_layanan.kunjungan_id', $kunjunganId)
            ->get([
                'kunjungan_layanan.layanan_id',
                'kunjungan_layanan.harga',
                'layanan.nama_layanan',
            ]);
        foreach ($layanan as $b) {
            $hasil[] = $this->baris('layanan', $b->nama_layanan, 1, (float) $b->harga, [
                'layanan_id' => $b->layanan_id,
            ]);
        }

        // Obat, imunisasi, dan KB menempel ke pemeriksaan.
        $pemeriksaanIds = Pemeriksaan::query()
            ->where('kunjungan_id', $kunjunganId)
            ->pluck('id')
            ->all();

        if (count($pemeriksaanIds) === 0) {
            return $hasil;
        }

        $resep = ResepObat::query()
            ->join('obat', 'obat.id', '=', 'resep_obat.obat_id')
            ->whereIn('resep_obat.pemeriksaan_id', $pemeriksaanIds)
            ->get([
                'resep_obat.obat_id',
                'resep_obat.jumlah',
                'resep_obat.harga_satuan',
                'obat.nama_obat',
            ]);
        foreach ($resep as $b) {
            $hasil[] = $this->baris('obat', $b->nama_obat, (int) $b->jumlah, (float) $b->harga_satuan, [
                'obat_id' => $b->obat_id,
            ]);
        }

        $imunisasi = PemberianImunisasi::query()
            ->join('jenis_imunisasi', 'jenis_imunisasi.id', '=', 'pemberian_imunisasi.jenis_imunisasi_id')
            ->whereIn('pemberian_imunisasi.pemeriksaan_id', $pemeriksaanIds)
            ->get([
                'pemberian_imunisasi.jenis_imunisasi_id',
                'pemberian_imunisasi.dosis_ke',
                'pemberian_imunisasi.harga',
                'jenis_imunisasi.nama_imunisasi',
            ]);
        foreach ($imunisasi as $b) {
            $nama = $b->nama_imunisasi . ' (dosis ke-' . $b->dosis_ke . ')';
            $hasil[] = $this->baris('imunisasi', $nama, 1, (float) $b->harga, [
                'jenis_imunisasi_id' => $b->jenis_imunisasi_id,
            ]);
        }

        $kb = PelayananKb::query()
            ->join('metode_kb', 'metode_kb.id', '=', 'pelayanan_kb.metode_kb_id')
            ->whereIn('pelayanan_kb.pemeriksaan_id', $pemeriksaanIds)
            ->get([
                'pelayanan_kb.metode_kb_id',
                'pelayanan_kb.harga',
                'metode_kb.nama_metode',
            ]);
        foreach ($kb as $b) {
            $hasil[] = $this->baris('kb', 'KB ' . $b->nama_metode, 1, (float) $b->harga, [
                'metode_kb_id' => $b->metode_kb_id,
            ]);
        }

        return $hasil;
    }

    /** Satu baris detail_transaksi; $fk berisi salah satu kolom *_id sesuai jenis item. */
    private function baris(string $jenis, string $nama, int $jumlah, float $harga, array $fk): array
    {
        return array_merge([
            'jenis_item'         => $jenis,
            'layanan_id'         => null,
            'obat_id'            => null,
            'jenis_imunisasi_id' => null,
            'metode_kb_id'       => null,
            'nama_item'          => $nama,
            'jumlah'             => $jumlah,
            'harga_satuan'       => $harga,
            'subtotal'           => $jumlah * $harga,
        ], $fk);
    }
}