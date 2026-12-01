<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Pemeriksaan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pemeriksaan (rekam medis) - peran BIDAN.
 *
 *   GET   /api/bidan/pemeriksaan        index  (berhalaman, ?page=&search=&status=&tanggal=&per_page=)
 *   POST  /api/bidan/pemeriksaan        store
 *   GET   /api/bidan/pemeriksaan/{id}   show
 *   PUT   /api/bidan/pemeriksaan/{id}   update (kunjungan_id tidak bisa diganti)
 *
 * Tanpa destroy: rekam medis tidak boleh dihapus.
 * Aksi "selesai" ada di PemeriksaanSelesaiController.
 *
 * Setiap baris dikirim datar (flat): kolom tabel pemeriksaan + hasil join
 * nama_pasien, pasien_id, tanggal_kunjungan, no_antrian, status_kunjungan
 * (dibaca Flutter lewat PemeriksaanModel).
 */
class PemeriksaanController extends Controller
{
    /** Status kunjungan yang boleh dibuatkan pemeriksaan. */
    private const STATUS_BISA_DIPERIKSA = ['dipanggil', 'diperiksa'];

    // -------------------------------------------------------------------------
    // INDEX
    // -------------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search'   => ['nullable', 'string', 'max:100'],
            'status'   => ['nullable', Rule::in(['menunggu', 'dipanggil', 'diperiksa', 'selesai', 'batal'])],
            'tanggal'  => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->queryDasar()->orderByDesc('kunjungan.tanggal')
            ->orderByDesc('pemeriksaan.id');

        if (!empty($data['search'])) {
            $kata = $data['search'];
            $query->where(function ($q) use ($kata) {
                $q->where('pasien.nama', 'like', "%{$kata}%")
                    ->orWhere('kunjungan.no_antrian', 'like', "%{$kata}%")
                    ->orWhere('pemeriksaan.diagnosa', 'like', "%{$kata}%");
            });
        }
        if (!empty($data['status'])) {
            $query->where('kunjungan.status', $data['status']);
        }
        if (!empty($data['tanggal'])) {
            $query->whereDate('kunjungan.tanggal', $data['tanggal']);
        }

        $hasil = $query->paginate($data['per_page'] ?? 15);

        return response()->json([
            'status' => true,
            'data'   => $hasil->items(),
            'meta'   => [
                'current_page' => $hasil->currentPage(),
                'last_page'    => $hasil->lastPage(),
                'per_page'     => $hasil->perPage(),
                'total'        => $hasil->total(),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // STORE
    // -------------------------------------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            array_merge(
                ['kunjungan_id' => [
                    'required', 'integer',
                    Rule::exists((new Kunjungan)->getTable(), 'id'),
                    Rule::unique((new Pemeriksaan)->getTable(), 'kunjungan_id'),
                ]],
                $this->aturanIsi(true)
            ),
            [
                'kunjungan_id.required' => 'Pilih kunjungan pasien yang akan diperiksa.',
                'kunjungan_id.exists'   => 'Kunjungan tidak ditemukan.',
                'kunjungan_id.unique'   => 'Kunjungan ini sudah memiliki pemeriksaan.',
            ]
        );
        $this->validasiTekananDarah($data);

        $id = DB::transaction(function () use ($request, $data) {
            // Kunci baris kunjungan agar dua pemeriksaan tidak dibuat bersamaan.
            $kunjungan = Kunjungan::query()->lockForUpdate()->findOrFail($data['kunjungan_id']);

            if (!in_array($kunjungan->status, self::STATUS_BISA_DIPERIKSA, true)) {
                throw ValidationException::withMessages([
                    'kunjungan_id' => 'Hanya kunjungan berstatus dipanggil atau diperiksa yang bisa diperiksa.',
                ]);
            }

            $pemeriksaan = new Pemeriksaan();
            $pemeriksaan->forceFill($this->isiKolom($data) + [
                'kunjungan_id'   => $kunjungan->id,
                'diperiksa_oleh' => $request->user()->id, // bidan yang login
            ])->save();

            // Pasien sedang diperiksa.
            if ($kunjungan->status !== 'diperiksa') {
                $kunjungan->forceFill(['status' => 'diperiksa'])->save();
            }

            return $pemeriksaan->id;
        });

        return response()->json([
            'status'  => true,
            'message' => 'Pemeriksaan berhasil ditambahkan.',
            'data'    => $this->ambilSatu($id),
        ], 201);
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show(string $pemeriksaan): JsonResponse
    {
        $baris = $this->ambilSatu((int) $pemeriksaan);
        if ($baris === null) {
            return $this->tidakDitemukan();
        }

        return response()->json(['status' => true, 'data' => $baris]);
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function update(Request $request, string $pemeriksaan): JsonResponse
    {
        $model = Pemeriksaan::query()->find((int) $pemeriksaan);
        if ($model === null) {
            return $this->tidakDitemukan();
        }

        // Kunjungan tidak boleh diganti (1 kunjungan = 1 pemeriksaan).
        if ($request->has('kunjungan_id')
            && (int) $request->input('kunjungan_id') !== (int) $model->kunjungan_id) {
            throw ValidationException::withMessages([
                'kunjungan_id' => 'Kunjungan pada pemeriksaan tidak dapat diganti.',
            ]);
        }

        $data = $request->validate($this->aturanIsi(false));
        $this->validasiTekananDarah($data, $model);

        // Pemeriksaan pada kunjungan yang sudah selesai / batal dikunci.
        $status = Kunjungan::query()->whereKey($model->kunjungan_id)->value('status');
        if (in_array($status, ['selesai', 'batal'], true)) {
            return response()->json([
                'status'  => false,
                'message' => "Pemeriksaan tidak dapat diubah karena kunjungan sudah {$status}.",
            ], 409);
        }

        $model->forceFill($this->isiKolom($data, $request))->save();

        return response()->json([
            'status'  => true,
            'message' => 'Pemeriksaan berhasil diperbarui.',
            'data'    => $this->ambilSatu($model->id),
        ]);
    }

    // =========================================================================
    // FUNGSI BANTU
    // =========================================================================

    /**
     * Aturan kolom isian. Batas angka sama dengan validasi di Flutter:
     * berat 2-300 kg, tinggi 30-250 cm, sistolik 50-300, diastolik 30-200.
     * Saat update (PUT) kolom yang tidak dikirim tidak diubah ('sometimes').
     */
    private function aturanIsi(bool $baru): array
    {
        $pembuka = $baru ? ['nullable'] : ['sometimes', 'nullable'];

        return [
            'berat_badan_kg'     => array_merge($pembuka, ['numeric', 'between:2,300', 'decimal:0,2']),
            'tinggi_badan_cm'    => array_merge($pembuka, ['numeric', 'between:30,250', 'decimal:0,1']),
            'tekanan_sistolik'   => array_merge($pembuka, ['integer', 'between:50,300']),
            'tekanan_diastolik'  => array_merge($pembuka, ['integer', 'between:30,200']),
            'keluhan_utama'      => array_merge($pembuka, ['string', 'max:5000']),
            'riwayat_sakit'      => array_merge($pembuka, ['string', 'max:5000']),
            'diagnosa'           => array_merge($pembuka, ['string', 'max:5000']),
            'kontrol_berikutnya' => array_merge($pembuka, ['date_format:Y-m-d']),
        ];
    }

    /**
     * Tekanan darah: sistolik & diastolik diisi bersamaan, sistolik > diastolik.
     * Pada update, nilai yang tidak dikirim diambil dari data tersimpan.
     */
    private function validasiTekananDarah(array $data, ?Pemeriksaan $lama = null): void
    {
        $sis = array_key_exists('tekanan_sistolik', $data) ? $data['tekanan_sistolik'] : $lama?->tekanan_sistolik;
        $dia = array_key_exists('tekanan_diastolik', $data) ? $data['tekanan_diastolik'] : $lama?->tekanan_diastolik;

        $galat = [];
        if ($sis !== null && $dia === null) {
            $galat['tekanan_diastolik'] = 'Isi juga diastolik (angka bawah).';
        } elseif ($dia !== null && $sis === null) {
            $galat['tekanan_sistolik'] = 'Isi juga sistolik (angka atas).';
        } elseif ($sis !== null && $dia !== null && (int) $sis <= (int) $dia) {
            $galat['tekanan_sistolik'] = 'Sistolik harus lebih besar dari diastolik.';
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }
    }

    /**
     * Mengambil hanya kolom isian yang boleh ditulis. Pada update, hanya
     * kolom yang benar-benar dikirim yang dimasukkan. String kosong -> null.
     */
    private function isiKolom(array $data, ?Request $request = null): array
    {
        $boleh = [
            'berat_badan_kg', 'tinggi_badan_cm', 'tekanan_sistolik',
            'tekanan_diastolik', 'keluhan_utama', 'riwayat_sakit',
            'diagnosa', 'kontrol_berikutnya',
        ];

        $hasil = [];
        foreach ($boleh as $kolom) {
            if (!array_key_exists($kolom, $data)) {
                continue;
            }
            $nilai = $data[$kolom];
            if (is_string($nilai)) {
                $nilai = trim($nilai);
                if ($nilai === '') {
                    $nilai = null;
                }
            }
            $hasil[$kolom] = $nilai;
        }
        return $hasil;
    }

    /** Query dasar: pemeriksaan + kunjungan + pasien (satu baris datar). */
    private function queryDasar()
    {
        $tPem = (new Pemeriksaan)->getTable();
        $tKun = (new Kunjungan)->getTable();
        $tPas = (new Pasien)->getTable();

        return Pemeriksaan::query()
            ->join($tKun, 'kunjungan.id', '=', 'pemeriksaan.kunjungan_id')
            ->join($tPas, 'pasien.id', '=', 'kunjungan.pasien_id')
            ->select([
                'pemeriksaan.*',
                'pasien.id as pasien_id',
                'pasien.nama as nama_pasien',
                'kunjungan.tanggal as tanggal_kunjungan',
                'kunjungan.no_antrian as no_antrian',
                'kunjungan.status as status_kunjungan',
            ]);
    }

    /** Satu baris datar berdasarkan id pemeriksaan, atau null. */
    private function ambilSatu(int $id): ?array
    {
        $baris = $this->queryDasar()->where('pemeriksaan.id', $id)->first();
        return $baris?->toArray();
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => 'Pemeriksaan tidak ditemukan.',
        ], 404);
    }
}
