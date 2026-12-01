<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Pasien
 * 
 * @property int $id
 * @property string $nama
 * @property Carbon $tanggal_lahir
 * @property string $alamat
 * @property string $no_hp_pribadi
 * @property string $nama_kontak_darurat
 * @property string $hubungan_kontak_darurat
 * @property string $no_hp_kontak_darurat
 * 
 * @property Collection|AlergiPasien[] $alergi_pasiens
 * @property Collection|Kehamilan[] $kehamilans
 * @property Collection|Kunjungan[] $kunjungans
 *
 * @package App\Models
 */
class Pasien extends Model
{
	protected $table = 'pasien';
	public $timestamps = false;

	protected $casts = [
		'tanggal_lahir' => 'datetime'
	];

	protected $fillable = [
		'nama',
		'tanggal_lahir',
		'alamat',
		'no_hp_pribadi',
		'nama_kontak_darurat',
		'hubungan_kontak_darurat',
		'no_hp_kontak_darurat'
	];

	public function alergi_pasiens()
	{
		return $this->hasMany(AlergiPasien::class);
	}

	public function kehamilans()
	{
		return $this->hasMany(Kehamilan::class);
	}

	public function kunjungans()
	{
		return $this->hasMany(Kunjungan::class);
	}
}
