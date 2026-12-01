<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Pemeriksaan
 * 
 * @property int $id
 * @property int $kunjungan_id
 * @property int $diperiksa_oleh
 * @property float|null $berat_badan_kg
 * @property float|null $tinggi_badan_cm
 * @property int|null $tekanan_sistolik
 * @property int|null $tekanan_diastolik
 * @property string|null $keluhan_utama
 * @property string|null $riwayat_sakit
 * @property string|null $diagnosa
 * @property Carbon|null $kontrol_berikutnya
 * 
 * @property Kunjungan $kunjungan
 * @property Pengguna $pengguna
 * @property PelayananKb|null $pelayanan_kb
 * @property Collection|PemberianImunisasi[] $pemberian_imunisasis
 * @property Collection|ResepObat[] $resep_obats
 *
 * @package App\Models
 */
class Pemeriksaan extends Model
{
	protected $table = 'pemeriksaan';
	public $timestamps = false;

	protected $casts = [
		'kunjungan_id' => 'int',
		'diperiksa_oleh' => 'int',
		'berat_badan_kg' => 'float',
		'tinggi_badan_cm' => 'float',
		'tekanan_sistolik' => 'int',
		'tekanan_diastolik' => 'int',
		'kontrol_berikutnya' => 'datetime'
	];

	protected $fillable = [
		'kunjungan_id',
		'diperiksa_oleh',
		'berat_badan_kg',
		'tinggi_badan_cm',
		'tekanan_sistolik',
		'tekanan_diastolik',
		'keluhan_utama',
		'riwayat_sakit',
		'diagnosa',
		'kontrol_berikutnya'
	];

	public function kunjungan()
	{
		return $this->belongsTo(Kunjungan::class);
	}

	public function pengguna()
	{
		return $this->belongsTo(Pengguna::class, 'diperiksa_oleh');
	}

	public function pelayanan_kb()
	{
		return $this->hasOne(PelayananKb::class);
	}

	public function pemberian_imunisasis()
	{
		return $this->hasMany(PemberianImunisasi::class);
	}

	public function resep_obats()
	{
		return $this->hasMany(ResepObat::class);
	}
}
