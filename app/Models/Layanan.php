<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Layanan
 * 
 * @property int $id
 * @property string $nama_layanan
 * @property float $tarif
 * @property bool $aktif
 * 
 * @property Collection|DetailTransaksi[] $detail_transaksis
 * @property Collection|Kunjungan[] $kunjungans
 *
 * @package App\Models
 */
class Layanan extends Model
{
	protected $table = 'layanan';
	public $timestamps = false;

	protected $casts = [
		'tarif' => 'float',
		'aktif' => 'bool'
	];

	protected $fillable = [
		'nama_layanan',
		'tarif',
		'aktif'
	];

	public function detail_transaksis()
	{
		return $this->hasMany(DetailTransaksi::class);
	}

	public function kunjungans()
	{
		return $this->belongsToMany(Kunjungan::class)
					->withPivot('harga');
	}
}
