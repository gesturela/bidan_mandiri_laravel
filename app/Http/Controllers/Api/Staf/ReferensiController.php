<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Layanan;
use App\Models\Obat;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;

/**
 * Referensi dropdown (peran STAF)  ->  /api/staf/referensi/*
 *
 *   GET /referensi/layanan    form kunjungan (hanya layanan aktif)
 *   GET /referensi/obat       form pembelian obat & penyesuaian stok
 *   GET /referensi/supplier   form pembelian obat
 *
 * Read-only dan tanpa halaman: semua baris dikembalikan sekaligus, diurutkan
 * menurut nama, untuk mengisi dropdown.
 *
 * MODEL
 * Hanya memakai model yang sudah ada (Layanan, Obat, Supplier). Tidak ada
 * model baru dan tidak ada model yang diubah. Kueri lewat query builder milik
 * model (`Model::query()->toBase()`), sehingga tidak bergantung pada $fillable,
 * $casts, $hidden, maupun nama relasi di model. Semua kolom tabel dikirim
 * apa adanya agar bisa dibaca oleh LayananModel / ObatModel / SupplierModel
 * di Flutter (`fromJson`).
 *
 * BENTUK RESPONS (dibaca Flutter: ReferensiService)
 *   {"data": [ {...}, {...} ]}
 */
class ReferensiController extends Controller
{
    /** Layanan aktif (kolom: id, nama_layanan, tarif, aktif). */
    public function layanan(): JsonResponse
    {
        $data = Layanan::query()->toBase()
            ->where('aktif', 1)
            ->orderBy('nama_layanan')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $data]);
    }

    /** Semua obat (kolom: id, nama_obat, harga_jual). */
    public function obat(): JsonResponse
    {
        $data = Obat::query()->toBase()
            ->orderBy('nama_obat')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $data]);
    }

    /** Semua supplier (kolom: id, nama_supplier, no_hp, alamat). */
    public function supplier(): JsonResponse
    {
        $data = Supplier::query()->toBase()
            ->orderBy('nama_supplier')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $data]);
    }
}
