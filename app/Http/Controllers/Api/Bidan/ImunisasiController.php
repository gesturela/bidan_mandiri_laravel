<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\JenisImunisasi;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PemberianImunisasi;
use App\Models\Pemeriksaan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pemberian imunisasi (Bidan)  ->  /api/bidan/imunisasi
 * Key gabungan (pemeriksaan_id, jenis_imunisasi_id) dikirim lewat query/body.
 */
class ImunisasiController extends Controller
{
    // GET /imunisasi?pemeriksaan_id=&search=&page=&per_page=
    public function index(Request $request)
    {
        $data = $request->validate([
            'pemeriksaan_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = $this->kueri();

        if (!empty($data['pemeriksaan_id'])) {
            $query->where('pi.pemeriksaan_id', $data['pemeriksaan_id']);
        }

        if (!empty($data['search'])) {
            $kata = '%' . $data['search'] . '%';
            $query->where(fn ($w) => $w->where('p.nama', 'like', $kata)
                ->orWhere('j.nama_imunisasi', 'like', $kata));
        }

        return response()->json(
            $query->orderByDesc('k.tanggal')
                ->orderByDesc('pi.id')
                ->paginate(min((int) ($data['per_page'] ?? 10), 100))
                ->withQueryString()
                ->through(fn ($r) => $this->bentuk($r))
        );
    }

    // POST /imunisasi
    public function store(Request $request)
    {
        $data = $request->validate([
            'pemeriksaan_id' => ['required', 'integer', 'exists:pemeriksaan,id'],
            'jenis_imunisasi_id' => [
                'required', 'integer', 'exists:jenis_imunisasi,id',
                Rule::unique('pemberian_imunisasi', 'jenis_imunisasi_id')
                    ->where('pemeriksaan_id', $request->input('pemeriksaan_id')),
            ],
            'dosis_ke' => ['required', 'integer', 'min:1', 'max:255'],
            'harga' => ['required', 'numeric', 'min:0'],
        ], [
            'jenis_imunisasi_id.unique' => 'Jenis imunisasi ini sudah dicatat pada pemeriksaan tersebut.',
        ]);

        $item = new PemberianImunisasi();
        $item->timestamps = false;
        $item->forceFill($data)->save();

        return response()->json([
            'status' => true,
            'message' => 'Data imunisasi berhasil ditambahkan.',
            'data' => $this->ambil($data['pemeriksaan_id'], $data['jenis_imunisasi_id']),
        ], 201);
    }

    // GET /imunisasi/detail?pemeriksaan_id=&jenis_imunisasi_id=
    public function show(Request $request)
    {
        $kunci = $this->kunci($request);
        $detail = $this->ambil($kunci['pemeriksaan_id'], $kunci['jenis_imunisasi_id']);

        if ($detail === null) {
            return $this->tidakAda();
        }

        return response()->json(['status' => true, 'data' => $detail]);
    }

    // PUT /imunisasi/detail?pemeriksaan_id=&jenis_imunisasi_id=   (body: dosis_ke, harga)
    public function update(Request $request)
    {
        $kunci = $this->kunci($request);
        $item = $this->cari($kunci);

        if ($item === null) {
            return $this->tidakAda();
        }

        $data = $request->validate([
            'dosis_ke' => ['required', 'integer', 'min:1', 'max:255'],
            'harga' => ['required', 'numeric', 'min:0'],
        ]);

        $item->timestamps = false;
        $item->forceFill($data)->save();

        return response()->json([
            'status' => true,
            'message' => 'Data imunisasi berhasil diperbarui.',
            'data' => $this->ambil($kunci['pemeriksaan_id'], $kunci['jenis_imunisasi_id']),
        ]);
    }

    // DELETE /imunisasi/detail?pemeriksaan_id=&jenis_imunisasi_id=
    public function destroy(Request $request)
    {
        $item = $this->cari($this->kunci($request));

        if ($item === null) {
            return $this->tidakAda();
        }

        $item->delete();

        return response()->json([
            'status' => true,
            'message' => 'Data imunisasi berhasil dihapus.',
        ]);
    }

    // -------------------------------------------------------------------------

    /** Validasi key gabungan dari query string. */
    private function kunci(Request $request): array
    {
        return $request->validate([
            'pemeriksaan_id' => ['required', 'integer'],
            'jenis_imunisasi_id' => ['required', 'integer'],
        ]);
    }

    /** Join ke pasien & jenis imunisasi (nama_pasien, nama_imunisasi, tanggal). */
    private function kueri()
    {
        return PemberianImunisasi::query()
            ->from((new PemberianImunisasi())->getTable() . ' as pi')
            ->join((new Pemeriksaan())->getTable() . ' as pe', 'pe.id', '=', 'pi.pemeriksaan_id')
            ->join((new Kunjungan())->getTable() . ' as k', 'k.id', '=', 'pe.kunjungan_id')
            ->join((new Pasien())->getTable() . ' as p', 'p.id', '=', 'k.pasien_id')
            ->join((new JenisImunisasi())->getTable() . ' as j', 'j.id', '=', 'pi.jenis_imunisasi_id')
            ->select([
                'pi.id', 'pi.pemeriksaan_id', 'pi.jenis_imunisasi_id',
                'pi.dosis_ke', 'pi.harga',
                'p.nama as nama_pasien', 'j.nama_imunisasi', 'k.tanggal',
            ]);
    }

    private function ambil($pemeriksaanId, $jenisId): ?array
    {
        $r = $this->kueri()
            ->where('pi.pemeriksaan_id', $pemeriksaanId)
            ->where('pi.jenis_imunisasi_id', $jenisId)
            ->first();

        return $r ? $this->bentuk($r) : null;
    }

    /** Model polos untuk ubah / hapus, dicari dengan KEDUA key. */
    private function cari(array $kunci): ?PemberianImunisasi
    {
        return PemberianImunisasi::query()
            ->where('pemeriksaan_id', $kunci['pemeriksaan_id'])
            ->where('jenis_imunisasi_id', $kunci['jenis_imunisasi_id'])
            ->first();
    }

    private function bentuk($r): array
    {
        return [
            'id' => (int) $r->id,
            'pemeriksaan_id' => (int) $r->pemeriksaan_id,
            'jenis_imunisasi_id' => (int) $r->jenis_imunisasi_id,
            'dosis_ke' => (int) $r->dosis_ke,
            'harga' => (float) $r->harga,
            'nama_pasien' => $r->nama_pasien,
            'nama_imunisasi' => $r->nama_imunisasi,
            'tanggal' => $r->tanggal,
        ];
    }

    private function tidakAda()
    {
        return response()->json([
            'status' => false,
            'message' => 'Data imunisasi tidak ditemukan.',
        ], 404);
    }
}
