<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Pemeriksaan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Jadwal kontrol pasien (staf, hanya baca).
 *
 *   GET /api/staf/jadwal-kontrol
 *
 * Satu baris = satu pemeriksaan yang punya `kontrol_berikutnya`.
 * Bentuk satu item di `data` (nama kolom = nama kolom tabel):
 *   {
 *     "pemeriksaan": { id, kunjungan_id, diperiksa_oleh, kontrol_berikutnya },
 *     "kunjungan":   { semua kolom tabel kunjungan },
 *     "pasien":      { semua kolom tabel pasien },
 *     "bidan":       { id, peran_id, nama, no_hp, aktif }
 *   }
 * Diagnosa & data medis lain sengaja TIDAK diambil: staf tidak perlu melihatnya.
 * Username & kata sandi bidan juga TIDAK diambil.
 *
 * Query (semua opsional):
 *   search          nama pasien / nomor HP pasien
 *   kontrol_dari    yyyy-MM-dd  (tanggal kontrol >= nilai ini)
 *   kontrol_sampai  yyyy-MM-dd  (tanggal kontrol <= nilai ini)
 *   per_page        1..100, bawaan 15
 *   page            nomor halaman
 */
class JadwalKontrolController extends Controller
{
    /** Kolom yang dikirim, dikelompokkan: kunci JSON => [tabel, daftar kolom]. */
    private const KOLOM = [
        'pemeriksaan' => ['pemeriksaan', [
            'id', 'kunjungan_id', 'diperiksa_oleh', 'kontrol_berikutnya',
        ]],
        'kunjungan' => ['kunjungan', [
            'id', 'pasien_id', 'kehamilan_id', 'didaftarkan_oleh', 'tanggal',
            'no_antrian', 'status', 'waktu_dipanggil', 'waktu_selesai',
        ]],
        'pasien' => ['pasien', [
            'id', 'nama', 'tanggal_lahir', 'alamat', 'no_hp_pribadi',
            'nama_kontak_darurat', 'hubungan_kontak_darurat', 'no_hp_kontak_darurat',
        ]],
        'bidan' => ['pengguna', [
            'id', 'peran_id', 'nama', 'no_hp', 'aktif',
        ]],
    ];

    public function index(Request $request): JsonResponse
    {
        $aturanSampai = ['nullable', 'date_format:Y-m-d'];
        if ($request->filled('kontrol_dari')) {
            $aturanSampai[] = 'after_or_equal:kontrol_dari';
        }

        $data = $request->validate([
            'search'         => ['nullable', 'string', 'max:100'],
            'kontrol_dari'   => ['nullable', 'date_format:Y-m-d'],
            'kontrol_sampai' => $aturanSampai,
            'per_page'       => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Alias "grup__kolom" mencegah nama kolom (mis. id) saling menimpa.
        $pilih = [];
        foreach (self::KOLOM as $grup => [$tabel, $daftar]) {
            foreach ($daftar as $kolom) {
                $pilih[] = "{$tabel}.{$kolom} as {$grup}__{$kolom}";
            }
        }

        $query = Pemeriksaan::query()
            ->join('kunjungan', 'kunjungan.id', '=', 'pemeriksaan.kunjungan_id')
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->join('pengguna', 'pengguna.id', '=', 'pemeriksaan.diperiksa_oleh')
            ->whereNotNull('pemeriksaan.kontrol_berikutnya')
            ->where('kunjungan.status', '!=', 'batal')
            ->select($pilih);

        // ---- Pencarian (karakter % dan _ dari pengguna dianggap teks biasa)
        $cari = trim($data['search'] ?? '');
        if ($cari !== '') {
            $pola = '%' . addcslashes($cari, '%_\\') . '%';
            $query->where(function ($q) use ($pola) {
                $q->where('pasien.nama', 'like', $pola)
                  ->orWhere('pasien.no_hp_pribadi', 'like', $pola);
            });
        }

        // ---- Rentang tanggal kontrol (dipakai filter status & kartu KPI di Flutter)
        if (!empty($data['kontrol_dari'])) {
            $query->whereDate('pemeriksaan.kontrol_berikutnya', '>=', $data['kontrol_dari']);
        }
        if (!empty($data['kontrol_sampai'])) {
            $query->whereDate('pemeriksaan.kontrol_berikutnya', '<=', $data['kontrol_sampai']);
        }

        // Paling mendesak (tanggal paling awal) di atas; id sebagai pemisah agar
        // urutan antar halaman stabil.
        $query->orderBy('pemeriksaan.kontrol_berikutnya')
              ->orderBy('pemeriksaan.id');

        // toBase(): nilai dikirim apa adanya dari database (tanggal tetap
        // "2026-12-01"), tidak diubah oleh cast model / zona waktu.
        $halaman = $query->toBase()
            ->paginate($data['per_page'] ?? 15)
            ->through(function ($baris) {
                $item = [];
                foreach ((array) $baris as $alias => $nilai) {
                    [$grup, $kolom] = explode('__', $alias, 2);
                    $item[$grup][$kolom] = $nilai;
                }
                return $item;
            });

        // Format paginate Laravel (data + current_page, last_page, per_page,
        // total di root) -> dibaca ApiPage.fromJson di Flutter.
        return response()->json($halaman);
    }
}