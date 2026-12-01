<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pemeriksaan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengawasan data pemeriksaan (Admin, read-only: index & show).
 *
 * Route:
 *   Route::apiResource('pemeriksaan', Admin\PemeriksaanController::class)
 *       ->only(['index', 'show']);
 *
 * Model Pemeriksaan dipakai apa adanya (tanpa menambah method / relasi).
 * Nama pasien, nama bidan, dan data kunjungan diambil lewat JOIN tabel
 * (kunjungan, pasien, pengguna) lalu dikirim sebagai kolom tambahan:
 *   pasien_id, nama_pasien, nama_bidan, tanggal_kunjungan, no_antrian
 */
class PemeriksaanController extends Controller
{
    /** Kolom yang dikirim ke aplikasi (index & show memakai daftar yang sama). */
    private const KOLOM = [
        'pemeriksaan.id',
        'pemeriksaan.kunjungan_id',
        'pemeriksaan.diperiksa_oleh',
        'pemeriksaan.berat_badan_kg',
        'pemeriksaan.tinggi_badan_cm',
        'pemeriksaan.tekanan_sistolik',
        'pemeriksaan.tekanan_diastolik',
        'pemeriksaan.keluhan_utama',
        'pemeriksaan.riwayat_sakit',
        'pemeriksaan.diagnosa',
        'pemeriksaan.kontrol_berikutnya',
        'kunjungan.pasien_id',
        'kunjungan.tanggal as tanggal_kunjungan',
        'kunjungan.no_antrian',
        'pasien.nama as nama_pasien',
        'pengguna.nama as nama_bidan',
    ];

    /**
     * GET /api/admin/pemeriksaan
     *
     * Query (semua opsional):
     *   page      nomor halaman (bawaan Laravel)
     *   per_page  jumlah data per halaman, 1-100 (bawaan 15)
     *   search    cari nama pasien atau diagnosa
     *
     * Respons: format paginate Laravel (data, current_page, last_page,
     * per_page, total, ...) -> dibaca ApiPage.fromJson di Flutter.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search'   => ['nullable', 'string', 'max:100'],
        ]);

        $perHalaman = (int) $request->query('per_page', 15);
        $cari       = trim((string) $request->query('search', ''));

        $query = Pemeriksaan::query()
            ->join('kunjungan', 'kunjungan.id', '=', 'pemeriksaan.kunjungan_id')
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->join('pengguna', 'pengguna.id', '=', 'pemeriksaan.diperiksa_oleh')
            ->select(self::KOLOM);

        if ($cari !== '') {
            $pola = '%' . addcslashes($cari, '\\%_') . '%';

            $query->where(function ($q) use ($pola) {
                $q->where('pasien.nama', 'like', $pola)
                    ->orWhere('pemeriksaan.diagnosa', 'like', $pola);
            });
        }

        $hasil = $query
            ->orderByDesc('kunjungan.tanggal')
            ->orderByDesc('pemeriksaan.id')
            ->paginate($perHalaman);

        return response()->json(['status' => true] + $hasil->toArray());
    }

    /**
     * GET /api/admin/pemeriksaan/{pemeriksaan}
     *
     * Respons: {"status": true, "data": {...}}  (404 bila tidak ada)
     */
    public function show(string $pemeriksaan): JsonResponse
    {
        $data = Pemeriksaan::query()
            ->join('kunjungan', 'kunjungan.id', '=', 'pemeriksaan.kunjungan_id')
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->join('pengguna', 'pengguna.id', '=', 'pemeriksaan.diperiksa_oleh')
            ->select(self::KOLOM)
            ->where('pemeriksaan.id', $pemeriksaan)
            ->first();

        if ($data === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Data pemeriksaan tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data'   => $data,
        ]);
    }
}