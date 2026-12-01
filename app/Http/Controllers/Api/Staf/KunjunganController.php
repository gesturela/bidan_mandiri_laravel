<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\KunjunganLayanan;
use App\Models\Layanan;
use App\Models\Pasien;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Kunjungan (peran Staf). Tanpa destroy: kunjungan dibatalkan lewat
 * KunjunganBatalController.
 */
class KunjunganController extends Controller
{
    private const STATUS = ['menunggu', 'dipanggil', 'diperiksa', 'selesai', 'batal'];
    private const BISA_DIUBAH = ['menunggu', 'dipanggil'];

    /**
     * GET /staf/kunjungan?page&cari&status&tanggal  (+ 'ringkasan' per status di root)
     * 'cari' mencocokkan nama pasien, no. HP, atau nomor antrian (bila berupa angka).
     */
    public function index(Request $request): JsonResponse
    {
        $filter = $request->validate([
            'page'    => ['sometimes', 'integer', 'min:1'],
            'cari'    => ['sometimes', 'nullable', 'string', 'max:100'],
            'status'  => ['sometimes', 'nullable', Rule::in(self::STATUS)],
            'tanggal' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $cari    = trim((string) ($filter['cari'] ?? ''));
        $status  = $filter['status'] ?? null;
        $tanggal = $filter['tanggal'] ?? null;

        // Filter cari & tanggal dipakai bersama oleh daftar dan ringkasan.
        $dasar = function () use ($cari, $tanggal): Builder {
            $query = Kunjungan::query()
                ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id');

            if ($tanggal) {
                $query->where('kunjungan.tanggal', $tanggal);
            }
            if ($cari !== '') {
                $query->where(function (Builder $q) use ($cari) {
                    $q->where('pasien.nama', 'like', "%{$cari}%")
                        ->orWhere('pasien.no_hp_pribadi', 'like', "%{$cari}%");
                    if (ctype_digit($cari)) {
                        $q->orWhere('kunjungan.no_antrian', (int) $cari);
                    }
                });
            }

            return $query;
        };

        $halaman = $dasar()
            ->select('kunjungan.*', 'pasien.nama as nama_pasien')
            ->when($status, fn (Builder $q) => $q->where('kunjungan.status', $status))
            ->orderByDesc('kunjungan.tanggal')
            ->orderBy('kunjungan.no_antrian')
            ->paginate(15)
            ->through(fn (Kunjungan $k) => $this->bentuk($k));

        $ringkasan = array_fill_keys(self::STATUS, 0);
        $hitung = $dasar()
            ->selectRaw('kunjungan.status as status, COUNT(*) as total')
            ->groupBy('kunjungan.status')
            ->pluck('total', 'status');
        foreach ($hitung as $namaStatus => $total) {
            $ringkasan[$namaStatus] = (int) $total;
        }

        return response()->json($halaman->toArray() + ['ringkasan' => $ringkasan]);
    }

    /** POST /staf/kunjungan  {pasien_id, kehamilan_id?, tanggal, layanan_ids[]} */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'pasien_id' => ['required', 'integer', Rule::exists('pasien', 'id')],

            // Kehamilan harus milik pasien ini dan masih aktif.
            'kehamilan_id' => [
                'nullable',
                'integer',
                Rule::exists('kehamilan', 'id')
                    ->where('pasien_id', $request->input('pasien_id'))
                    ->whereNull('tanggal_berakhir'),
            ],

            'tanggal' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:' . now()->toDateString(),
                'before_or_equal:' . now()->addDays(90)->toDateString(),
            ],

            'layanan_ids'   => ['required', 'array', 'min:1'],
            'layanan_ids.*' => ['integer', 'distinct', Rule::exists('layanan', 'id')->where('aktif', 1)],
        ], [
            'pasien_id.exists'        => 'Pasien tidak ditemukan.',
            'kehamilan_id.exists'     => 'Kehamilan tidak valid atau sudah berakhir.',
            'tanggal.after_or_equal'  => 'Tanggal kunjungan tidak boleh di masa lalu.',
            'tanggal.before_or_equal' => 'Tanggal kunjungan maksimal 90 hari ke depan.',
            'layanan_ids.required'    => 'Pilih minimal satu layanan.',
            'layanan_ids.min'         => 'Pilih minimal satu layanan.',
            'layanan_ids.*.exists'    => 'Layanan tidak ditemukan atau tidak aktif.',
            'layanan_ids.*.distinct'  => 'Layanan tidak boleh dipilih lebih dari sekali.',
        ]);
        if ($validator->fails()) {
            throw ValidationException::withMessages(
                $this->gabungkanKesalahanLayanan($validator->errors()->toArray())
            );
        }
        $data = $validator->validated();

        $sudahAda = Kunjungan::query()
            ->where('pasien_id', $data['pasien_id'])
            ->where('tanggal', $data['tanggal'])
            ->where('status', '!=', 'batal')
            ->exists();
        if ($sudahAda) {
            throw ValidationException::withMessages([
                'pasien_id' => 'Pasien sudah terdaftar pada tanggal tersebut.',
            ]);
        }

        $penggunaId = (int) $request->user()->id;

        $kunjungan = $this->denganUlang(fn () => DB::transaction(function () use ($data, $penggunaId) {
            $baru = new Kunjungan();
            $baru->forceFill([
                'pasien_id'        => $data['pasien_id'],
                'kehamilan_id'     => $data['kehamilan_id'] ?? null,
                'didaftarkan_oleh' => $penggunaId,
                'tanggal'          => $data['tanggal'],
                'no_antrian'       => $this->nomorBerikutnya($data['tanggal']),
                'status'           => 'menunggu',
            ])->save();

            // Tarif disalin ke kunjungan_layanan.harga (harga historis).
            $baris = Layanan::query()
                ->whereIn('id', $data['layanan_ids'])
                ->get(['id', 'tarif'])
                ->map(fn (Layanan $l) => [
                    'kunjungan_id' => $baru->id,
                    'layanan_id'   => $l->id,
                    'harga'        => $l->tarif,
                ])
                ->all();
            KunjunganLayanan::query()->insert($baris);

            return $baru->refresh();
        }));

        return response()->json([
            'message' => 'Kunjungan berhasil didaftarkan.',
            'data'    => $this->bentuk($kunjungan),
        ], 201);
    }

    /** GET /staf/kunjungan/{kunjungan} */
    public function show(Kunjungan $kunjungan): JsonResponse
    {
        return response()->json(['data' => $this->bentuk($kunjungan)]);
    }

    /** PUT /staf/kunjungan/{kunjungan}  {tanggal, kehamilan_id}  (hanya menunggu/dipanggil) */
    public function update(Request $request, Kunjungan $kunjungan): JsonResponse
    {
        $this->pastikanBisaDiubah($kunjungan);

        $tanggalAsli = $this->tanggalString($kunjungan->tanggal);

        $aturanTanggal = ['required', 'date_format:Y-m-d'];
        // Tanggal yang tidak diubah (walau sudah lewat) tetap diterima.
        if ($request->input('tanggal') !== $tanggalAsli) {
            $aturanTanggal[] = 'after_or_equal:' . now()->toDateString();
            $aturanTanggal[] = 'before_or_equal:' . now()->addDays(90)->toDateString();
        }

        $data = $request->validate([
            'tanggal' => $aturanTanggal,

            // Kehamilan aktif milik pasien ini, atau yang sudah terpasang sekarang.
            'kehamilan_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('kehamilan', 'id')
                    ->where('pasien_id', $kunjungan->pasien_id)
                    ->where(function ($q) use ($kunjungan) {
                        $q->whereNull('tanggal_berakhir');
                        if ($kunjungan->kehamilan_id !== null) {
                            $q->orWhere('id', $kunjungan->kehamilan_id);
                        }
                    }),
            ],
        ], [
            'tanggal.after_or_equal'  => 'Tanggal kunjungan tidak boleh di masa lalu.',
            'tanggal.before_or_equal' => 'Tanggal kunjungan maksimal 90 hari ke depan.',
            'kehamilan_id.exists'     => 'Kehamilan tidak valid atau sudah berakhir.',
        ]);

        if ($data['tanggal'] !== $tanggalAsli) {
            $bentrok = Kunjungan::query()
                ->where('pasien_id', $kunjungan->pasien_id)
                ->where('tanggal', $data['tanggal'])
                ->where('status', '!=', 'batal')
                ->whereKeyNot($kunjungan->getKey())
                ->exists();
            if ($bentrok) {
                throw ValidationException::withMessages([
                    'tanggal' => 'Pasien sudah terdaftar pada tanggal tersebut.',
                ]);
            }
        }

        $hasil = $this->denganUlang(fn () => DB::transaction(function () use ($kunjungan, $data, $tanggalAsli) {
            // Kunci & baca ulang: status bisa berubah sejak dicek di atas.
            $terbaru = Kunjungan::query()->lockForUpdate()->findOrFail($kunjungan->getKey());
            $this->pastikanBisaDiubah($terbaru);

            $isi = ['tanggal' => $data['tanggal']];
            // Tidak dikirim = tidak diubah; null = lepas kaitan kehamilan.
            if (array_key_exists('kehamilan_id', $data)) {
                $isi['kehamilan_id'] = $data['kehamilan_id'];
            }
            // Pindah tanggal = masuk antrean tanggal baru, nomor dibuat ulang.
            if ($data['tanggal'] !== $tanggalAsli) {
                $isi['no_antrian'] = $this->nomorBerikutnya($data['tanggal']);
            }

            $terbaru->forceFill($isi)->save();

            return $terbaru->refresh();
        }));

        return response()->json([
            'message' => 'Kunjungan berhasil diubah.',
            'data'    => $this->bentuk($hasil),
        ]);
    }

    // -------------------------------------------------------------------------
    // Fungsi bantu
    // -------------------------------------------------------------------------

    /**
     * Kesalahan per item ('layanan_ids.0', 'layanan_ids.2', ...) digabung ke kunci
     * 'layanan_ids' agar tampil di kolom layanan pada form Flutter
     * (kesalahanUntuk('layanan_ids')).
     *
     * @param  array<string, array<int, string>>  $kesalahan
     * @return array<string, array<int, string>>
     */
    private function gabungkanKesalahanLayanan(array $kesalahan): array
    {
        $hasil = [];
        foreach ($kesalahan as $kunci => $pesan) {
            $kunciBaru = str_starts_with($kunci, 'layanan_ids.') ? 'layanan_ids' : $kunci;
            $hasil[$kunciBaru] = array_values(array_unique(array_merge($hasil[$kunciBaru] ?? [], $pesan)));
        }

        return $hasil;
    }

    /** 409 bila status bukan menunggu/dipanggil. */
    private function pastikanBisaDiubah(Kunjungan $kunjungan): void
    {
        if (in_array($kunjungan->status, self::BISA_DIUBAH, true)) {
            return;
        }

        $pesan = $kunjungan->status === 'batal'
            ? 'Kunjungan ini sudah dibatalkan, jadi tidak dapat diubah.'
            : "Kunjungan yang berstatus {$kunjungan->status} tidak dapat diubah.";

        throw new HttpResponseException(response()->json(['message' => $pesan], 409));
    }

    /** Nomor antrian berikutnya per tanggal (kunjungan batal tetap memegang nomornya). */
    private function nomorBerikutnya(string $tanggal): int
    {
        return ((int) Kunjungan::query()->where('tanggal', $tanggal)->max('no_antrian')) + 1;
    }

    /** Ulangi bila UNIQUE (tanggal, no_antrian) bentrok karena dua pendaftaran bersamaan. */
    private function denganUlang(callable $operasi, int $percobaan = 3): mixed
    {
        for ($ke = 1; ; $ke++) {
            try {
                return $operasi();
            } catch (QueryException $e) {
                if ($ke >= $percobaan || (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
        }
    }

    private function tanggalString($nilai): string
    {
        return $nilai instanceof \DateTimeInterface
            ? $nilai->format('Y-m-d')
            : substr((string) $nilai, 0, 10);
    }

    /** Bentuk JSON kunjungan untuk KunjunganModel.fromJson (Flutter). */
    private function bentuk(Kunjungan $k): array
    {
        $waktu = fn ($v) => $v === null
            ? null
            : ($v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : (string) $v);

        // Daftar sudah JOIN pasien; endpoint lain mengambil namanya di sini.
        $nama = $k->getAttributes()['nama_pasien']
            ?? Pasien::query()->whereKey($k->pasien_id)->value('nama');

        return [
            'id'               => (int) $k->id,
            'pasien_id'        => (int) $k->pasien_id,
            'nama_pasien'      => $nama,
            'kehamilan_id'     => $k->kehamilan_id !== null ? (int) $k->kehamilan_id : null,
            'didaftarkan_oleh' => (int) $k->didaftarkan_oleh,
            'tanggal'          => $this->tanggalString($k->tanggal),
            'no_antrian'       => (int) $k->no_antrian,
            'status'           => $k->status,
            'waktu_dipanggil'  => $waktu($k->waktu_dipanggil),
            'waktu_selesai'    => $waktu($k->waktu_selesai),
        ];
    }
}