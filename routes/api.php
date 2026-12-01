<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Admin;
use App\Http\Controllers\Api\Bidan;
use App\Http\Controllers\Api\Staf;
use App\Http\Controllers\Api\Owner;

/*
|==========================================================================
| KONVENSI
|==========================================================================
| 1 resource = 1 folder halaman Flutter (tanpa subfolder):
|
|   index   -> index.dart    (tombol hapus di sini bila ada destroy)
|   store   -> create.dart
|   show    -> detail.dart
|   update  -> edit.dart
|
| Pemisahan controller:
| - Resource controller HANYA berisi method CRUD (index, store, show, update, destroy).
| - Setiap endpoint di luar CRUD (aksi, laporan, riwayat, stok, dll.) adalah
|   controller sendiri berisi satu method __invoke, bukan method tambahan di
|   controller resource.
| - Logika panjang di store/update (hitung total, nomor antrian, stok, dll.)
|   dipindah ke class Action/Service, bukan ditulis di controller.
|
| Resource turunan & key gabungan (HALAMAN MANDIRI, tanpa nested route):
| - Resource turunan (alergi, resep, imunisasi, layanan kunjungan, kb) punya
|   controller & folder halaman sendiri. Parent TIDAK ada di URL: dikirim lewat
|   query (GET/DELETE) atau body (POST/PUT) dan wajib divalidasi
|   (exists:pasien,id dst.) oleh FormRequest.
| - Pola URL (contoh alergi):
|       GET    /alergi?pasien_id=                       index
|       POST   /alergi                                  store   (body: pasien_id, nama_alergi, ...)
|       GET    /alergi/detail?pasien_id=&nama_alergi=   show
|       PUT    /alergi/detail?pasien_id=&nama_alergi=   update
|       DELETE /alergi/detail?pasien_id=&nama_alergi=   destroy
| - Tabel dengan primary key gabungan:
|       alergi_pasien         (pasien_id, nama_alergi)              -> /alergi
|       resep_obat            (pemeriksaan_id, obat_id)             -> /resep
|       pemberian_imunisasi   (pemeriksaan_id, jenis_imunisasi_id)  -> /imunisasi
|       kunjungan_layanan     (kunjungan_id, layanan_id)            -> /kunjungan-layanan
|       pelayanan_kb          (pemeriksaan_id) 1:1                  -> /kb
|   Karena parent tidak ada di route, controller wajib mencari child dengan
|   KEDUA key (where pasien_id + nama_alergi) dan mengembalikan 404 bila tidak ada.
| - Riwayat & struk juga halaman mandiri: /riwayat-pasien?pasien_id= dan
|   /struk?transaksi_id= (single-action controller).
| - Aksi pada satu entitas (aktif, batal, selesai, panggil, reset-password)
|   tetap /{entitas}/{id}/{aksi}: itu bukan resource turunan.
| - detail_pembelian_obat & detail_transaksi tidak punya route sendiri;
|   dikirim/dibaca bersama header (pembelian_obat / transaksi).
|
|==========================================================================
| MATRIKS AKSES PER PERAN
|==========================================================================
| Resource            admin        bidan                staf                 owner
| ------------------  -----------  -------------------  -------------------  -------
| peran               CRUD         -                    -                    -
| pengguna            CRUD+aktif   -                    -                    -
|                     +reset-pw
| layanan             CRUD+aktif   ref                  ref                  -
| jenis_imunisasi     CRUD         ref                  -                    -
| metode_kb           CRUD         ref                  -                    -
| obat / stok         CRUD / R     ref                  CRUD / R             laporan
| supplier            CRUD         -                    CRUD (+ref)          laporan
| pasien              CRUD         R U                  CRUD                 laporan
| alergi_pasien       CRUD         CRUD                 CRUD                 -
| kehamilan           CRUD         CRUD+selesai         CRU                  laporan
| kunjungan           R            R (antrian/riwayat)  CRU+batal            laporan
| kunjungan_layanan   -            -                    C D                  -
| pemeriksaan         R            CRU+selesai          -                    laporan
| resep_obat          -            CRUD                 -                    -
| pemberian_imunisasi -            CRUD                 -                    laporan
| pelayanan_kb        -            CRUD                 -                    laporan
| transaksi           R            -                    CR+batal+struk       laporan
| pembelian_obat      R            -                    CRUD                 laporan
| penyesuaian_stok    R            -                    CR                   laporan
|
| C=create R=read U=update D=delete ref=data dropdown read-only
|==========================================================================
*/

/*
|==========================================================================
| PUBLIK
|==========================================================================
*/
// Dibatasi 5x percobaan per menit per IP untuk mencegah brute force
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

/*
|==========================================================================
| WAJIB LOGIN (token valid & akun aktif)
|==========================================================================
*/
Route::middleware(['auth:sanctum', 'auth.filter'])->group(function () {

    // Sesi & profil (semua peran)
    Route::post('/logout', [AuthController::class, 'logout']);

    /*
    |----------------------------------------------------------------------
    | 1. ADMIN  ->  /api/admin/*
    |----------------------------------------------------------------------
    */
    Route::middleware('role.filter:admin')->prefix('admin')->name('admin.')->group(function () {

        Route::get('/dashboard', [Admin\DashboardController::class, 'index']);

        // --- Akun ---
        // Master data: CRUD penuh. Pengaman di controller:
        //  - peran bawaan (admin, bidan, staf, owner) tidak boleh dihapus / diganti nama
        //    (nama dipakai langsung oleh role.filter & router Flutter) -> 403/422
        //  - peran yang masih dipakai pengguna tidak boleh dihapus -> 409
        Route::apiResource('peran', Admin\PeranController::class);

        // Pengguna yang sudah punya riwayat (kunjungan/transaksi/dst.) tidak bisa
        // dihapus karena FK; controller mengembalikan 409 -> arahkan ke nonaktifkan.
        Route::apiResource('pengguna', Admin\PenggunaController::class);
        Route::patch('/pengguna/{pengguna}/aktif',          Admin\PenggunaAktifController::class);
        Route::patch('/pengguna/{pengguna}/reset-password', Admin\PenggunaResetPasswordController::class);

        // --- Master data (CRUD penuh) ---
        Route::apiResource('layanan', Admin\LayananController::class);
        Route::patch('/layanan/{layanan}/aktif', Admin\LayananAktifController::class);

        Route::apiResource('jenis-imunisasi', Admin\JenisImunisasiController::class)
            ->parameters(['jenis-imunisasi' => 'jenis_imunisasi']);
        Route::apiResource('metode-kb', Admin\MetodeKbController::class)
            ->parameters(['metode-kb' => 'metode_kb']);

        Route::apiResource('obat', Admin\ObatController::class);
        Route::get('/obat-stok', Admin\ObatStokController::class);
        Route::apiResource('supplier', Admin\SupplierController::class);

        // // --- Data pasien ---
        Route::apiResource('pasien', Admin\PasienController::class);
        Route::get('/riwayat-pasien', Admin\RiwayatPasienController::class);   // ?pasien_id=

        // Alergi pasien  ?pasien_id=
        // key gabungan (pasien_id, nama_alergi) -> halaman mandiri; parent lewat query/body, bukan URL.
        Route::controller(Admin\AlergiPasienController::class)->prefix('alergi')->group(function () {
            Route::get('/',        'index');
            Route::post('/',       'store');
            Route::get('/detail',  'show');
            Route::put('/detail',  'update');
            Route::delete('/detail', 'destroy');
        });

        Route::apiResource('kehamilan', Admin\KehamilanController::class);   // index: ?pasien_id=

        // // --- Pengawasan data transaksional (read-only) ---
        Route::apiResource('kunjungan', Admin\KunjunganController::class)
            ->only(['index', 'show']);
        Route::apiResource('pemeriksaan', Admin\PemeriksaanController::class)
            ->only(['index', 'show']);
        Route::apiResource('transaksi', Admin\TransaksiController::class)
            ->only(['index', 'show']);
        Route::apiResource('pembelian-obat', Admin\PembelianObatController::class)
            ->only(['index', 'show'])
            ->parameters(['pembelian-obat' => 'pembelian_obat']);
        Route::apiResource('penyesuaian-stok', Admin\PenyesuaianStokController::class)
            ->only(['index', 'show'])
            ->parameters(['penyesuaian-stok' => 'penyesuaian_stok']);
    });

    // /*
    // |----------------------------------------------------------------------
    // | 2. BIDAN  ->  /api/bidan/*
    // |----------------------------------------------------------------------
    // */
    // Route::middleware('role.filter:bidan')->prefix('bidan')->name('bidan.')->group(function () {

    //     Route::get('/dashboard', [Bidan\DashboardController::class, 'index']);

    //     // Referensi dropdown (read-only, tanpa halaman)
    //     Route::get('/referensi/layanan',         [Bidan\ReferensiController::class, 'layanan']);
    //     Route::get('/referensi/jenis-imunisasi', [Bidan\ReferensiController::class, 'jenisImunisasi']);
    //     Route::get('/referensi/metode-kb',       [Bidan\ReferensiController::class, 'metodeKb']);
    //     Route::get('/referensi/obat',            [Bidan\ReferensiController::class, 'obat']);

    //     // --- Antrian & riwayat ---
    //     Route::apiResource('antrian', Bidan\AntrianController::class)
    //         ->only(['index', 'show'])
    //         ->parameters(['antrian' => 'kunjungan']);
    //     Route::patch('/antrian/{kunjungan}/panggil', Bidan\AntrianPanggilController::class);

    //     Route::apiResource('riwayat-kunjungan', Bidan\RiwayatKunjunganController::class)
    //         ->only(['index', 'show'])
    //         ->parameters(['riwayat-kunjungan' => 'kunjungan']);

    //     // --- Data pasien (pendaftaran & hapus pasien milik staf) ---
    //     Route::apiResource('pasien', Bidan\PasienController::class)
    //         ->only(['index', 'show', 'update']);
    //     Route::get('/riwayat-pasien', Bidan\RiwayatPasienController::class);   // ?pasien_id=

    //     // Alergi pasien  ?pasien_id=
    //     // key gabungan (pasien_id, nama_alergi) -> halaman mandiri; parent lewat query/body, bukan URL.
    //     Route::controller(Bidan\AlergiPasienController::class)->prefix('alergi')->group(function () {
    //         Route::get('/',        'index');
    //         Route::post('/',       'store');
    //         Route::get('/detail',  'show');
    //         Route::put('/detail',  'update');
    //         Route::delete('/detail', 'destroy');
    //     });

    //     // Hapus kehamilan ditolak (409) bila sudah dipakai kunjungan.
    //     Route::apiResource('kehamilan', Bidan\KehamilanController::class);
    //     Route::patch('/kehamilan/{kehamilan}/selesai', Bidan\KehamilanSelesaiController::class);

    //     // --- Pemeriksaan (rekam medis: tanpa destroy) ---
    //     Route::apiResource('pemeriksaan', Bidan\PemeriksaanController::class)
    //         ->only(['index', 'store', 'show', 'update']);
    //     Route::patch('/pemeriksaan/{pemeriksaan}/selesai', Bidan\PemeriksaanSelesaiController::class);

    //     // Resep  ?pemeriksaan_id=
    //     // key gabungan (pemeriksaan_id, obat_id) -> halaman mandiri; parent lewat query/body, bukan URL.
    //     Route::controller(Bidan\ResepController::class)->prefix('resep')->group(function () {
    //         Route::get('/',        'index');
    //         Route::post('/',       'store');
    //         Route::get('/detail',  'show');
    //         Route::put('/detail',  'update');
    //         Route::delete('/detail', 'destroy');
    //     });
    //     // Imunisasi  ?pemeriksaan_id=
    //     // key gabungan (pemeriksaan_id, jenis_imunisasi_id) -> halaman mandiri; parent lewat query/body, bukan URL.
    //     Route::controller(Bidan\ImunisasiController::class)->prefix('imunisasi')->group(function () {
    //         Route::get('/',        'index');
    //         Route::post('/',       'store');
    //         Route::get('/detail',  'show');
    //         Route::put('/detail',  'update');
    //         Route::delete('/detail', 'destroy');
    //     });

    //     // --- KB: index semua pelayanan; 1 pemeriksaan = 1 data KB ---
    //     // KB  index = semua pelayanan; detail ?pemeriksaan_id=
    //     // key gabungan (pemeriksaan_id, 1:1) -> halaman mandiri; parent lewat query/body, bukan URL.
    //     Route::controller(Bidan\KbController::class)->prefix('kb')->group(function () {
    //         Route::get('/',        'index');
    //         Route::post('/',       'store');
    //         Route::get('/detail',  'show');
    //         Route::put('/detail',  'update');
    //         Route::delete('/detail', 'destroy');
    //     });

    //     Route::get('/jadwal-kontrol', [Bidan\JadwalKontrolController::class, 'index']);
    // });

    // /*
    // |----------------------------------------------------------------------
    // | 3. STAF  ->  /api/staf/*
    // |----------------------------------------------------------------------
    // */
    // Route::middleware('role.filter:staf')->prefix('staf')->name('staf.')->group(function () {

    //     Route::get('/dashboard', [Staf\DashboardController::class, 'index']);

    //     // Referensi dropdown (read-only, tanpa halaman)
    //     Route::get('/referensi/layanan',  [Staf\ReferensiController::class, 'layanan']);   // form kunjungan
    //     Route::get('/referensi/obat',     [Staf\ReferensiController::class, 'obat']);      // form pembelian & penyesuaian stok
    //     Route::get('/referensi/supplier', [Staf\ReferensiController::class, 'supplier']);  // form pembelian obat

    //     // --- Pendaftaran pasien ---
    //     // Hapus pasien ditolak (409) bila sudah punya kehamilan/kunjungan.
    //     Route::apiResource('pasien', Staf\PasienController::class);
    //     Route::get('/riwayat-pasien', Staf\RiwayatPasienController::class);   // ?pasien_id=

    //     // Alergi pasien  ?pasien_id=
    //     // key gabungan (pasien_id, nama_alergi) -> halaman mandiri; parent lewat query/body, bukan URL.
    //     Route::controller(Staf\AlergiPasienController::class)->prefix('alergi')->group(function () {
    //         Route::get('/',        'index');
    //         Route::post('/',       'store');
    //         Route::get('/detail',  'show');
    //         Route::put('/detail',  'update');
    //         Route::delete('/detail', 'destroy');
    //     });

    //     // Tanpa destroy: kehamilan terikat ke kunjungan.
    //     Route::apiResource('kehamilan', Staf\KehamilanController::class)
    //         ->only(['index', 'store', 'show', 'update']);

    //     // --- Antrian & kunjungan ---
    //     Route::get('/antrian',       [Staf\AntrianController::class, 'index']);
    //     Route::get('/antrian/layar', Staf\AntrianLayarController::class); // tampilan monitor

    //     // Tanpa destroy: kunjungan dibatalkan, bukan dihapus.
    //     Route::apiResource('kunjungan', Staf\KunjunganController::class)
    //         ->only(['index', 'store', 'show', 'update']);
    //     Route::patch('/kunjungan/{kunjungan}/batal', Staf\KunjunganBatalController::class);

    //     // Tarif disalin ke kunjungan_layanan.harga saat ditambahkan.
    //     // Layanan kunjungan  ?kunjungan_id=  (tarif disalin ke kunjungan_layanan.harga)
    //     // key gabungan (kunjungan_id, layanan_id) -> halaman mandiri; parent lewat query/body, bukan URL.
    //     Route::controller(Staf\KunjunganLayananController::class)->prefix('kunjungan-layanan')->group(function () {
    //         Route::get('/',        'index');
    //         Route::post('/',       'store');
    //         Route::delete('/detail', 'destroy');
    //     });

    //     Route::get('/jadwal-kontrol', [Staf\JadwalKontrolController::class, 'index']);

    //     // --- Kasir ---
    //     Route::apiResource('tagihan', Staf\TagihanController::class)
    //         ->only(['index', 'show'])
    //         ->parameters(['tagihan' => 'kunjungan']);

    //     // Tanpa edit/hapus: transaksi dibatalkan, bukan diubah/dihapus.
    //     Route::apiResource('transaksi', Staf\TransaksiController::class)
    //         ->only(['index', 'store', 'show']);
    //     Route::patch('/transaksi/{transaksi}/batal', Staf\TransaksiBatalController::class);
    //     Route::get('/struk', Staf\StrukController::class);   // ?transaksi_id=

    //     // --- Obat, supplier & stok ---
    //     Route::apiResource('obat', Staf\ObatController::class);
    //     Route::get('/obat-stok', Staf\ObatStokController::class);
    //     Route::apiResource('supplier', Staf\SupplierController::class);

    //     Route::apiResource('pembelian-obat', Staf\PembelianObatController::class)
    //         ->parameters(['pembelian-obat' => 'pembelian_obat']);

    //     // Tanpa edit/hapus: log audit stok tidak boleh diubah.
    //     Route::apiResource('penyesuaian-stok', Staf\PenyesuaianStokController::class)
    //         ->only(['index', 'store', 'show'])
    //         ->parameters(['penyesuaian-stok' => 'penyesuaian_stok']);
    // });

    // /*
    // |----------------------------------------------------------------------
    // | 4. OWNER  ->  /api/owner/*   (read-only)
    // |     1 laporan = 1 controller, dikelompokkan per folder:
    // |     Owner/Keuangan, Owner/Kunjungan, Owner/Pasien, Owner/Klinis,
    // |     Owner/Kinerja, Owner/Obat
    // |----------------------------------------------------------------------
    // */
    // Route::middleware('role.filter:owner')->prefix('owner')->name('owner.')->group(function () {

    //     Route::get('/dashboard', [Owner\DashboardController::class, 'index']);

    //     // Katalog laporan untuk menu (6 grup, bukan 34 menu datar)
    //     Route::get('/laporan',           [Owner\LaporanKatalogController::class, 'index']);
    //     Route::get('/laporan/ringkasan', [Owner\LaporanRingkasanController::class, 'index']);

    //     // Laporan - Keuangan
    //     Route::get('/laporan/keuangan/pendapatan-harian',     Owner\Keuangan\PendapatanHarianController::class);
    //     Route::get('/laporan/keuangan/pendapatan-bulanan',    Owner\Keuangan\PendapatanBulananController::class);
    //     Route::get('/laporan/keuangan/pendapatan-tahunan',    Owner\Keuangan\PendapatanTahunanController::class);
    //     Route::get('/laporan/keuangan/per-layanan',           Owner\Keuangan\PendapatanPerLayananController::class);
    //     Route::get('/laporan/keuangan/per-obat',              Owner\Keuangan\PendapatanPerObatController::class);
    //     Route::get('/laporan/keuangan/per-metode-bayar',      Owner\Keuangan\PendapatanPerMetodeBayarController::class);
    //     Route::get('/laporan/keuangan/per-kasir',             Owner\Keuangan\PendapatanPerKasirController::class);
    //     Route::get('/laporan/keuangan/transaksi',             Owner\Keuangan\DaftarTransaksiController::class);
    //     Route::get('/laporan/keuangan/transaksi-batal',       Owner\Keuangan\TransaksiBatalController::class);
    //     Route::get('/laporan/keuangan/pengeluaran-pembelian', Owner\Keuangan\PengeluaranPembelianController::class);
    //     Route::get('/laporan/keuangan/laba-rugi',             Owner\Keuangan\LabaRugiController::class);

    //     // Laporan - Kunjungan
    //     Route::get('/laporan/kunjungan/harian',       Owner\Kunjungan\KunjunganHarianController::class);
    //     Route::get('/laporan/kunjungan/bulanan',      Owner\Kunjungan\KunjunganBulananController::class);
    //     Route::get('/laporan/kunjungan/per-layanan',  Owner\Kunjungan\KunjunganPerLayananController::class);
    //     Route::get('/laporan/kunjungan/per-status',   Owner\Kunjungan\KunjunganPerStatusController::class);
    //     Route::get('/laporan/kunjungan/jam-sibuk',    Owner\Kunjungan\JamSibukController::class);
    //     Route::get('/laporan/kunjungan/waktu-tunggu', Owner\Kunjungan\RataWaktuTungguController::class);

    //     // Laporan - Pasien
    //     Route::get('/laporan/pasien/baru',            Owner\Pasien\PasienBaruController::class);
    //     Route::get('/laporan/pasien/kunjungan-ulang', Owner\Pasien\PasienKunjunganUlangController::class);
    //     Route::get('/laporan/pasien/demografi',       Owner\Pasien\DemografiPasienController::class);

    //     // Laporan - Klinis
    //     Route::get('/laporan/klinis/imunisasi',          Owner\Klinis\ImunisasiController::class);
    //     Route::get('/laporan/klinis/kb',                 Owner\Klinis\KbController::class);
    //     Route::get('/laporan/klinis/kehamilan',          Owner\Klinis\KehamilanController::class);
    //     Route::get('/laporan/klinis/diagnosa-terbanyak', Owner\Klinis\DiagnosaTerbanyakController::class);
    //     Route::get('/laporan/klinis/jadwal-kontrol',     Owner\Klinis\JadwalKontrolController::class);

    //     // Laporan - Kinerja
    //     Route::get('/laporan/kinerja/bidan', Owner\Kinerja\KinerjaBidanController::class);
    //     Route::get('/laporan/kinerja/staf',  Owner\Kinerja\KinerjaStafController::class);

    //     // Laporan - Obat & stok
    //     Route::get('/laporan/obat/stok',             Owner\Obat\StokObatController::class);
    //     Route::get('/laporan/obat/stok-menipis',     Owner\Obat\StokMenipisController::class);
    //     Route::get('/laporan/obat/terlaris',         Owner\Obat\ObatTerlarisController::class);
    //     Route::get('/laporan/obat/pembelian',        Owner\Obat\PembelianObatController::class);
    //     Route::get('/laporan/obat/per-supplier',     Owner\Obat\PembelianPerSupplierController::class);
    //     Route::get('/laporan/obat/penyesuaian-stok', Owner\Obat\PenyesuaianStokController::class);

    //     // Laporan - Ekspor (?format=pdf|xlsx&jenis=keuangan|kunjungan|klinis|obat&dari=&sampai=)
    //     Route::get('/laporan/ekspor', [Owner\LaporanEksporController::class, 'index']);
    // });
});