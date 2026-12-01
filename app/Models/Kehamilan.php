<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Kehamilan
 * 
 * @property int $id
 * @property int $pasien_id
 * @property Carbon $hpht
 * @property int $kehamilan_ke
 * @property Carbon|null $tanggal_berakhir
 * 
 * @property Pasien $pasien
 * @property Collection|Kunjungan[] $kunjungans
 *
 * @package App\Models
 */
class Kehamilan extends Model
{
	protected $table = 'kehamilan';
	public $timestamps = false;

	protected $casts = [
		'pasien_id' => 'int',
		'hpht' => 'datetime',
		'kehamilan_ke' => 'int',
		'tanggal_berakhir' => 'datetime'
	];

	protected $fillable = [
		'pasien_id',
		'hpht',
		'kehamilan_ke',
		'tanggal_berakhir'
	];

	public function pasien()
	{
		return $this->belongsTo(Pasien::class);
	}

	public function kunjungans()
	{
		return $this->hasMany(Kunjungan::class);
	}
}
