<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\Obat;
use App\Models\Pemeriksaan;
use App\Models\ResepObat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Resep obat (peran Bidan)  ->  /api/bidan/resep
 *
 * Tabel resep_obat memakai key gabungan (pemeriksaan_id, obat_id) dan parent
 * TIDAK ada di URL (lihat konvensi di routes/api.php):
 *
 *   GET    /resep?pemeriksaan_id=&page=&search=     index
 *   POST   /resep                                   store   (body: pemeriksaan_id, obat_id, dosis, jumlah, harga_satuan)
 *   GET    /resep/detail?pemeriksaan_id=&obat_id=   show
 *   PUT    /resep/detail?pemeriksaan_id=&obat_id=   update  (body: dosis, jumlah, harga_satuan)
 *   DELETE /resep/detail?pemeriksaan_id=&obat_id=   destroy
 *
 * Aturan:
 *  - Child dicari dengan KEDUA key; tidak ada -> 404.
 *  - Obat yang sama pada pemeriksaan yang sama -> 422 pada 'obat_id'.
 *  - Key gabungan tidak bisa diubah lewat update (salah obat: hapus lalu tambah).
 *  - Resep tidak bisa diubah / ditambah / dihapus bila kunjungannya sudah
 *    'selesai' atau 'batal' -> 409 (harga resep sudah/akan disalin ke transaksi).
 *
 * Hanya memakai model yang sudah ada (ResepObat, Obat, Pemeriksaan, Kunjungan)
 * tanpa bergantung pada nama relasi di dalam model.
 */
class ResepController extends Controller
{
    private const PER_HALAMAN = 10;

    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'pemeriksaan_id' => ['nullable', 'integer', 'exists:pemeriksaan,id'],
            'search'         => ['nullable', 'string', 'max:100'],
            'page'           => ['nullable', 'integer', 'min:1'],
        ], $this->pesan());

        $tabelResep = (new ResepObat())->getTable();
        $tabelObat  = (new Obat())->getTable();

        $query = $this->queryDenganObat();

        if ($request->filled('pemeriksaan_id')) {
            $query->where("$tabelResep.pemeriksaan_id", (int) $request->query('pemeriksaan_id'));
        }

        if ($request->filled('search')) {
            $kata = '%' . addcslashes(trim((string) $request->query('search')), '%_\\') . '%';
            $query->where(function (Builder $q) use ($kata, $tabelResep, $tabelObat) {
                $q->where("$tabelObat.nama_obat", 'like', $kata)
                  ->orWhere("$tabelResep.dosis", 'like', $kata);
            });
        }

        $hasil = $query
            ->orderByDesc("$tabelResep.id")
            ->paginate(self::PER_HALAMAN)
            ->through(fn ($resep) => $this->format($resep));

        // current_page / last_page / per_page / total ada di root (dibaca ApiPage Flutter).
        return response()->json(['status' => true] + $hasil->toArray());
    }

    // -------------------------------------------------------------------------
    // STORE
    // -------------------------------------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pemeriksaan_id' => ['required', 'integer', 'exists:pemeriksaan,id'],
            'obat_id'        => ['required', 'integer', 'exists:obat,id'],
            'dosis'          => ['required', 'string', 'max:100'],
            'jumlah'         => ['required', 'integer', 'min:1', 'max:4294967295'],
            'harga_satuan'   => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
        ], $this->pesan());

        $this->pastikanKunjunganMasihTerbuka((int) $data['pemeriksaan_id']);

        if ($this->cariResep($data['pemeriksaan_id'], $data['obat_id']) !== null) {
            $this->tolakObatSudahAda();
        }

        try {
            $resep = new ResepObat();
            $resep->pemeriksaan_id = (int) $data['pemeriksaan_id'];
            $resep->obat_id        = (int) $data['obat_id'];
            $resep->dosis          = trim($data['dosis']);
            $resep->jumlah         = (int) $data['jumlah'];
            $resep->harga_satuan   = $data['harga_satuan'];
            $resep->save();
        } catch (QueryException $e) {
            // Balapan dua request: unique key (pemeriksaan_id, obat_id) di database.
            if ($e->getCode() === '23000') {
                $this->tolakObatSudahAda();
            }
            throw $e;
        }

        $baru = $this->cariResep($data['pemeriksaan_id'], $data['obat_id']);

        return response()->json([
            'status'  => true,
            'message' => 'Resep obat berhasil ditambahkan.',
            'data'    => $this->format($baru),
        ], 201);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show(Request $request): JsonResponse
    {
        [$pemeriksaanId, $obatId] = $this->validasiKey($request);

        $resep = $this->cariResep($pemeriksaanId, $obatId);
        if ($resep === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status' => true,
            'data'   => $this->format($resep),
        ]);
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function update(Request $request): JsonResponse
    {
        [$pemeriksaanId, $obatId] = $this->validasiKey($request);

        $data = $request->validate([
            'dosis'        => ['required', 'string', 'max:100'],
            'jumlah'       => ['required', 'integer', 'min:1', 'max:4294967295'],
            'harga_satuan' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
        ], $this->pesan());

        $resep = $this->cariResep($pemeriksaanId, $obatId);
        if ($resep === null) {
            return $this->tidakDitemukan();
        }

        $this->pastikanKunjunganMasihTerbuka($pemeriksaanId);

        // Hanya kolom yang boleh berubah; key gabungan sengaja tidak disentuh.
        $resep->dosis        = trim($data['dosis']);
        $resep->jumlah       = (int) $data['jumlah'];
        $resep->harga_satuan = $data['harga_satuan'];
        $resep->save();

        return response()->json([
            'status'  => true,
            'message' => 'Resep obat berhasil diperbarui.',
            'data'    => $this->format($this->cariResep($pemeriksaanId, $obatId)),
        ]);
    }

    // -------------------------------------------------------------------------
    // DESTROY
    // -------------------------------------------------------------------------

    public function destroy(Request $request): JsonResponse
    {
        [$pemeriksaanId, $obatId] = $this->validasiKey($request);

        $resep = ResepObat::query()
            ->where('pemeriksaan_id', $pemeriksaanId)
            ->where('obat_id', $obatId)
            ->first();

        if ($resep === null) {
            return $this->tidakDitemukan();
        }

        $this->pastikanKunjunganMasihTerbuka($pemeriksaanId);

        $resep->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Resep obat berhasil dihapus.',
        ]);
    }

    // =========================================================================
    // FUNGSI BANTU
    // =========================================================================

    /**
     * Query resep + nama obat (join), tanpa bergantung pada nama relasi di model.
     */
    private function queryDenganObat(): Builder
    {
        $tabelResep = (new ResepObat())->getTable();
        $tabelObat  = (new Obat())->getTable();

        return ResepObat::query()
            ->join($tabelObat, "$tabelObat.id", '=', "$tabelResep.obat_id")
            ->select("$tabelResep.*", "$tabelObat.nama_obat");
    }

    /**
     * Mencari satu resep dengan KEDUA key. Null bila tidak ada.
     */
    private function cariResep(int|string $pemeriksaanId, int|string $obatId): ?ResepObat
    {
        $tabelResep = (new ResepObat())->getTable();

        return $this->queryDenganObat()
            ->where("$tabelResep.pemeriksaan_id", (int) $pemeriksaanId)
            ->where("$tabelResep.obat_id", (int) $obatId)
            ->first();
    }

    /**
     * Validasi key gabungan dari query string (GET / PUT / DELETE).
     * Hanya membaca query agar body tidak bisa menimpa key.
     *
     * @return array{0:int,1:int} [pemeriksaan_id, obat_id]
     */
    private function validasiKey(Request $request): array
    {
        $key = validator($request->query(), [
            'pemeriksaan_id' => ['required', 'integer', 'min:1'],
            'obat_id'        => ['required', 'integer', 'min:1'],
        ], $this->pesan())->validate();

        return [(int) $key['pemeriksaan_id'], (int) $key['obat_id']];
    }

    /**
     * 409 bila kunjungan dari pemeriksaan ini sudah selesai / batal.
     */
    private function pastikanKunjunganMasihTerbuka(int $pemeriksaanId): void
    {
        $status = Kunjungan::query()
            ->whereIn('id', Pemeriksaan::query()->select('kunjungan_id')->where('id', $pemeriksaanId))
            ->value('status');

        if ($status === 'selesai' || $status === 'batal') {
            abort(409, 'Resep tidak dapat diubah karena kunjungan sudah ' . $status . '.');
        }
    }

    /**
     * Bentuk JSON satu resep (tipe data pasti, tidak bergantung cast di model).
     */
    private function format(ResepObat $resep): array
    {
        return [
            'id'             => (int) $resep->id,
            'pemeriksaan_id' => (int) $resep->pemeriksaan_id,
            'obat_id'        => (int) $resep->obat_id,
            'dosis'          => (string) $resep->dosis,
            'jumlah'         => (int) $resep->jumlah,
            'harga_satuan'   => (float) $resep->harga_satuan,
            'nama_obat'      => $resep->nama_obat,
        ];
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Resep obat tidak ditemukan.',
        ], 404);
    }

    /**
     * 422 pada kolom obat_id (ditampilkan Flutter di bawah dropdown obat).
     */
    private function tolakObatSudahAda(): never
    {
        throw ValidationException::withMessages([
            'obat_id' => ['Obat ini sudah ada pada resep pemeriksaan tersebut.'],
        ]);
    }

    private function pesan(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'integer'  => ':attribute harus berupa angka bulat.',
            'numeric'  => ':attribute harus berupa angka.',
            'string'   => ':attribute harus berupa teks.',
            'min'      => ':attribute tidak boleh kurang dari :min.',
            'max'      => ':attribute terlalu besar / panjang.',
            'exists'   => ':attribute tidak ditemukan.',
        ];
    }
}
