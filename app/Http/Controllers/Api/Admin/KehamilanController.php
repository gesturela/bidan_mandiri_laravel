<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Kehamilan;
use App\Models\Kunjungan;
use App\Models\Pasien;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * CRUD kehamilan untuk peran Admin.  Route:
 *   Route::apiResource('kehamilan', Admin\KehamilanController::class);
 *
 *   GET    /api/admin/kehamilan   ?page= &per_page= &search= &status=aktif|selesai &pasien_id=
 *   POST   /api/admin/kehamilan   pasien_id, hpht, kehamilan_ke, tanggal_berakhir?
 *   GET    /api/admin/kehamilan/{id}
 *   PUT    /api/admin/kehamilan/{id}   hpht, kehamilan_ke, tanggal_berakhir? (pasien tidak bisa diganti)
 *   DELETE /api/admin/kehamilan/{id}   409 bila sudah dipakai kunjungan
 *
 * Catatan:
 * - Hanya memakai model apa adanya (tanpa menambah method / relasi di model).
 *   Nama pasien diambil lewat JOIN pada query model Kehamilan.
 * - Parameter route sengaja bertipe string (bukan model binding) supaya pesan 404
 *   berbahasa Indonesia dan seragam dengan yang dibaca ApiException di Flutter.
 * - Bentuk respons daftar = paginate Laravel (current_page, last_page, per_page,
 *   total, data) sesuai ApiPage di Flutter.
 */
class KehamilanController extends Controller
{
    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $tabelPasien = (new Pasien())->getTable();
        $tabel = (new Kehamilan())->getTable();

        $input = $request->validate([
            'page'      => ['nullable', 'integer', 'min:1'],
            'per_page'  => ['nullable', 'integer', 'between:1,100'],
            'search'    => ['nullable', 'string', 'max:100'],
            'status'    => ['nullable', Rule::in(['aktif', 'selesai'])],
            'pasien_id' => ['nullable', 'integer', Rule::exists($tabelPasien, 'id')],
        ], [], [
            'pasien_id' => 'pasien',
        ]);

        $query = $this->queryDasar();

        if (!empty($input['pasien_id'])) {
            $query->where("$tabel.pasien_id", $input['pasien_id']);
        }

        if (($input['status'] ?? null) === 'aktif') {
            $query->whereNull("$tabel.tanggal_berakhir");
        } elseif (($input['status'] ?? null) === 'selesai') {
            $query->whereNotNull("$tabel.tanggal_berakhir");
        }

        if (isset($input['search']) && trim($input['search']) !== '') {
            $kata = addcslashes(trim($input['search']), '%_\\');
            $query->where("$tabelPasien.nama", 'like', '%' . $kata . '%');
        }

        $hasil = $query
            ->orderByDesc("$tabel.hpht")
            ->orderByDesc("$tabel.id")
            ->paginate((int) ($input['per_page'] ?? 15));

        $hasil->through(fn (Kehamilan $k) => $this->bentuk($k));

        return response()->json($hasil);
    }

    // -------------------------------------------------------------------------
    // STORE
    // -------------------------------------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $data = $this->validasi($request, null);

        $kehamilan = new Kehamilan();
        $kehamilan->pasien_id = $data['pasien_id'];
        $kehamilan->hpht = $data['hpht'];
        $kehamilan->kehamilan_ke = $data['kehamilan_ke'];
        $kehamilan->tanggal_berakhir = $data['tanggal_berakhir'] ?? null;
        $kehamilan->save();

        $baru = $this->cari($kehamilan->getKey());

        return response()->json([
            'status'  => true,
            'message' => 'Data kehamilan berhasil disimpan.',
            'data'    => $baru ? $this->bentuk($baru) : null,
        ], 201);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show(string $kehamilan): JsonResponse
    {
        $data = $this->cari($kehamilan);
        if ($data === null) {
            return $this->tidakDitemukan();
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data kehamilan ditemukan.',
            'data'    => $this->bentuk($data),
        ]);
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function update(Request $request, string $kehamilan): JsonResponse
    {
        $lama = Kehamilan::query()->find($kehamilan);
        if ($lama === null) {
            return $this->tidakDitemukan();
        }

        $data = $this->validasi($request, $lama);

        // pasien_id sengaja tidak diubah: kunjungan terikat ke (kehamilan, pasien).
        $lama->hpht = $data['hpht'];
        $lama->kehamilan_ke = $data['kehamilan_ke'];
        $lama->tanggal_berakhir = $data['tanggal_berakhir'] ?? null;
        $lama->save();

        $baru = $this->cari($lama->getKey());

        return response()->json([
            'status'  => true,
            'message' => 'Data kehamilan berhasil diperbarui.',
            'data'    => $baru ? $this->bentuk($baru) : null,
        ]);
    }

    // -------------------------------------------------------------------------
    // DESTROY
    // -------------------------------------------------------------------------

    public function destroy(string $kehamilan): JsonResponse
    {
        $data = Kehamilan::query()->find($kehamilan);
        if ($data === null) {
            return $this->tidakDitemukan();
        }

        $pesanKonflik = 'Kehamilan ini sudah dipakai pada kunjungan, sehingga tidak dapat dihapus.';

        if (Kunjungan::query()->where('kehamilan_id', $data->getKey())->exists()) {
            return response()->json(['status' => false, 'message' => $pesanKonflik], 409);
        }

        try {
            Kehamilan::query()->whereKey($data->getKey())->delete();
        } catch (QueryException $e) {
            // 23000 = pelanggaran foreign key (dipakai tabel lain)
            if ((string) $e->getCode() === '23000') {
                return response()->json(['status' => false, 'message' => $pesanKonflik], 409);
            }
            throw $e;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Data kehamilan berhasil dihapus.',
        ]);
    }

    // =========================================================================
    // FUNGSI BANTU
    // =========================================================================

    /** Query kehamilan + nama pasien (JOIN, tanpa relasi di model). */
    private function queryDasar(): Builder
    {
        $tabel = (new Kehamilan())->getTable();
        $tabelPasien = (new Pasien())->getTable();

        return Kehamilan::query()
            ->join($tabelPasien, "$tabelPasien.id", '=', "$tabel.pasien_id")
            ->select("$tabel.*", "$tabelPasien.nama as nama_pasien");
    }

    private function cari(mixed $id): ?Kehamilan
    {
        $tabel = (new Kehamilan())->getTable();

        return $this->queryDasar()->where("$tabel.id", $id)->first();
    }

    /** Bentuk JSON satu kehamilan. Tanggal selalu 'Y-m-d' (aman dari geser zona waktu). */
    private function bentuk(Kehamilan $k): array
    {
        return [
            'id'               => (int) $k->id,
            'pasien_id'        => (int) $k->pasien_id,
            'nama_pasien'      => $k->getAttribute('nama_pasien'),
            'hpht'             => $this->tanggal($k->hpht),
            'kehamilan_ke'     => (int) $k->kehamilan_ke,
            'tanggal_berakhir' => $this->tanggal($k->tanggal_berakhir),
        ];
    }

    private function tanggal(mixed $nilai): ?string
    {
        if ($nilai === null || $nilai === '') {
            return null;
        }

        return Carbon::parse($nilai)->toDateString();
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Data kehamilan tidak ditemukan.',
        ], 404);
    }

    /**
     * Validasi store (lama = null) dan update (lama = data yang diubah).
     * Mengembalikan data tervalidasi, atau melempar ValidationException (422).
     */
    private function validasi(Request $request, ?Kehamilan $lama): array
    {
        $tabelPasien = (new Pasien())->getTable();

        $aturan = [
            'hpht'             => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'kehamilan_ke'     => ['required', 'integer', 'between:1,20'],
            'tanggal_berakhir' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:hpht'],
        ];
        if ($lama === null) {
            $aturan['pasien_id'] = ['required', 'integer', Rule::exists($tabelPasien, 'id')];
        }

        $pesan = [
            'required'                        => ':attribute wajib diisi.',
            'integer'                         => ':attribute harus berupa angka.',
            'between'                         => ':attribute harus antara :min sampai :max.',
            'date_format'                     => ':attribute harus berformat tahun-bulan-tanggal.',
            'hpht.before_or_equal'            => 'HPHT tidak boleh melebihi hari ini.',
            'tanggal_berakhir.after_or_equal' => 'Tanggal berakhir tidak boleh sebelum HPHT.',
            'exists'                          => ':attribute tidak ditemukan.',
        ];

        $atribut = [
            'pasien_id'        => 'Pasien',
            'hpht'             => 'HPHT',
            'kehamilan_ke'     => 'Kehamilan ke-',
            'tanggal_berakhir' => 'Tanggal berakhir',
        ];

        $validator = Validator::make($request->all(), $aturan, $pesan, $atribut);

        // Aturan data: tidak boleh ada gravida kembar, dan satu pasien hanya
        // boleh punya satu kehamilan yang masih berjalan.
        $validator->after(function ($v) use ($request, $lama) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $pasienId = $lama ? $lama->pasien_id : (int) $request->input('pasien_id');

            $lain = Kehamilan::query()->where('pasien_id', $pasienId);
            if ($lama) {
                $lain->whereKeyNot($lama->getKey());
            }

            $ke = (int) $request->input('kehamilan_ke');
            if ((clone $lain)->where('kehamilan_ke', $ke)->exists()) {
                $v->errors()->add('kehamilan_ke', "Pasien ini sudah memiliki data kehamilan ke-$ke.");
            }

            if (!$request->filled('tanggal_berakhir')
                && (clone $lain)->whereNull('tanggal_berakhir')->exists()) {
                $v->errors()->add(
                    'tanggal_berakhir',
                    'Pasien ini masih memiliki kehamilan yang berjalan. Isi tanggal berakhir bila sudah bersalin.'
                );
            }
        });

        return $validator->validate();
    }
}
