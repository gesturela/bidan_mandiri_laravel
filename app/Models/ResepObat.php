<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class ResepObat
 * 
 * @property int $pemeriksaan_id
 * @property int $obat_id
 * @property string $dosis
 * @property int $jumlah
 * @property float $harga_satuan
 * 
 * @property Obat $obat
 * @property Pemeriksaan $pemeriksaan
 *
 * @package App\Models
 */
class ResepObat extends Model
{
	protected $table = 'resep_obat';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'pemeriksaan_id' => 'int',
		'obat_id' => 'int',
		'jumlah' => 'int',
		'harga_satuan' => 'float'
	];

	protected $fillable = [
		'dosis',
		'jumlah',
		'harga_satuan'
	];

	public function obat()
	{
		return $this->belongsTo(Obat::class);
	}

	public function pemeriksaan()
	{
		return $this->belongsTo(Pemeriksaan::class);
	}
}
