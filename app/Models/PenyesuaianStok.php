<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Class PenyesuaianStok
 * 
 * @property int $id
 * @property int $obat_id
 * @property int $dicatat_oleh
 * @property int $jumlah
 * @property string $alasan
 * @property Carbon $waktu
 * 
 * @property Obat $obat
 * @property Pengguna $pengguna
 *
 * @package App\Models
 */
class PenyesuaianStok extends Model
{
	protected $table = 'penyesuaian_stok';
	public $timestamps = false;

	protected $casts = [
		'obat_id' => 'int',
		'dicatat_oleh' => 'int',
		'jumlah' => 'int',
		'waktu' => 'datetime'
	];

	protected $fillable = [
		'obat_id',
		'dicatat_oleh',
		'jumlah',
		'alasan',
		'waktu'
	];

	public function obat()
	{
		return $this->belongsTo(Obat::class);
	}

	public function pengguna()
	{
		return $this->belongsTo(Pengguna::class, 'dicatat_oleh');
	}
}
