<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\Pasien;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Antrian untuk peran Bidan (read-only).
 *
 *   GET /api/bidan/antrian              index  (berhalaman)
 *   GET /api/bidan/antrian/{kunjungan}  show
 *
 * Aksi memanggil pasien ada di AntrianPanggilController.
 *
 * Hanya memakai model yang sudah ada (Kunjungan, Pasien); tidak butuh
 * relasi Eloquent karena pencarian nama pasien memakai subquery whereIn.
 */
class AntrianController extends Controller
{
    /** Nilai enum kolom kunjungan.status. */
    private const STATUS = ['menunggu', 'dipanggil', 'diperiksa', 'selesai', 'batal'];

    /**
     * Daftar antrian.
     *
     * Query string (semua opsional):
     *   tanggal  yyyy-MM-dd   bawaan: hari ini
     *   status   menunggu|dipanggil|diperiksa|selesai|batal
     *   search   nama pasien atau nomor antrian
     *   page     nomor halaman
     *
     * Bentuk respons = paginate Laravel di root (data, current_page, last_page,
     * per_page, total), sesuai yang dibaca ApiPage.fromJson di Flutter.
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
            'status'  => ['nullable', Rule::in(self::STATUS)],
            'search'  => ['nullable', 'string', 'max:100'],
        ]);

        $tanggal = $input['tanggal'] ?? now()->toDateString();

        $query = Kunjungan::query()
            ->whereDate('tanggal', $tanggal)
            ->orderBy('no_antrian');

        if (!empty($input['status'])) {
            $query->where('status', $input['status']);
        }

        if (!empty($input['search'])) {
            $kata = $input['search'];
            // Escape wildcard LIKE agar "%" / "_" yang diketik dibaca apa adanya.
            $like = '%' . addcslashes($kata, '\\%_') . '%';

            $query->where(function ($q) use ($kata, $like) {
                // Nama pasien: subquery ke model Pasien (tanpa relasi).
                $q->whereIn('pasien_id', Pasien::query()->select('id')->where('nama', 'like', $like));

                // Nomor antrian: hanya jika kata berupa angka.
                if (ctype_digit($kata)) {
                    $q->orWhere('no_antrian', (int) $kata);
                }
            });
        }

        $hasil = $query->paginate(15)->withQueryString();

        return response()->json(array_merge(['status' => true], $hasil->toArray()));
    }

    /** Detail satu antrian (route model binding: {kunjungan} = kunjungan.id). */
    public function show(Kunjungan $kunjungan): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data'   => $kunjungan,
        ]);
    }
}
