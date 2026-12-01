<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class PemberianImunisasi
 * 
 * @property int $pemeriksaan_id
 * @property int $jenis_imunisasi_id
 * @property int $dosis_ke
 * @property float $harga
 * 
 * @property JenisImunisasi $jenis_imunisasi
 * @property Pemeriksaan $pemeriksaan
 *
 * @package App\Models
 */
class PemberianImunisasi extends Model
{
	protected $table = 'pemberian_imunisasi';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'pemeriksaan_id' => 'int',
		'jenis_imunisasi_id' => 'int',
		'dosis_ke' => 'int',
		'harga' => 'float'
	];

	protected $fillable = [
		'dosis_ke',
		'harga'
	];

	public function jenis_imunisasi()
	{
		return $this->belongsTo(JenisImunisasi::class);
	}

	public function pemeriksaan()
	{
		return $this->belongsTo(Pemeriksaan::class);
	}
}
