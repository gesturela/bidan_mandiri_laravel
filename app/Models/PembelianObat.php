<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class PembelianObat
 * 
 * @property int $id
 * @property int $supplier_id
 * @property int $dicatat_oleh
 * @property string|null $no_faktur
 * @property Carbon $tanggal
 * @property string|null $catatan
 * 
 * @property Pengguna $pengguna
 * @property Supplier $supplier
 * @property Collection|DetailPembelianObat[] $detail_pembelian_obats
 *
 * @package App\Models
 */
class PembelianObat extends Model
{
	protected $table = 'pembelian_obat';
	public $timestamps = false;

	protected $casts = [
		'supplier_id' => 'int',
		'dicatat_oleh' => 'int',
		'tanggal' => 'datetime'
	];

	protected $fillable = [
		'supplier_id',
		'dicatat_oleh',
		'no_faktur',
		'tanggal',
		'catatan'
	];

	public function pengguna()
	{
		return $this->belongsTo(Pengguna::class, 'dicatat_oleh');
	}

	public function supplier()
	{
		return $this->belongsTo(Supplier::class);
	}

	public function detail_pembelian_obats()
	{
		return $this->hasMany(DetailPembelianObat::class, 'pembelian_id');
	}
}
