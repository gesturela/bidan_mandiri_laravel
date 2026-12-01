<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AlergiPasien;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD alergi pasien untuk peran Admin.
 *
 * Route (routes/api.php, prefix /api/admin/alergi):
 *   GET    /               index    ?pasien_id=&cari=&page=&per_page=
 *   POST   /               store    body: pasien_id, nama_alergi, keterangan
 *   GET    /detail         show     ?pasien_id=&nama_alergi=
 *   PUT    /detail         update   ?pasien_id=&nama_alergi=   body: keterangan
 *   DELETE /detail         destroy  ?pasien_id=&nama_alergi=
 *
 * Tabel `alergi_pasien` memakai KUNCI GABUNGAN (pasien_id, nama_alergi) dan
 * tidak punya kolom id. Karena Eloquent tidak mendukung save()/delete() pada
 * model berkunci gabungan, ubah & hapus dilakukan lewat query builder dari
 * model AlergiPasien (where kedua kunci), sehingga hanya baris yang dituju
 * yang terpengaruh. Model dipakai apa adanya (tanpa method tambahan, tanpa
 * bergantung pada $fillable).
 *
 * Bentuk respons (dibaca ApiClient / ApiPage di Flutter):
 *   - index   : objek paginate Laravel (data, current_page, last_page, per_page, total)
 *   - lainnya : {"status": true, "message": "...", "data": {...}}
 *   - gagal   : {"message": "..."} (404, 409) atau 422 {"message", "errors"}
 *
 * Setiap baris menyertakan `nama_pasien` (join tabel pasien) untuk tampilan.
 */
class AlergiPasienController extends Controller
{
    /**
     * Daftar alergi berhalaman. Filter opsional: ?pasien_id= (satu pasien) dan
     * ?cari= (nama alergi, keterangan, atau nama pasien).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'      => ['nullable', 'integer', 'min:1'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
            'pasien_id' => ['nullable', 'integer', 'min:1'],
            'cari'      => ['nullable', 'string', 'max:100'],
        ]);

        $perHalaman = (int) $request->query('per_page', 10);
        $pasienId   = $request->query('pasien_id');
        $kataKunci  = trim((string) $request->query('cari', ''));

        $query = $this->kuerDenganPasien();

        if ($pasienId !== null && $pasienId !== '') {
            $query->where('alergi_pasien.pasien_id', (int) $pasienId);
        }

        if ($kataKunci !== '') {
            // Karakter khusus LIKE dinetralkan agar "%" dan "_" dicari apa adanya.
            $pola = '%' . addcslashes($kataKunci, '%_\\') . '%';

            $query->where(function ($q) use ($pola) {
                $q->where('alergi_pasien.nama_alergi', 'like', $pola)
                  ->orWhere('alergi_pasien.keterangan', 'like', $pola)
                  ->orWhere('pasien.nama', 'like', $pola);
            });
        }

        // Urutan stabil agar halaman tidak bertukar antar permintaan.
        $hasil = $query
            ->orderBy('pasien.nama')
            ->orderBy('alergi_pasien.pasien_id')
            ->orderBy('alergi_pasien.nama_alergi')
            ->paginate($perHalaman);

        return response()->json($hasil);
    }

    /**
     * Tambah alergi. Ditolak 409 bila pasien sudah punya alergi dengan nama sama.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pasien_id'   => ['required', 'integer', 'exists:pasien,id'],
            'nama_alergi' => ['required', 'string', 'max:100'],
            'keterangan'  => ['nullable', 'string'],
        ], $this->pesan());

        $sudahAda = AlergiPasien::query()
            ->where('pasien_id', $data['pasien_id'])
            ->where('nama_alergi', $data['nama_alergi'])
            ->exists();

        if ($sudahAda) {
            return response()->json([
                'message' => 'Alergi ini sudah tercatat untuk pasien tersebut.',
            ], 409);
        }

        AlergiPasien::query()->insert([
            'pasien_id'   => $data['pasien_id'],
            'nama_alergi' => $data['nama_alergi'],
            'keterangan'  => $data['keterangan'] ?? null,
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Alergi berhasil ditambahkan.',
            'data'    => $this->cariSatu($data['pasien_id'], $data['nama_alergi']),
        ], 201);
    }

    /**
     * Detail satu alergi (kunci gabungan lewat query).
     */
    public function show(Request $request): JsonResponse
    {
        [$pasienId, $namaAlergi] = $this->kunci($request);

        $baris = $this->cariSatu($pasienId, $namaAlergi);

        if ($baris === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status' => true,
            'data'   => $baris,
        ]);
    }

    /**
     * Ubah alergi. Hanya `keterangan` yang dapat diubah; pasien_id dan
     * nama_alergi adalah kunci (identitas data) dan diambil dari query.
     */
    public function update(Request $request): JsonResponse
    {
        [$pasienId, $namaAlergi] = $this->kunci($request);

        if (! $this->ada($pasienId, $namaAlergi)) {
            return $this->tidakDitemukan();
        }

        $data = $request->validate([
            'keterangan' => ['present', 'nullable', 'string'],
        ], $this->pesan());

        AlergiPasien::query()
            ->where('pasien_id', $pasienId)
            ->where('nama_alergi', $namaAlergi)
            ->update(['keterangan' => $data['keterangan']]);

        return response()->json([
            'status'  => true,
            'message' => 'Data alergi berhasil diperbarui.',
            'data'    => $this->cariSatu($pasienId, $namaAlergi),
        ]);
    }

    /**
     * Hapus alergi (kunci gabungan lewat query).
     */
    public function destroy(Request $request): JsonResponse
    {
        [$pasienId, $namaAlergi] = $this->kunci($request);

        $terhapus = AlergiPasien::query()
            ->where('pasien_id', $pasienId)
            ->where('nama_alergi', $namaAlergi)
            ->delete();

        if ($terhapus === 0) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data alergi berhasil dihapus.',
        ]);
    }

    // -------------------------------------------------------------------------
    // FUNGSI BANTU
    // -------------------------------------------------------------------------

    /**
     * Memvalidasi & mengambil kunci gabungan dari query string.
     * Gagal validasi -> 422 (tampil sebagai kesalahan di Flutter).
     *
     * @return array{0: int, 1: string}
     */
    private function kunci(Request $request): array
    {
        $kunci = $request->validate([
            'pasien_id'   => ['required', 'integer', 'min:1'],
            'nama_alergi' => ['required', 'string', 'max:100'],
        ], $this->pesan());

        return [(int) $kunci['pasien_id'], $kunci['nama_alergi']];
    }

    /**
     * Query dasar: alergi + nama pasien (join). Kolom `nama_pasien`
     * ikut dikirim ke Flutter.
     */
    private function kuerDenganPasien(): Builder
    {
        return AlergiPasien::query()
            ->join('pasien', 'pasien.id', '=', 'alergi_pasien.pasien_id')
            ->select('alergi_pasien.*', 'pasien.nama as nama_pasien');
    }

    /**
     * Satu baris (dengan nama pasien) berdasarkan kunci gabungan, atau null.
     */
    private function cariSatu(int $pasienId, string $namaAlergi): ?AlergiPasien
    {
        return $this->kuerDenganPasien()
            ->where('alergi_pasien.pasien_id', $pasienId)
            ->where('alergi_pasien.nama_alergi', $namaAlergi)
            ->first();
    }

    private function ada(int $pasienId, string $namaAlergi): bool
    {
        return AlergiPasien::query()
            ->where('pasien_id', $pasienId)
            ->where('nama_alergi', $namaAlergi)
            ->exists();
    }

    /**
     * Pesan validasi berbahasa Indonesia (ditampilkan di bawah kolom form).
     */
    private function pesan(): array
    {
        return [
            'required'              => ':attribute wajib diisi.',
            'string'                => ':attribute harus berupa teks.',
            'integer'               => ':attribute tidak valid.',
            'max'                   => ':attribute maksimal :max karakter.',
            'present'               => ':attribute wajib dikirim.',
            'pasien_id.exists'      => 'Pasien tidak ditemukan.',
            'pasien_id.required'    => 'Pasien wajib dipilih.',
            'nama_alergi.required'  => 'Nama alergi wajib diisi.',
        ];
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json(['message' => 'Data alergi tidak ditemukan.'], 404);
    }
}