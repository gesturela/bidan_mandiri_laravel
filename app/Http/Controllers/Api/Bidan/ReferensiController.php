<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\JenisImunisasi;
use App\Models\Layanan;
use App\Models\MetodeKb;
use App\Models\Obat;
use Illuminate\Http\JsonResponse;

/**
 * Referensi dropdown peran Bidan (read-only, tanpa halaman, tanpa paginasi).
 *
 *   GET /api/bidan/referensi/layanan
 *   GET /api/bidan/referensi/jenis-imunisasi
 *   GET /api/bidan/referensi/metode-kb
 *   GET /api/bidan/referensi/obat
 *
 * Bentuk respons semua endpoint: {"data": [ {...}, {...} ]}
 * (sama dengan pembungkus API Resource, jadi cocok dengan ApiClient.ambilData
 * di Flutter). Hanya kolom yang dibutuhkan dropdown yang dikirim.
 */
class ReferensiController extends Controller
{
    /**
     * Layanan yang masih aktif (layanan nonaktif tidak boleh dipilih lagi).
     * Kolom: id, nama_layanan, tarif, aktif
     */
    public function layanan(): JsonResponse
    {
        $data = Layanan::query()
            ->where('aktif', true)
            ->orderBy('nama_layanan')
            ->get(['id', 'nama_layanan', 'tarif', 'aktif']);

        return response()->json(['data' => $data]);
    }

    /**
     * Kolom: id, nama_imunisasi, harga
     */
    public function jenisImunisasi(): JsonResponse
    {
        $data = JenisImunisasi::query()
            ->orderBy('nama_imunisasi')
            ->get(['id', 'nama_imunisasi', 'harga']);

        return response()->json(['data' => $data]);
    }

    /**
     * Kolom: id, nama_metode, harga
     */
    public function metodeKb(): JsonResponse
    {
        $data = MetodeKb::query()
            ->orderBy('nama_metode')
            ->get(['id', 'nama_metode', 'harga']);

        return response()->json(['data' => $data]);
    }

    /**
     * Kolom: id, nama_obat, harga_jual
     */
    public function obat(): JsonResponse
    {
        $data = Obat::query()
            ->orderBy('nama_obat')
            ->get(['id', 'nama_obat', 'harga_jual']);

        return response()->json(['data' => $data]);
    }
}