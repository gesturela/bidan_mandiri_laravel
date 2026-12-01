<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class DetailPembelianObat
 * 
 * @property int $pembelian_id
 * @property int $obat_id
 * @property int $jumlah
 * @property float $harga_beli
 * 
 * @property Obat $obat
 * @property PembelianObat $pembelian_obat
 *
 * @package App\Models
 */
class DetailPembelianObat extends Model
{
	protected $table = 'detail_pembelian_obat';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'pembelian_id' => 'int',
		'obat_id' => 'int',
		'jumlah' => 'int',
		'harga_beli' => 'float'
	];

	protected $fillable = [
		'jumlah',
		'harga_beli'
	];

	public function obat()
	{
		return $this->belongsTo(Obat::class);
	}

	public function pembelian_obat()
	{
		return $this->belongsTo(PembelianObat::class, 'pembelian_id');
	}
}
