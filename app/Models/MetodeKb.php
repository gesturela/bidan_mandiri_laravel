<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class MetodeKb
 * 
 * @property int $id
 * @property string $nama_metode
 * @property float $harga
 * 
 * @property Collection|DetailTransaksi[] $detail_transaksis
 * @property Collection|PelayananKb[] $pelayanan_kbs
 *
 * @package App\Models
 */
class MetodeKb extends Model
{
	protected $table = 'metode_kb';
	public $timestamps = false;

	protected $casts = [
		'harga' => 'float'
	];

	protected $fillable = [
		'nama_metode',
		'harga'
	];

	public function detail_transaksis()
	{
		return $this->hasMany(DetailTransaksi::class);
	}

	public function pelayanan_kbs()
	{
		return $this->hasMany(PelayananKb::class);
	}
}
