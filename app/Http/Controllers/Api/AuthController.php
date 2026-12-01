<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const NAMA_TOKEN = 'flutter-app';

    /**
     * Login pengguna dan kembalikan Sanctum token beserta data peran.
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username'   => 'required|string|max:50',
            'kata_sandi' => 'required|string|max:255',
        ]);

        $pengguna = Pengguna::with('peran')
            ->where('username', $data['username'])
            ->first();

        // Hash::check tetap dijalankan walau username tidak ditemukan,
        // supaya waktu respons sama dan username tidak bisa ditebak (timing attack).
        $hashTersimpan = $pengguna?->kata_sandi ?? Hash::make('dummy-password');
        $cocok         = Hash::check($data['kata_sandi'], $hashTersimpan);

        if (!$pengguna || !$cocok) {
            return $this->gagal('Username atau kata sandi salah.', 401);
        }

        if (!$pengguna->aktif) {
            return $this->gagal('Akun Anda telah dinonaktifkan. Hubungi Admin.', 403);
        }

        // Peran wajib ada, karena semua endpoint dilindungi RoleFilter berdasarkan nama_peran
        if (!$pengguna->peran) {
            return $this->gagal('Akun Anda belum memiliki peran. Hubungi Admin.', 403);
        }

        // Hapus token lama aplikasi ini agar tabel personal_access_tokens tidak menumpuk
        // (konsekuensi: login baru akan mengeluarkan perangkat lain dengan akun yang sama).
        $pengguna->tokens()->where('name', self::NAMA_TOKEN)->delete();

        $token = $pengguna->createToken(self::NAMA_TOKEN)->plainTextToken;

        return response()->json([
            'status'  => true,
            'message' => 'Login berhasil.',
            'data'    => [
                'token' => $token,
                'user'  => $this->formatUser($pengguna),
            ],
        ]);
    }

    /**
     * Logout pengguna dan hapus token saat ini.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Logout berhasil.',
        ]);
    }

    private function formatUser(Pengguna $pengguna): array
    {
        return [
            'id'         => $pengguna->id,
            'nama'       => $pengguna->nama,
            'username'   => $pengguna->username,
            'no_hp'      => $pengguna->no_hp,
            'aktif'      => $pengguna->aktif,
            'peran_id'   => $pengguna->peran_id,
            'nama_peran' => $pengguna->peran?->nama_peran,
        ];
    }

    private function gagal(string $pesan, int $kode): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $pesan], $kode);
    }
}