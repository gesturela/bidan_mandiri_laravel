<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\DetailPembelianObat;
use App\Models\DetailTransaksi;
use App\Models\Obat;
use App\Models\PembelianObat;
use App\Models\PenyesuaianStok;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pembelian obat (peran STAF)  ->  /api/staf/pembelian-obat
 *
 *   GET    /pembelian-obat?page=&per_page=&cari=&dari=&sampai=   index
 *   POST   /pembelian-obat                                       store
 *   GET    /pembelian-obat/{pembelian_obat}                      show
 *   PUT    /pembelian-obat/{pembelian_obat}                      update
 *   DELETE /pembelian-obat/{pembelian_obat}                      destroy
 *
 * MODEL
 * Hanya memakai model yang sudah ada (PembelianObat, DetailPembelianObat,
 * Obat, PenyesuaianStok, DetailTransaksi). Tidak ada model baru dan tidak ada
 * model yang diubah. Semua kueri lewat query builder milik model
 * (`Model::query()->toBase()`), sehingga tidak bergantung pada $fillable,
 * $casts, $hidden, maupun nama relasi di model.
 *
 * ATURAN BISNIS
 *  - Kolom `dicatat_oleh` diisi dari pengguna yang login, bukan dari request.
 *  - Header (pembelian_obat) dan item (detail_pembelian_obat) disimpan dalam
 *    satu transaksi database: keduanya berhasil atau keduanya dibatalkan.
 *  - Satu obat hanya satu baris per faktur (unik pembelian_id + obat_id).
 *  - Stok TIDAK disimpan di kolom; stok dihitung dari data:
 *        stok = SUM(pembelian) + SUM(penyesuaian_stok.jumlah)
 *               - SUM(detail_transaksi obat pada transaksi berstatus 'lunas')
 *    Karena itu mengubah / menghapus pembelian ditolak (409) bila membuat stok
 *    obat mana pun menjadi negatif (stok hasil pembelian itu sudah terpakai).
 *
 * BENTUK RESPONS (dibaca Flutter: ApiClient, ApiException, PembelianObatService)
 *   index  : paginate Laravel (data, current_page, last_page, per_page, total)
 *            + kunci `ringkasan` {jumlah_bulan_ini, nilai_bulan_ini, pembelian_terakhir}
 *   show   : {"status": true, "data": {...pembelian, nama_supplier, nama_pencatat,
 *             jumlah_item, total_harga, detail: [...]}}
 *   store  : 201, bentuk sama dengan show
 *   update : 200, bentuk sama dengan show
 *   destroy: 200 {"status": true, "message": "..."}
 *   gagal  : {"message": "...", "errors": {...}}  (422 validasi, 404, 409)
 */
class PembelianObatController extends Controller
{
    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cari'     => ['nullable', 'string', 'max:100'],
            'dari'     => ['nullable', 'date_format:Y-m-d'],
            'sampai'   => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
        ]);

        $kueri = $this->kueriDasar();

        $cari = trim((string) $request->query('cari', ''));
        if ($cari !== '') {
            $kueri->where(function ($q) use ($cari) {
                $q->where('pembelian_obat.no_faktur', 'like', '%' . $cari . '%')
                  ->orWhere('supplier.nama_supplier', 'like', '%' . $cari . '%');
            });
        }
        if ($request->filled('dari')) {
            $kueri->where('pembelian_obat.tanggal', '>=', $request->query('dari'));
        }
        if ($request->filled('sampai')) {
            $kueri->where('pembelian_obat.tanggal', '<=', $request->query('sampai'));
        }

        $perHalaman = (int) $request->query('per_page', 10);

        $halaman = $kueri
            ->orderByDesc('pembelian_obat.tanggal')
            ->orderByDesc('pembelian_obat.id')
            ->paginate($perHalaman)
            ->through(fn ($baris) => $this->bentukHeader($baris));

        $hasil = $halaman->toArray();
        $hasil['ringkasan'] = $this->ringkasanBulanIni();

        return response()->json($hasil);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show(string $pembelian_obat): JsonResponse
    {
        $data = $this->ambilLengkap($pembelian_obat);
        if ($data === null) {
            return $this->tidakDitemukan();
        }

        return response()->json(['status' => true, 'data' => $data]);
    }

    // -------------------------------------------------------------------------
    // STORE
    // -------------------------------------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            $this->aturan($request, null),
            $this->pesan(),
            $this->atribut()
        );

        $id = DB::transaction(function () use ($request, $data) {
            // Kunci baris obat yang dipakai agar perhitungan stok tidak bentrok.
            $this->kunciObat(array_column($data['detail'], 'obat_id'));

            $idBaru = PembelianObat::query()->toBase()->insertGetId([
                'supplier_id'  => $data['supplier_id'],
                'dicatat_oleh' => $request->user()->id,
                'no_faktur'    => $this->kosongJadiNull($data['no_faktur'] ?? null),
                'tanggal'      => $data['tanggal'],
                'catatan'      => $this->kosongJadiNull($data['catatan'] ?? null),
            ]);

            $this->simpanDetail($idBaru, $data['detail']);

            return $idBaru;
        });

        return response()->json([
            'status'  => true,
            'message' => 'Pembelian obat berhasil disimpan.',
            'data'    => $this->ambilLengkap($id),
        ], 201);
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function update(Request $request, string $pembelian_obat): JsonResponse
    {
        $lama = $this->ambilLengkap($pembelian_obat);
        if ($lama === null) {
            return $this->tidakDitemukan();
        }
        $id = (int) $lama['id'];

        $data = $request->validate(
            $this->aturan($request, $id),
            $this->pesan(),
            $this->atribut()
        );

        $galat = DB::transaction(function () use ($id, $lama, $data) {
            $obatLama = $this->jumlahPerObat($lama['detail']);
            $obatBaru = $this->jumlahPerObat($data['detail']);

            $semuaObat = array_values(array_unique(array_merge(
                array_keys($obatLama),
                array_keys($obatBaru)
            )));
            $this->kunciObat($semuaObat);

            // Tolak bila ada obat yang stoknya jadi negatif setelah perubahan.
            $selisih = [];
            foreach ($semuaObat as $obatId) {
                $selisih[$obatId] = ($obatBaru[$obatId] ?? 0) - ($obatLama[$obatId] ?? 0);
            }
            $masalah = $this->cariStokKurang($selisih);
            if ($masalah !== null) {
                return $masalah;
            }

            PembelianObat::query()->toBase()->where('id', $id)->update([
                'supplier_id' => $data['supplier_id'],
                'no_faktur'   => $this->kosongJadiNull($data['no_faktur'] ?? null),
                'tanggal'     => $data['tanggal'],
                'catatan'     => $this->kosongJadiNull($data['catatan'] ?? null),
            ]);

            // `detail` adalah daftar lengkap terbaru: ganti seluruh isi lama.
            DetailPembelianObat::query()->toBase()->where('pembelian_id', $id)->delete();
            $this->simpanDetail($id, $data['detail']);

            return null;
        });

        if ($galat !== null) {
            return $this->konflik($galat);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Pembelian obat berhasil diperbarui.',
            'data'    => $this->ambilLengkap($id),
        ]);
    }

    // -------------------------------------------------------------------------
    // DESTROY
    // -------------------------------------------------------------------------

    public function destroy(string $pembelian_obat): JsonResponse
    {
        $lama = $this->ambilLengkap($pembelian_obat);
        if ($lama === null) {
            return $this->tidakDitemukan();
        }
        $id = (int) $lama['id'];

        $galat = DB::transaction(function () use ($id, $lama) {
            $obatLama = $this->jumlahPerObat($lama['detail']);
            $this->kunciObat(array_keys($obatLama));

            // Menghapus pembelian = mengurangi stok sebesar jumlah pembeliannya.
            $selisih = [];
            foreach ($obatLama as $obatId => $jumlah) {
                $selisih[$obatId] = -$jumlah;
            }
            $masalah = $this->cariStokKurang($selisih);
            if ($masalah !== null) {
                return $masalah;
            }

            // Item ikut terhapus lewat FK ON DELETE CASCADE; dihapus eksplisit
            // agar tidak bergantung pada pengaturan database.
            DetailPembelianObat::query()->toBase()->where('pembelian_id', $id)->delete();
            PembelianObat::query()->toBase()->where('id', $id)->delete();

            return null;
        });

        if ($galat !== null) {
            return $this->konflik($galat);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Pembelian obat berhasil dihapus.',
        ]);
    }

    // =========================================================================
    // VALIDASI
    // =========================================================================

    /** Aturan validasi store / update. [$abaikanId] = id yang sedang diubah. */
    private function aturan(Request $request, ?int $abaikanId): array
    {
        $supplierId = $request->input('supplier_id');

        return [
            'supplier_id' => ['required', 'integer', Rule::exists('supplier', 'id')],
            // No. faktur unik per supplier (kunci unik supplier_id + no_faktur).
            'no_faktur'   => [
                'nullable', 'string', 'max:50',
                Rule::unique('pembelian_obat', 'no_faktur')
                    ->where(fn ($q) => $q->where('supplier_id', $supplierId))
                    ->ignore($abaikanId),
            ],
            'tanggal'     => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'catatan'     => ['nullable', 'string', 'max:255'],

            'detail'              => ['required', 'array', 'min:1'],
            'detail.*.obat_id'    => ['required', 'integer', 'distinct', Rule::exists('obat', 'id')],
            'detail.*.jumlah'     => ['required', 'integer', 'min:1', 'max:4294967295'],
            'detail.*.harga_beli' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
        ];
    }

    private function pesan(): array
    {
        return [
            'required'        => ':attribute wajib diisi.',
            'integer'         => ':attribute harus berupa angka bulat.',
            'numeric'         => ':attribute harus berupa angka.',
            'string'          => ':attribute harus berupa teks.',
            'array'           => ':attribute tidak valid.',
            'exists'          => ':attribute tidak ditemukan.',
            'max'             => ':attribute melebihi batas yang diizinkan.',
            'min'             => ':attribute terlalu kecil.',
            'distinct'        => 'Obat yang sama tidak boleh muncul dua kali dalam satu faktur.',
            'date_format'     => ':attribute harus berformat tahun-bulan-tanggal.',
            'before_or_equal' => ':attribute tidak boleh melebihi hari ini.',
            'no_faktur.unique' => 'No. faktur ini sudah dipakai untuk supplier yang sama.',
            'detail.required' => 'Minimal satu item obat harus diisi.',
            'detail.min'      => 'Minimal satu item obat harus diisi.',
        ];
    }

    private function atribut(): array
    {
        return [
            'supplier_id'         => 'Supplier',
            'no_faktur'           => 'No. faktur',
            'tanggal'             => 'Tanggal faktur',
            'catatan'             => 'Catatan',
            'detail'              => 'Item obat',
            'detail.*.obat_id'    => 'Obat',
            'detail.*.jumlah'     => 'Jumlah',
            'detail.*.harga_beli' => 'Harga beli',
        ];
    }

    // =========================================================================
    // PEMBACAAN DATA
    // =========================================================================

    /**
     * Kueri dasar index / show: header + nama supplier + nama pencatat +
     * jumlah item + total harga (dihitung dari detail).
     */
    private function kueriDasar()
    {
        $jumlahItem = DetailPembelianObat::query()->toBase()
            ->selectRaw('COUNT(*)')
            ->whereColumn('detail_pembelian_obat.pembelian_id', 'pembelian_obat.id');

        $totalHarga = DetailPembelianObat::query()->toBase()
            ->selectRaw('COALESCE(SUM(detail_pembelian_obat.jumlah * detail_pembelian_obat.harga_beli), 0)')
            ->whereColumn('detail_pembelian_obat.pembelian_id', 'pembelian_obat.id');

        return PembelianObat::query()->toBase()
            ->join('supplier', 'supplier.id', '=', 'pembelian_obat.supplier_id')
            ->join('pengguna', 'pengguna.id', '=', 'pembelian_obat.dicatat_oleh')
            ->select(
                'pembelian_obat.*',
                'supplier.nama_supplier',
                'pengguna.nama as nama_pencatat'
            )
            ->selectSub($jumlahItem, 'jumlah_item')
            ->selectSub($totalHarga, 'total_harga');
    }

    /** Satu pembelian lengkap dengan item obatnya, atau null bila tidak ada. */
    private function ambilLengkap(string|int $id): ?array
    {
        if (! ctype_digit((string) $id)) {
            return null;
        }

        $header = $this->kueriDasar()->where('pembelian_obat.id', (int) $id)->first();
        if ($header === null) {
            return null;
        }

        $detail = DetailPembelianObat::query()->toBase()
            ->join('obat', 'obat.id', '=', 'detail_pembelian_obat.obat_id')
            ->where('detail_pembelian_obat.pembelian_id', (int) $id)
            ->orderBy('detail_pembelian_obat.id')
            ->select('detail_pembelian_obat.*', 'obat.nama_obat')
            ->get()
            ->map(function ($baris) {
                $baris = (array) $baris;
                $baris['id']           = (int) $baris['id'];
                $baris['pembelian_id'] = (int) $baris['pembelian_id'];
                $baris['obat_id']      = (int) $baris['obat_id'];
                $baris['jumlah']       = (int) $baris['jumlah'];
                $baris['harga_beli']   = (float) $baris['harga_beli'];
                $baris['subtotal']     = $baris['jumlah'] * $baris['harga_beli'];
                return $baris;
            })
            ->values()
            ->all();

        $hasil = $this->bentukHeader($header);
        $hasil['detail'] = $detail;

        return $hasil;
    }

    /** Menyamakan tipe data satu baris header (angka jadi angka, bukan teks). */
    private function bentukHeader(object $baris): array
    {
        $hasil = (array) $baris;
        $hasil['id']           = (int) $hasil['id'];
        $hasil['supplier_id']  = (int) $hasil['supplier_id'];
        $hasil['dicatat_oleh'] = (int) $hasil['dicatat_oleh'];
        $hasil['jumlah_item']  = (int) $hasil['jumlah_item'];
        $hasil['total_harga']  = (float) $hasil['total_harga'];

        return $hasil;
    }

    /** Ringkasan KPI index: seluruh data bulan berjalan (tidak terpengaruh filter). */
    private function ringkasanBulanIni(): array
    {
        $awal  = now()->startOfMonth()->toDateString();
        $akhir = now()->endOfMonth()->toDateString();

        $jumlah = PembelianObat::query()->toBase()
            ->whereBetween('tanggal', [$awal, $akhir])
            ->count();

        $nilai = DetailPembelianObat::query()->toBase()
            ->join('pembelian_obat', 'pembelian_obat.id', '=', 'detail_pembelian_obat.pembelian_id')
            ->whereBetween('pembelian_obat.tanggal', [$awal, $akhir])
            ->sum(DB::raw('detail_pembelian_obat.jumlah * detail_pembelian_obat.harga_beli'));

        $terakhir = PembelianObat::query()->toBase()->max('tanggal');

        return [
            'jumlah_bulan_ini'  => (int) $jumlah,
            'nilai_bulan_ini'   => (float) $nilai,
            'pembelian_terakhir' => $terakhir,
        ];
    }

    // =========================================================================
    // PENULISAN DETAIL & STOK
    // =========================================================================

    /** Menyimpan semua item obat milik satu pembelian (satu kali insert). */
    private function simpanDetail(int $pembelianId, array $detail): void
    {
        $baris = [];
        foreach ($detail as $item) {
            $baris[] = [
                'pembelian_id' => $pembelianId,
                'obat_id'      => (int) $item['obat_id'],
                'jumlah'       => (int) $item['jumlah'],
                'harga_beli'   => $item['harga_beli'],
            ];
        }

        DetailPembelianObat::query()->toBase()->insert($baris);
    }

    /** [['obat_id' => 5, 'jumlah' => 10], ...]  ->  [5 => 10, ...] */
    private function jumlahPerObat(array $detail): array
    {
        $hasil = [];
        foreach ($detail as $item) {
            $obatId = (int) $item['obat_id'];
            $hasil[$obatId] = ($hasil[$obatId] ?? 0) + (int) $item['jumlah'];
        }

        return $hasil;
    }

    /** Mengunci baris obat selama transaksi (FOR UPDATE) agar hitungan stok aman. */
    private function kunciObat(array $obatIds): void
    {
        if ($obatIds === []) {
            return;
        }

        Obat::query()->toBase()->whereIn('id', $obatIds)->lockForUpdate()->get();
    }

    /**
     * Stok saat ini per obat:
     *   pembelian + penyesuaian_stok - penjualan (detail_transaksi obat, transaksi lunas)
     *
     * @return array<int,int>  [obat_id => stok]
     */
    private function stokSaatIni(array $obatIds): array
    {
        $masuk = DetailPembelianObat::query()->toBase()
            ->whereIn('obat_id', $obatIds)
            ->groupBy('obat_id')
            ->selectRaw('obat_id, SUM(jumlah) as total')
            ->pluck('total', 'obat_id');

        $penyesuaian = PenyesuaianStok::query()->toBase()
            ->whereIn('obat_id', $obatIds)
            ->groupBy('obat_id')
            ->selectRaw('obat_id, SUM(jumlah) as total')
            ->pluck('total', 'obat_id');

        $keluar = DetailTransaksi::query()->toBase()
            ->join('transaksi', 'transaksi.id', '=', 'detail_transaksi.transaksi_id')
            ->where('detail_transaksi.jenis_item', 'obat')
            ->where('transaksi.status', 'lunas')
            ->whereIn('detail_transaksi.obat_id', $obatIds)
            ->groupBy('detail_transaksi.obat_id')
            ->selectRaw('detail_transaksi.obat_id as obat_id, SUM(detail_transaksi.jumlah) as total')
            ->pluck('total', 'obat_id');

        $hasil = [];
        foreach ($obatIds as $obatId) {
            $hasil[$obatId] = (int) ($masuk[$obatId] ?? 0)
                + (int) ($penyesuaian[$obatId] ?? 0)
                - (int) ($keluar[$obatId] ?? 0);
        }

        return $hasil;
    }

    /**
     * Memeriksa perubahan stok. [$selisih] = [obat_id => perubahan stok]
     * (negatif = stok berkurang). Mengembalikan pesan galat bila ada obat yang
     * stoknya akan menjadi negatif, atau null bila aman.
     */
    private function cariStokKurang(array $selisih): ?string
    {
        // Hanya obat yang stoknya berkurang yang perlu diperiksa.
        $berkurang = array_keys(array_filter($selisih, fn ($nilai) => $nilai < 0));
        if ($berkurang === []) {
            return null;
        }

        $stok = $this->stokSaatIni($berkurang);
        $nama = Obat::query()->toBase()->whereIn('id', $berkurang)->pluck('nama_obat', 'id');

        $pesan = [];
        foreach ($berkurang as $obatId) {
            $sesudah = $stok[$obatId] + $selisih[$obatId];
            if ($sesudah < 0) {
                $pesan[] = sprintf(
                    '%s (stok saat ini %d, dikurangi %d)',
                    $nama[$obatId] ?? ('Obat #' . $obatId),
                    $stok[$obatId],
                    abs($selisih[$obatId])
                );
            }
        }

        if ($pesan === []) {
            return null;
        }

        return 'Perubahan ditolak karena stok akan menjadi negatif (sebagian stok sudah terpakai): '
            . implode('; ', $pesan) . '.';
    }

    // =========================================================================
    // FUNGSI BANTU
    // =========================================================================

    private function kosongJadiNull(?string $nilai): ?string
    {
        $nilai = $nilai === null ? null : trim($nilai);

        return ($nilai === null || $nilai === '') ? null : $nilai;
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Data pembelian tidak ditemukan.',
        ], 404);
    }

    private function konflik(string $pesan): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => $pesan,
        ], 409);
    }
}
