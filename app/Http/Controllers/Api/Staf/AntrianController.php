<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Antrian peran Staf  ->  GET /api/staf/antrian
 *
 * Antrian = kunjungan pada satu tanggal, diurutkan menurut no_antrian.
 * Hanya baca (index); mengubah status dilakukan di modul Kunjungan / Bidan.
 *
 * Query:
 *   page      halaman (bawaan 1)
 *   per_page  1-100 (bawaan 15)
 *   tanggal   yyyy-MM-dd (bawaan hari ini)
 *   status    menunggu|dipanggil|diperiksa|selesai|batal (kosong = semua)
 *   cari      nama pasien, atau nomor antrian bila berupa angka
 *
 * Respons: paginate Laravel (data, current_page, last_page, per_page, total, ...)
 * ditambah "ringkasan" untuk kartu KPI Flutter. Ringkasan menghitung SELURUH
 * kunjungan pada tanggal itu, tidak terpengaruh filter status / cari / halaman.
 */
class AntrianController extends Controller
{
    private const STATUS = ['menunggu', 'dipanggil', 'diperiksa', 'selesai', 'batal'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tanggal'  => ['nullable', 'date_format:Y-m-d'],
            'status'   => ['nullable', Rule::in(self::STATUS)],
            'cari'     => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $tanggal = $data['tanggal'] ?? now()->toDateString();
        $perHalaman = (int) ($data['per_page'] ?? 15);

        // ---- Daftar antrian (join ke pasien, tanpa bergantung pada relasi model)
        $query = Kunjungan::query()
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->where('kunjungan.tanggal', $tanggal)
            ->select([
                'kunjungan.id',
                'kunjungan.no_antrian',
                'kunjungan.tanggal',
                'kunjungan.status',
                'kunjungan.waktu_dipanggil',
                'kunjungan.waktu_selesai',
                'pasien.nama as nama_pasien',
                'pasien.no_hp_pribadi',
            ])
            ->orderBy('kunjungan.no_antrian');

        if (!empty($data['status'])) {
            $query->where('kunjungan.status', $data['status']);
        }

        $cari = trim($data['cari'] ?? '');
        if ($cari !== '') {
            $query->where(function ($q) use ($cari) {
                // Escape wildcard LIKE agar "%" dan "_" dicari apa adanya
                $aman = addcslashes($cari, '\\%_');
                $q->where('pasien.nama', 'like', '%' . $aman . '%');

                if (ctype_digit($cari)) {
                    $q->orWhere('kunjungan.no_antrian', (int) $cari);
                }
            });
        }

        // toBase(): baris apa adanya dari database (tanggal 'Y-m-d', waktu
        // 'Y-m-d H:i:s'), tidak melewati cast model, jadi tidak bergeser zona waktu.
        $halaman = $query->toBase()->paginate($perHalaman);

        // ---- Ringkasan KPI (seluruh kunjungan pada tanggal itu)
        $jumlah = Kunjungan::query()
            ->where('tanggal', $tanggal)
            ->selectRaw('status, COUNT(*) as jumlah')
            ->groupBy('status')
            ->pluck('jumlah', 'status');

        $ringkasan = [
            'total'    => (int) $jumlah->sum(),
            'menunggu' => (int) ($jumlah['menunggu'] ?? 0),
            'dilayani' => (int) ($jumlah['dipanggil'] ?? 0) + (int) ($jumlah['diperiksa'] ?? 0),
            'selesai'  => (int) ($jumlah['selesai'] ?? 0),
        ];

        return response()->json(array_merge(
            ['status' => true, 'message' => 'Data antrian berhasil diambil.'],
            $halaman->toArray(),
            ['ringkasan' => $ringkasan]
        ));
    }
}
