<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * CRUD pengguna (peran Admin)  ->  /api/admin/pengguna
 *
 *   GET    /pengguna             daftar berhalaman (?page=&search=)
 *   POST   /pengguna             tambah
 *   GET    /pengguna/{id}        detail
 *   PUT    /pengguna/{id}        ubah data diri & peran
 *   DELETE /pengguna/{id}        hapus (409 bila sudah punya riwayat)
 *
 * Kata sandi TIDAK pernah dikirim ke client.
 */
class PenggunaController extends Controller
{
    /** Kolom yang boleh dikirim ke client. */
    private const KOLOM = ['id', 'peran_id', 'nama', 'username', 'no_hp', 'aktif'];

    // -------------------------------------------------------------------------
    // GET /pengguna
    // -------------------------------------------------------------------------
    public function index(Request $request): JsonResponse
    {
        $query = Pengguna::query()->select(self::KOLOM);

        $kata = trim((string) $request->query('search', ''));
        if ($kata !== '') {
            $query->where(function ($q) use ($kata) {
                $q->where('nama', 'like', "%{$kata}%")
                  ->orWhere('username', 'like', "%{$kata}%");
            });
        }

        // Format paginate Laravel (data + current_page, last_page, per_page, total),
        // sesuai ApiPage.fromJson di Flutter, ditambah kunci 'ringkasan' untuk kartu KPI.
        $hasil = $query->orderBy('nama')->paginate(10)->toArray();
        $hasil['ringkasan'] = $this->ringkasan();

        return response()->json($hasil);
    }

    // -------------------------------------------------------------------------
    // POST /pengguna
    // -------------------------------------------------------------------------
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama'       => ['required', 'string', 'min:3', 'max:100'],
            'username'   => ['required', 'string', 'min:4', 'max:50', 'regex:/^[a-zA-Z0-9_.]+$/', 'unique:pengguna,username'],
            'peran_id'   => ['required', 'integer', 'exists:peran,id'],
            'no_hp'      => ['nullable', 'string', 'regex:/^\+?[0-9]{8,15}$/', 'max:20'],
            'kata_sandi' => ['required', 'string', 'min:8', 'max:255'],
            'aktif'      => ['sometimes', 'boolean'],
        ], $this->pesan());

        $pengguna = new Pengguna();
        $pengguna->nama       = $data['nama'];
        $pengguna->username   = $data['username'];
        $pengguna->peran_id   = $data['peran_id'];
        $pengguna->no_hp      = $data['no_hp'] ?? null;
        $pengguna->kata_sandi = Hash::make($data['kata_sandi']);
        $pengguna->aktif      = $data['aktif'] ?? true;
        $pengguna->save();

        return $this->jawab('Pengguna berhasil ditambahkan.', $pengguna, 201);
    }

    // -------------------------------------------------------------------------
    // GET /pengguna/{pengguna}
    // -------------------------------------------------------------------------
    public function show(Pengguna $pengguna): JsonResponse
    {
        return response()->json(['data' => $this->bentuk($pengguna)]);
    }

    // -------------------------------------------------------------------------
    // PUT /pengguna/{pengguna}
    // Kata sandi & status diatur lewat endpoint terpisah (reset-password, aktif).
    // -------------------------------------------------------------------------
    public function update(Request $request, Pengguna $pengguna): JsonResponse
    {
        $data = $request->validate([
            'nama'     => ['required', 'string', 'min:3', 'max:100'],
            'username' => [
                'required', 'string', 'min:4', 'max:50', 'regex:/^[a-zA-Z0-9_.]+$/',
                Rule::unique('pengguna', 'username')->ignore($pengguna->id),
            ],
            'peran_id' => ['required', 'integer', 'exists:peran,id'],
            'no_hp'    => ['nullable', 'string', 'regex:/^\+?[0-9]{8,15}$/', 'max:20'],
        ], $this->pesan());

        // Admin tidak boleh mengubah perannya sendiri (supaya tidak terkunci).
        if ($pengguna->id === $request->user()->id
            && (int) $data['peran_id'] !== (int) $pengguna->peran_id) {
            return response()->json([
                'message' => 'Anda tidak dapat mengubah peran akun Anda sendiri.',
                'errors'  => ['peran_id' => ['Peran akun sendiri tidak dapat diubah.']],
            ], 422);
        }

        $pengguna->nama     = $data['nama'];
        $pengguna->username = $data['username'];
        $pengguna->peran_id = $data['peran_id'];
        $pengguna->no_hp    = $data['no_hp'] ?? null;
        $pengguna->save();

        return $this->jawab('Data pengguna berhasil diperbarui.', $pengguna);
    }

    // -------------------------------------------------------------------------
    // DELETE /pengguna/{pengguna}
    // -------------------------------------------------------------------------
    public function destroy(Request $request, Pengguna $pengguna): JsonResponse
    {
        if ($pengguna->id === $request->user()->id) {
            return response()->json([
                'message' => 'Anda tidak dapat menghapus akun Anda sendiri.',
            ], 403);
        }

        if ($this->punyaRiwayat($pengguna->id)) {
            return response()->json([
                'message' => 'Pengguna sudah memiliki riwayat data (kunjungan, pemeriksaan, transaksi, dll.) '
                    . 'sehingga tidak dapat dihapus. Nonaktifkan akunnya sebagai gantinya.',
            ], 409);
        }

        try {
            $pengguna->tokens()->delete();
            $pengguna->delete();
        } catch (QueryException $e) {
            // Jaring pengaman bila ada tabel baru yang merujuk pengguna (FK).
            return response()->json([
                'message' => 'Pengguna masih digunakan oleh data lain dan tidak dapat dihapus. '
                    . 'Nonaktifkan akunnya sebagai gantinya.',
            ], 409);
        }

        return response()->json(['status' => true, 'message' => 'Pengguna berhasil dihapus.']);
    }

    // -------------------------------------------------------------------------
    // FUNGSI BANTU
    // -------------------------------------------------------------------------

    /**
     * Angka untuk kartu KPI. Dihitung dari SEMUA pengguna (bukan hasil pencarian).
     * peran_id: 1 admin, 2 bidan, 3 staf, 4 owner.
     */
    private function ringkasan(): array
    {
        $total = 0;
        $aktif = 0;
        $perPeran = [1 => 0, 2 => 0, 3 => 0, 4 => 0];

        foreach (DB::table('pengguna')->select('peran_id', 'aktif')->get() as $baris) {
            $total++;
            if ($baris->aktif) {
                $aktif++;
            }
            if (isset($perPeran[$baris->peran_id])) {
                $perPeran[$baris->peran_id]++;
            }
        }

        return [
            'total'    => $total,
            'aktif'    => $aktif,
            'nonaktif' => $total - $aktif,
            'per_peran' => [
                'admin' => $perPeran[1],
                'bidan' => $perPeran[2],
                'staf'  => $perPeran[3],
                'owner' => $perPeran[4],
            ],
        ];
    }

    /** Apakah pengguna dirujuk tabel lain (semua FK ke pengguna.id). */
    private function punyaRiwayat(int $id): bool
    {
        return DB::table('kunjungan')->where('didaftarkan_oleh', $id)->exists()
            || DB::table('pemeriksaan')->where('diperiksa_oleh', $id)->exists()
            || DB::table('transaksi')->where('dicatat_oleh', $id)->exists()
            || DB::table('pembelian_obat')->where('dicatat_oleh', $id)->exists()
            || DB::table('penyesuaian_stok')->where('dicatat_oleh', $id)->exists();
    }

    /** Bentuk data yang dikirim ke client (tanpa kata sandi). */
    private function bentuk(Pengguna $p): array
    {
        return [
            'id'       => $p->id,
            'peran_id' => $p->peran_id,
            'nama'     => $p->nama,
            'username' => $p->username,
            'no_hp'    => $p->no_hp,
            'aktif'    => (bool) $p->aktif,
        ];
    }

    private function jawab(string $pesan, Pengguna $p, int $kode = 200): JsonResponse
    {
        return response()->json([
            'status'  => true,
            'message' => $pesan,
            'data'    => $this->bentuk($p),
        ], $kode);
    }

    private function pesan(): array
    {
        return [
            'nama.required'       => 'Nama wajib diisi.',
            'nama.min'            => 'Nama minimal 3 karakter.',
            'username.required'   => 'Username wajib diisi.',
            'username.min'        => 'Username minimal 4 karakter.',
            'username.regex'      => 'Username hanya boleh huruf, angka, titik, dan garis bawah.',
            'username.unique'     => 'Username sudah dipakai.',
            'peran_id.required'   => 'Peran wajib dipilih.',
            'peran_id.exists'     => 'Peran tidak valid.',
            'no_hp.regex'         => 'Nomor HP harus 8-15 digit.',
            'kata_sandi.required' => 'Kata sandi wajib diisi.',
            'kata_sandi.min'      => 'Kata sandi minimal 8 karakter.',
        ];
    }
}