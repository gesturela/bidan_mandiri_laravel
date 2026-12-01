<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\PelayananKb;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pelayanan KB (peran: bidan)  ->  /api/bidan/kb
 * Lokasi: app/Http/Controllers/Api/Bidan/KbController.php
 *
 * Tabel pelayanan_kb: id, pemeriksaan_id (UNIQUE, 1 pemeriksaan = 1 data KB),
 *                     metode_kb_id, harga, catatan.
 *
 * Halaman mandiri dengan key gabungan: parent (pemeriksaan_id) dikirim lewat
 * query (GET/DELETE) atau body (POST/PUT), bukan lewat URL:
 *
 *   GET    /bidan/kb                          index   ?page=&per_page=&search=
 *   POST   /bidan/kb                          store   body: pemeriksaan_id, metode_kb_id, harga, catatan
 *   GET    /bidan/kb/detail?pemeriksaan_id=   show
 *   PUT    /bidan/kb/detail?pemeriksaan_id=   update  body: metode_kb_id, harga, catatan
 *   DELETE /bidan/kb/detail?pemeriksaan_id=   destroy
 *
 * Model yang dipakai: App\Models\PelayananKb SAJA (tidak diubah). Nama pasien &
 * nama metode diambil lewat JOIN berdasarkan nama tabel di database
 * (pemeriksaan -> kunjungan -> pasien, dan metode_kb), jadi tidak bergantung pada
 * relasi / $fillable / $casts yang ada di model. Penulisan memakai assignment
 * atribut langsung (bukan mass assignment) agar tidak terkena $fillable.
 *
 * Bentuk respons (sama dengan AuthController & dibaca ApiClient/ApiPage Flutter):
 *   sukses : {"status": true,  "message": "...", "data": ...,  ["meta": {...}]}
 *   gagal  : {"status": false, "message": "..."}               (404)
 *            {"message": "...", "errors": {kolom: [..]}}       (422, otomatis Laravel)
 */
class KbController extends Controller
{
    /** Ukuran halaman bawaan & batas atas (Flutter meminta sampai 100 untuk dropdown). */
    private const PER_HALAMAN_BAWAAN = 10;
    private const PER_HALAMAN_MAKS   = 100;

    // =========================================================================
    // INDEX  GET /bidan/kb
    // =========================================================================
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'search'   => ['nullable', 'string', 'max:100'],
        ]);

        $perHalaman = min(
            (int) $request->query('per_page', self::PER_HALAMAN_BAWAAN),
            self::PER_HALAMAN_MAKS
        );

        $query = $this->kueriDasar();

        // Pencarian: nama pasien, nama metode, atau catatan.
        $cari = trim((string) $request->query('search', ''));
        if ($cari !== '') {
            $pola = '%' . addcslashes($cari, '\\%_') . '%';
            $query->where(function ($q) use ($pola) {
                $q->where('pasien.nama', 'like', $pola)
                  ->orWhere('metode_kb.nama_metode', 'like', $pola)
                  ->orWhere('pelayanan_kb.catatan', 'like', $pola);
            });
        }

        $halaman = $query
            ->orderByDesc('pelayanan_kb.id')
            ->paginate($perHalaman);

        return response()->json([
            'status'  => true,
            'message' => 'Data pelayanan KB berhasil diambil.',
            'data'    => $halaman->getCollection()->map(fn ($baris) => $this->format($baris))->values(),
            'meta'    => [
                'current_page' => $halaman->currentPage(),
                'last_page'    => $halaman->lastPage(),
                'per_page'     => $halaman->perPage(),
                'total'        => $halaman->total(),
            ],
        ]);
    }

    // =========================================================================
    // STORE  POST /bidan/kb
    // =========================================================================
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pemeriksaan_id' => [
                'required', 'integer',
                Rule::exists('pemeriksaan', 'id'),
                Rule::unique('pelayanan_kb', 'pemeriksaan_id'), // 1 pemeriksaan = 1 data KB
            ],
            'metode_kb_id' => ['required', 'integer', Rule::exists('metode_kb', 'id')],
            'harga'        => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'catatan'      => ['nullable', 'string', 'max:255'],
        ], $this->pesan(), $this->namaAtribut());

        $kb = new PelayananKb();
        $kb->timestamps     = false; // tabel pelayanan_kb tidak punya created_at / updated_at
        $kb->pemeriksaan_id = (int) $data['pemeriksaan_id'];
        $kb->metode_kb_id   = (int) $data['metode_kb_id'];
        $kb->harga          = $data['harga'];
        $kb->catatan        = $this->bersihkan($data['catatan'] ?? null);

        try {
            $kb->save();
        } catch (QueryException $e) {
            // Balapan dua request: UNIQUE uq_pelayanan_kb_pemeriksaan menolak yang kedua.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return response()->json([
                    'message' => 'Data yang dimasukkan belum benar.',
                    'errors'  => ['pemeriksaan_id' => [$this->pesan()['pemeriksaan_id.unique']]],
                ], 422);
            }
            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Pelayanan KB berhasil ditambahkan.',
            'data'    => $this->format($this->cari((int) $kb->pemeriksaan_id)),
        ], 201);
    }

    // =========================================================================
    // SHOW  GET /bidan/kb/detail?pemeriksaan_id=
    // =========================================================================
    public function show(Request $request): JsonResponse
    {
        $pemeriksaanId = $this->ambilKunci($request);

        $baris = $this->cari($pemeriksaanId);
        if ($baris === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data pelayanan KB berhasil diambil.',
            'data'    => $this->format($baris),
        ]);
    }

    // =========================================================================
    // UPDATE  PUT /bidan/kb/detail?pemeriksaan_id=
    // =========================================================================
    public function update(Request $request): JsonResponse
    {
        $pemeriksaanId = $this->ambilKunci($request);

        $kb = PelayananKb::query()->where('pemeriksaan_id', $pemeriksaanId)->first();
        if ($kb === null) {
            return $this->tidakDitemukan();
        }

        // pemeriksaan_id adalah kunci data: tidak dapat diubah, jadi tidak divalidasi / dibaca dari body.
        $data = $request->validate([
            'metode_kb_id' => ['required', 'integer', Rule::exists('metode_kb', 'id')],
            'harga'        => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'catatan'      => ['nullable', 'string', 'max:255'],
        ], $this->pesan(), $this->namaAtribut());

        $kb->timestamps   = false;
        $kb->metode_kb_id = (int) $data['metode_kb_id'];
        $kb->harga        = $data['harga'];
        $kb->catatan      = $this->bersihkan($data['catatan'] ?? null);
        $kb->save();

        return response()->json([
            'status'  => true,
            'message' => 'Pelayanan KB berhasil diperbarui.',
            'data'    => $this->format($this->cari($pemeriksaanId)),
        ]);
    }

    // =========================================================================
    // DESTROY  DELETE /bidan/kb/detail?pemeriksaan_id=
    // =========================================================================
    public function destroy(Request $request): JsonResponse
    {
        $pemeriksaanId = $this->ambilKunci($request);

        $kb = PelayananKb::query()->where('pemeriksaan_id', $pemeriksaanId)->first();
        if ($kb === null) {
            return $this->tidakDitemukan();
        }

        $kb->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Pelayanan KB berhasil dihapus.',
        ]);
    }

    // =========================================================================
    // FUNGSI BANTU
    // =========================================================================

    /**
     * Kueri dasar: pelayanan_kb + nama pasien + nama metode.
     * Rantai relasi (sesuai FK database):
     *   pelayanan_kb.pemeriksaan_id -> pemeriksaan.kunjungan_id
     *   -> kunjungan.pasien_id -> pasien.nama
     */
    private function kueriDasar(): Builder
    {
        return PelayananKb::query()
            ->join('metode_kb', 'metode_kb.id', '=', 'pelayanan_kb.metode_kb_id')
            ->join('pemeriksaan', 'pemeriksaan.id', '=', 'pelayanan_kb.pemeriksaan_id')
            ->join('kunjungan', 'kunjungan.id', '=', 'pemeriksaan.kunjungan_id')
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->select(
                'pelayanan_kb.id',
                'pelayanan_kb.pemeriksaan_id',
                'pelayanan_kb.metode_kb_id',
                'pelayanan_kb.harga',
                'pelayanan_kb.catatan',
                'pasien.nama as nama_pasien',
                'metode_kb.nama_metode as nama_metode'
            );
    }

    /** Satu baris (lengkap dengan nama) berdasarkan pemeriksaan_id, atau null. */
    private function cari(int $pemeriksaanId): ?PelayananKb
    {
        return $this->kueriDasar()
            ->where('pelayanan_kb.pemeriksaan_id', $pemeriksaanId)
            ->first();
    }

    /** Membaca & memvalidasi kunci ?pemeriksaan_id= (GET / PUT / DELETE). */
    private function ambilKunci(Request $request): int
    {
        $request->validate(
            ['pemeriksaan_id' => ['required', 'integer', 'min:1']],
            $this->pesan(),
            $this->namaAtribut()
        );

        return (int) $request->query('pemeriksaan_id');
    }

    /** Bentuk JSON tetap (tidak bergantung pada $hidden / $casts model). */
    private function format(PelayananKb $baris): array
    {
        return [
            'id'             => (int) $baris->id,
            'pemeriksaan_id' => (int) $baris->pemeriksaan_id,
            'metode_kb_id'   => (int) $baris->metode_kb_id,
            'harga'          => (float) $baris->harga,
            'catatan'        => $baris->catatan,
            'nama_pasien'    => $baris->nama_pasien,
            'nama_metode'    => $baris->nama_metode,
        ];
    }

    /** Catatan kosong / spasi saja disimpan sebagai NULL. */
    private function bersihkan(?string $teks): ?string
    {
        $teks = $teks === null ? '' : trim($teks);
        return $teks === '' ? null : $teks;
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Data pelayanan KB tidak ditemukan.',
        ], 404);
    }

    /** Pesan validasi berbahasa Indonesia. */
    private function pesan(): array
    {
        return [
            'required'             => ':attribute wajib diisi.',
            'integer'              => ':attribute harus berupa angka bulat.',
            'numeric'              => ':attribute harus berupa angka.',
            'min'                  => ':attribute tidak boleh kurang dari :min.',
            'max'                  => ':attribute terlalu besar / terlalu panjang (maks :max).',
            'string'               => ':attribute harus berupa teks.',
            'exists'               => ':attribute tidak ditemukan.',
            'pemeriksaan_id.unique' => 'Pemeriksaan ini sudah memiliki data pelayanan KB.',
        ];
    }

    private function namaAtribut(): array
    {
        return [
            'pemeriksaan_id' => 'Pemeriksaan',
            'metode_kb_id'   => 'Metode KB',
            'harga'          => 'Tarif',
            'catatan'        => 'Catatan',
        ];
    }
}