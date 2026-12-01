<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class AlergiPasien
 * 
 * @property int $pasien_id
 * @property string $nama_alergi
 * @property string|null $keterangan
 * 
 * @property Pasien $pasien
 *
 * @package App\Models
 */
class AlergiPasien extends Model
{
	protected $table = 'alergi_pasien';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'pasien_id' => 'int'
	];

	protected $fillable = [
		'keterangan'
	];

	public function pasien()
	{
		return $this->belongsTo(Pasien::class);
	}
}
