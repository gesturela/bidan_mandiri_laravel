<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class PelayananKb
 * 
 * @property int $pemeriksaan_id
 * @property int $metode_kb_id
 * @property float $harga
 * @property string|null $catatan
 * 
 * @property MetodeKb $metode_kb
 * @property Pemeriksaan $pemeriksaan
 *
 * @package App\Models
 */
class PelayananKb extends Model
{
	protected $table = 'pelayanan_kb';
	protected $primaryKey = 'pemeriksaan_id';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'pemeriksaan_id' => 'int',
		'metode_kb_id' => 'int',
		'harga' => 'float'
	];

	protected $fillable = [
		'metode_kb_id',
		'harga',
		'catatan'
	];

	public function metode_kb()
	{
		return $this->belongsTo(MetodeKb::class);
	}

	public function pemeriksaan()
	{
		return $this->belongsTo(Pemeriksaan::class);
	}
}
