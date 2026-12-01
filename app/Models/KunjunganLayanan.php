<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class KunjunganLayanan
 * 
 * @property int $kunjungan_id
 * @property int $layanan_id
 * @property float $harga
 * 
 * @property Kunjungan $kunjungan
 * @property Layanan $layanan
 *
 * @package App\Models
 */
class KunjunganLayanan extends Model
{
	protected $table = 'kunjungan_layanan';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'kunjungan_id' => 'int',
		'layanan_id' => 'int',
		'harga' => 'float'
	];

	protected $fillable = [
		'harga'
	];

	public function kunjungan()
	{
		return $this->belongsTo(Kunjungan::class);
	}

	public function layanan()
	{
		return $this->belongsTo(Layanan::class);
	}
}
