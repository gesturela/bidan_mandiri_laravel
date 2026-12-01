<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Kehamilan;
use App\Models\Kunjungan;
use App\Models\Pasien;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD pasien untuk peran Admin.
 *
 * Route (routes/api.php):
 *   Route::apiResource('pasien', Admin\PasienController::class);
 *
 *   GET    /api/admin/pasien?page=&per_page=&cari=   index
 *   POST   /api/admin/pasien                         store
 *   GET    /api/admin/pasien/{pasien}                show
 *   PUT    /api/admin/pasien/{pasien}                update
 *   DELETE /api/admin/pasien/{pasien}                destroy
 *
 * Bentuk respons (dibaca ApiClient / ApiPage di Flutter):
 *   - index   : objek paginate Laravel (data, current_page, last_page, per_page, total)
 *   - lainnya : {"status": true, "message": "...", "data": {...}}
 *   - gagal   : {"message": "..."}  (404, 409) atau 422 {"message", "errors"}
 *
 * Model Pasien dipakai apa adanya (tanpa method tambahan). Pengisian kolom
 * memakai forceFill() agar tidak bergantung pada $fillable di model.
 */
class PasienController extends Controller
{
    /**
     * Daftar pasien berhalaman. Pencarian (?cari=) pada nama, alamat, No. HP
     * pasien, dan kontak darurat.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cari'     => ['nullable', 'string', 'max:100'],
        ]);

        $perHalaman = (int) $request->query('per_page', 10);
        $kataKunci  = trim((string) $request->query('cari', ''));

        $query = Pasien::query();

        if ($kataKunci !== '') {
            // Karakter khusus LIKE dinetralkan agar "%" dan "_" dicari apa adanya.
            $pola = '%' . addcslashes($kataKunci, '%_\\') . '%';

            $query->where(function ($q) use ($pola) {
                $q->where('nama', 'like', $pola)
                  ->orWhere('alamat', 'like', $pola)
                  ->orWhere('no_hp_pribadi', 'like', $pola)
                  ->orWhere('nama_kontak_darurat', 'like', $pola)
                  ->orWhere('no_hp_kontak_darurat', 'like', $pola);
            });
        }

        // Urutan stabil: nama, lalu id (agar halaman tidak bertukar antar permintaan).
        $hasil = $query->orderBy('nama')->orderBy('id')->paginate($perHalaman);

        return response()->json($hasil);
    }

    /**
     * Registrasi pasien baru.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->aturan(), $this->pesan());

        $pasien = new Pasien();
        $pasien->forceFill($data)->save();

        return response()->json([
            'status'  => true,
            'message' => 'Pasien berhasil diregistrasi.',
            'data'    => $pasien->fresh(),
        ], 201);
    }

    /**
     * Detail satu pasien.
     */
    public function show(string $pasien): JsonResponse
    {
        $model = Pasien::find($pasien);

        if ($model === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status' => true,
            'data'   => $model,
        ]);
    }

    /**
     * Ubah data pasien. Semua kolom wajib dikirim ulang (form edit Flutter
     * selalu mengirim seluruh kolom).
     */
    public function update(Request $request, string $pasien): JsonResponse
    {
        $model = Pasien::find($pasien);

        if ($model === null) {
            return $this->tidakDitemukan();
        }

        $data = $request->validate($this->aturan(), $this->pesan());

        $model->forceFill($data)->save();

        return response()->json([
            'status'  => true,
            'message' => 'Data pasien berhasil diperbarui.',
            'data'    => $model->fresh(),
        ]);
    }

    /**
     * Hapus pasien. Ditolak (409) bila pasien sudah punya kehamilan atau
     * kunjungan. Alergi pasien ikut terhapus (ON DELETE CASCADE di database).
     */
    public function destroy(string $pasien): JsonResponse
    {
        $model = Pasien::find($pasien);

        if ($model === null) {
            return $this->tidakDitemukan();
        }

        $punyaKehamilan = Kehamilan::where('pasien_id', $model->id)->exists();
        $punyaKunjungan = Kunjungan::where('pasien_id', $model->id)->exists();

        if ($punyaKehamilan || $punyaKunjungan) {
            return $this->masihDipakai();
        }

        try {
            $model->delete();
        } catch (QueryException $e) {
            // Pengaman terakhir bila ada relasi lain yang menahan penghapusan (FK).
            return $this->masihDipakai();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data pasien berhasil dihapus.',
        ]);
    }

    // -------------------------------------------------------------------------
    // FUNGSI BANTU
    // -------------------------------------------------------------------------

    /**
     * Aturan validasi (sama untuk tambah & ubah), selaras dengan kolom tabel
     * `pasien` dan validasi di form Flutter.
     */
    private function aturan(): array
    {
        return [
            'nama'                    => ['required', 'string', 'max:100'],
            'tanggal_lahir'           => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'alamat'                  => ['required', 'string'],
            'no_hp_pribadi'           => ['required', 'string', 'max:20', 'regex:/^\+?[0-9\s\-]{8,20}$/'],
            'nama_kontak_darurat'     => ['required', 'string', 'max:100'],
            'hubungan_kontak_darurat' => ['required', 'string', 'max:50'],
            'no_hp_kontak_darurat'    => ['required', 'string', 'max:20', 'regex:/^\+?[0-9\s\-]{8,20}$/'],
        ];
    }

    /**
     * Pesan validasi berbahasa Indonesia (ditampilkan di bawah kolom form).
     */
    private function pesan(): array
    {
        return [
            'required'                       => ':attribute wajib diisi.',
            'string'                         => ':attribute harus berupa teks.',
            'max'                            => ':attribute maksimal :max karakter.',
            'tanggal_lahir.date_format'      => 'Tanggal lahir harus berformat yyyy-MM-dd.',
            'tanggal_lahir.before_or_equal'  => 'Tanggal lahir tidak boleh di masa depan.',
            'no_hp_pribadi.regex'            => 'No. HP harus 8–20 karakter angka, boleh diawali +.',
            'no_hp_kontak_darurat.regex'     => 'No. HP kontak harus 8–20 karakter angka, boleh diawali +.',
        ];
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json(['message' => 'Data pasien tidak ditemukan.'], 404);
    }

    private function masihDipakai(): JsonResponse
    {
        return response()->json([
            'message' => 'Pasien tidak dapat dihapus karena sudah memiliki kunjungan atau kehamilan.',
        ], 409);
    }
}