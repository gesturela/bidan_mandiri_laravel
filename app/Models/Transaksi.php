<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Transaksi
 * 
 * @property int $id
 * @property string $no_transaksi
 * @property int $kunjungan_id
 * @property int $dicatat_oleh
 * @property string $metode_bayar
 * @property string $status
 * @property float $total
 * @property Carbon $waktu_bayar
 * @property string|null $catatan
 * 
 * @property Kunjungan $kunjungan
 * @property Pengguna $pengguna
 * @property Collection|DetailTransaksi[] $detail_transaksis
 *
 * @package App\Models
 */
class Transaksi extends Model
{
	protected $table = 'transaksi';
	public $timestamps = false;

	protected $casts = [
		'kunjungan_id' => 'int',
		'dicatat_oleh' => 'int',
		'total' => 'float',
		'waktu_bayar' => 'datetime'
	];

	protected $fillable = [
		'no_transaksi',
		'kunjungan_id',
		'dicatat_oleh',
		'metode_bayar',
		'status',
		'total',
		'waktu_bayar',
		'catatan'
	];

	public function kunjungan()
	{
		return $this->belongsTo(Kunjungan::class);
	}

	public function pengguna()
	{
		return $this->belongsTo(Pengguna::class, 'dicatat_oleh');
	}

	public function detail_transaksis()
	{
		return $this->hasMany(DetailTransaksi::class);
	}
}
