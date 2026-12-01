<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class JenisImunisasi
 * 
 * @property int $id
 * @property string $nama_imunisasi
 * @property float $harga
 * 
 * @property Collection|DetailTransaksi[] $detail_transaksis
 * @property Collection|PemberianImunisasi[] $pemberian_imunisasis
 *
 * @package App\Models
 */
class JenisImunisasi extends Model
{
	protected $table = 'jenis_imunisasi';
	public $timestamps = false;

	protected $casts = [
		'harga' => 'float'
	];

	protected $fillable = [
		'nama_imunisasi',
		'harga'
	];

	public function detail_transaksis()
	{
		return $this->hasMany(DetailTransaksi::class);
	}

	public function pemberian_imunisasis()
	{
		return $this->hasMany(PemberianImunisasi::class);
	}
}
