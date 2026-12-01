<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Kunjungan
 * 
 * @property int $id
 * @property int $pasien_id
 * @property int|null $kehamilan_id
 * @property int $didaftarkan_oleh
 * @property Carbon $tanggal
 * @property int $no_antrian
 * @property string $status
 * @property Carbon|null $waktu_dipanggil
 * @property Carbon|null $waktu_selesai
 * 
 * @property Kehamilan|null $kehamilan
 * @property Pasien $pasien
 * @property Pengguna $pengguna
 * @property Collection|Layanan[] $layanans
 * @property Pemeriksaan|null $pemeriksaan
 * @property Transaksi|null $transaksi
 *
 * @package App\Models
 */
class Kunjungan extends Model
{
	protected $table = 'kunjungan';
	public $timestamps = false;

	protected $casts = [
		'pasien_id' => 'int',
		'kehamilan_id' => 'int',
		'didaftarkan_oleh' => 'int',
		'tanggal' => 'datetime',
		'no_antrian' => 'int',
		'waktu_dipanggil' => 'datetime',
		'waktu_selesai' => 'datetime'
	];

	protected $fillable = [
		'pasien_id',
		'kehamilan_id',
		'didaftarkan_oleh',
		'tanggal',
		'no_antrian',
		'status',
		'waktu_dipanggil',
		'waktu_selesai'
	];

	public function kehamilan()
	{
		return $this->belongsTo(Kehamilan::class)
					->where('kehamilan.id', '=', 'kunjungan.kehamilan_id')
					->where('kehamilan.pasien_id', '=', 'kunjungan.pasien_id');
	}

	public function pasien()
	{
		return $this->belongsTo(Pasien::class);
	}

	public function pengguna()
	{
		return $this->belongsTo(Pengguna::class, 'didaftarkan_oleh');
	}

	public function layanans()
	{
		return $this->belongsToMany(Layanan::class)
					->withPivot('harga');
	}

	public function pemeriksaan()
	{
		return $this->hasOne(Pemeriksaan::class);
	}

	public function transaksi()
	{
		return $this->hasOne(Transaksi::class);
	}
}
