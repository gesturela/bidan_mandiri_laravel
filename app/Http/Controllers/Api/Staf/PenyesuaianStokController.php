<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Obat;
use App\Models\PenyesuaianStok;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penyesuaian stok (peran staf).
 * Log audit: hanya index, store, show. Tidak ada update / destroy.
 */
class PenyesuaianStokController extends Controller
{
    /**
     * GET /api/staf/penyesuaian-stok?page=&search=
     * Respons: paginate Laravel (data + current_page, last_page, per_page, total di root).
     */
    public function index(Request $request)
    {
        $query = PenyesuaianStok::query();

        $cari = trim((string) $request->query('search', ''));
        if ($cari !== '') {
            $query->where(function ($q) use ($cari) {
                $q->where('alasan', 'like', "%{$cari}%")
                  ->orWhereIn('obat_id', Obat::query()
                      ->where('nama_obat', 'like', "%{$cari}%")
                      ->select('id'));
            });
        }

        return $query
            ->orderByDesc('waktu')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (PenyesuaianStok $item) => $this->format($item));
    }

    /**
     * GET /api/staf/penyesuaian-stok/{penyesuaian_stok}
     * Respons: {"data": {...}}  (404 otomatis bila id tidak ada)
     */
    public function show(PenyesuaianStok $penyesuaian_stok): JsonResponse
    {
        return response()->json([
            'data' => $this->format($penyesuaian_stok),
        ]);
    }

    /**
     * POST /api/staf/penyesuaian-stok
     * Body: { obat_id, jumlah (bertanda, tidak boleh 0), alasan }
     * dicatat_oleh dari token login, waktu diisi server.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'obat_id' => ['required', 'integer', 'exists:obat,id'],
            'jumlah'  => ['required', 'integer', 'not_in:0'],
            'alasan'  => ['required', 'string', 'max:255'],
        ], [
            'obat_id.required' => 'Obat wajib dipilih.',
            'obat_id.exists'   => 'Obat tidak ditemukan.',
            'jumlah.required'  => 'Jumlah wajib diisi.',
            'jumlah.integer'   => 'Jumlah harus berupa angka bulat.',
            'jumlah.not_in'    => 'Jumlah tidak boleh 0.',
            'alasan.required'  => 'Alasan wajib diisi.',
            'alasan.max'       => 'Alasan maksimal 255 karakter.',
        ]);

        // Diisi lewat properti (bukan create()) agar tidak bergantung pada $fillable model.
        $item = new PenyesuaianStok();
        $item->obat_id      = $data['obat_id'];
        $item->dicatat_oleh = $request->user()->id;
        $item->jumlah       = $data['jumlah'];
        $item->alasan       = trim($data['alasan']);
        $item->waktu        = now();
        $item->save();

        return response()->json([
            'status'  => true,
            'message' => 'Penyesuaian stok berhasil dicatat.',
            'data'    => $this->format($item->refresh()),
        ], 201);
    }

    /**
     * Bentuk JSON yang dibaca PenyesuaianStokModel.fromJson di Flutter.
     */
    private function format(PenyesuaianStok $item): array
    {
        $waktu = $item->waktu instanceof \DateTimeInterface
            ? $item->waktu->format('Y-m-d H:i:s')
            : $item->waktu;

        return [
            'id'           => $item->id,
            'obat_id'      => $item->obat_id,
            'dicatat_oleh' => $item->dicatat_oleh,
            'jumlah'       => (int) $item->jumlah,
            'alasan'       => $item->alasan,
            'waktu'        => $waktu,
        ];
    }
}
