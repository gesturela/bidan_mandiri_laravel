<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Obat
 * 
 * @property int $id
 * @property string $nama_obat
 * @property float $harga_jual
 * 
 * @property Collection|DetailPembelianObat[] $detail_pembelian_obats
 * @property Collection|DetailTransaksi[] $detail_transaksis
 * @property Collection|PenyesuaianStok[] $penyesuaian_stoks
 * @property Collection|ResepObat[] $resep_obats
 *
 * @package App\Models
 */
class Obat extends Model
{
	protected $table = 'obat';
	public $timestamps = false;

	protected $casts = [
		'harga_jual' => 'float'
	];

	protected $fillable = [
		'nama_obat',
		'harga_jual'
	];

	public function detail_pembelian_obats()
	{
		return $this->hasMany(DetailPembelianObat::class);
	}

	public function detail_transaksis()
	{
		return $this->hasMany(DetailTransaksi::class);
	}

	public function penyesuaian_stoks()
	{
		return $this->hasMany(PenyesuaianStok::class);
	}

	public function resep_obats()
	{
		return $this->hasMany(ResepObat::class);
	}
}
