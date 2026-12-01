<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Supplier
 * 
 * @property int $id
 * @property string $nama_supplier
 * @property string|null $no_hp
 * @property string|null $alamat
 * 
 * @property Collection|PembelianObat[] $pembelian_obats
 *
 * @package App\Models
 */
class Supplier extends Model
{
	protected $table = 'supplier';
	public $timestamps = false;

	protected $fillable = [
		'nama_supplier',
		'no_hp',
		'alamat'
	];

	public function pembelian_obats()
	{
		return $this->hasMany(PembelianObat::class);
	}
}
