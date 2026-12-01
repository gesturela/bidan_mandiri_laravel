<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\KunjunganLayanan;
use App\Models\Pasien;
use App\Models\Pengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pengawasan data kunjungan (ADMIN, READ ONLY).
 *
 * Route (routes/api.php, di dalam grup admin):
 *   Route::apiResource('kunjungan', Admin\KunjunganController::class)
 *       ->only(['index', 'show']);
 *
 *   GET /api/admin/kunjungan        -> index
 *   GET /api/admin/kunjungan/{id}   -> show
 *
 * Controller ini hanya memakai model yang sudah ada (Kunjungan, KunjunganLayanan,
 * Pasien, Pengguna) dan TIDAK membutuhkan method / relasi tambahan di model:
 * data terkait diambil lewat join dan query biasa.
 */
class KunjunganController extends Controller
{
    /** Status yang sah (sesuai enum kolom kunjungan.status). */
    private const STATUS = ['menunggu', 'dipanggil', 'diperiksa', 'selesai', 'batal'];

    /** Status yang dihitung sebagai "sedang berjalan" pada kartu ringkasan. */
    private const STATUS_BERJALAN = ['menunggu', 'dipanggil', 'diperiksa'];

    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    /**
     * Daftar kunjungan berhalaman.
     *
     * Query string (semua opsional):
     *   page, per_page (1-100, bawaan 15)
     *   search   : nama pasien atau nomor antrian
     *   status   : menunggu|dipanggil|diperiksa|selesai|batal
     *   tanggal  : YYYY-MM-DD
     *
     * Respons:
     *   { status, data: [...], meta: {current_page,last_page,per_page,total},
     *     ringkasan: {total,selesai,berjalan,batal} }
     *
     * 'ringkasan' mengikuti filter search & tanggal, tetapi TIDAK mengikuti
     * filter status, supaya kartu ringkasan tetap menampilkan sebaran status.
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'page'     => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search'   => ['sometimes', 'nullable', 'string', 'max:100'],
            'status'   => ['sometimes', 'nullable', Rule::in(self::STATUS)],
            'tanggal'  => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $perHalaman = (int) ($input['per_page'] ?? 15);
        $cari       = trim((string) ($input['search'] ?? ''));
        $status     = $input['status'] ?? null;
        $tanggal    = $input['tanggal'] ?? null;

        // ---- Query dasar: kunjungan + nama pasien, dengan filter search & tanggal
        $dasar = Kunjungan::query()
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id');

        if ($tanggal !== null && $tanggal !== '') {
            $dasar->where('kunjungan.tanggal', $tanggal);
        }

        if ($cari !== '') {
            // Escape karakter khusus LIKE agar % dan _ dicari apa adanya.
            $aman = addcslashes($cari, '\\%_');

            $dasar->where(function ($where) use ($aman, $cari) {
                $where->where('pasien.nama', 'like', '%' . $aman . '%');

                if (ctype_digit($cari)) {
                    $where->orWhere('kunjungan.no_antrian', (int) $cari);
                }
            });
        }

        // ---- Ringkasan (tanpa filter status)
        $hitungan = (clone $dasar)
            ->toBase()
            ->select('kunjungan.status')
            ->selectRaw('COUNT(*) AS jumlah')
            ->groupBy('kunjungan.status')
            ->pluck('jumlah', 'status');

        $berjalan = 0;
        foreach (self::STATUS_BERJALAN as $s) {
            $berjalan += (int) ($hitungan[$s] ?? 0);
        }

        $ringkasan = [
            'total'    => (int) $hitungan->sum(),
            'selesai'  => (int) ($hitungan['selesai'] ?? 0),
            'berjalan' => $berjalan,
            'batal'    => (int) ($hitungan['batal'] ?? 0),
        ];

        // ---- Daftar (dengan filter status)
        if ($status !== null && $status !== '') {
            $dasar->where('kunjungan.status', $status);
        }

        $halaman = $dasar
            ->select([
                'kunjungan.id',
                'kunjungan.pasien_id',
                'kunjungan.kehamilan_id',
                'kunjungan.didaftarkan_oleh',
                'kunjungan.tanggal',
                'kunjungan.no_antrian',
                'kunjungan.status',
                'kunjungan.waktu_dipanggil',
                'kunjungan.waktu_selesai',
                'pasien.nama as nama_pasien',
            ])
            ->orderByDesc('kunjungan.tanggal')
            ->orderBy('kunjungan.no_antrian')
            ->orderBy('kunjungan.id')
            ->paginate($perHalaman);

        return response()->json([
            'status'    => true,
            'data'      => collect($halaman->items())->map->toArray()->all(),
            'meta'      => [
                'current_page' => $halaman->currentPage(),
                'last_page'    => $halaman->lastPage(),
                'per_page'     => $halaman->perPage(),
                'total'        => $halaman->total(),
            ],
            'ringkasan' => $ringkasan,
        ]);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    /**
     * Detail satu kunjungan beserta pasien, pendaftar, dan layanannya.
     *
     * Respons:
     *   { status, data: { ...kolom kunjungan,
     *       pasien: {...kolom pasien} | null,
     *       pendaftar: { nama } | null,
     *       layanan: [ { kunjungan_id, layanan_id, harga, nama_layanan } ] } }
     *
     * 404 jika kunjungan tidak ada.
     */
    public function show(string $id): JsonResponse
    {
        $kunjungan = ctype_digit($id)
            ? Kunjungan::query()->whereKey((int) $id)->first()
            : null;

        if ($kunjungan === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Data kunjungan tidak ditemukan.',
            ], 404);
        }

        $pasien = Pasien::query()->whereKey($kunjungan->pasien_id)->first();

        $namaPendaftar = Pengguna::query()
            ->whereKey($kunjungan->didaftarkan_oleh)
            ->value('nama');

        $layanan = KunjunganLayanan::query()
            ->join('layanan', 'layanan.id', '=', 'kunjungan_layanan.layanan_id')
            ->where('kunjungan_layanan.kunjungan_id', $kunjungan->id)
            ->select([
                'kunjungan_layanan.kunjungan_id',
                'kunjungan_layanan.layanan_id',
                'kunjungan_layanan.harga',
                'layanan.nama_layanan',
            ])
            ->orderBy('layanan.nama_layanan')
            ->get()
            ->map->toArray()
            ->all();

        $data = $kunjungan->toArray();
        $data['pasien']    = $pasien?->toArray();
        $data['pendaftar'] = $namaPendaftar === null ? null : ['nama' => $namaPendaftar];
        $data['layanan']   = $layanan;

        return response()->json([
            'status' => true,
            'data'   => $data,
        ]);
    }
}