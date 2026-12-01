<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Class Pengguna
 * 
 * @property int $id
 * @property int $peran_id
 * @property string $nama
 * @property string $username
 * @property string $kata_sandi
 * @property string|null $no_hp
 * @property bool $aktif
 * 
 * @property Peran $peran
 * @property Collection|Kunjungan[] $kunjungans
 * @property Collection|PembelianObat[] $pembelian_obats
 * @property Collection|Pemeriksaan[] $pemeriksaans
 * @property Collection|PenyesuaianStok[] $penyesuaian_stoks
 * @property Collection|Transaksi[] $transaksis
 *
 * @package App\Models
 */
class Pengguna extends Authenticatable
{
	use HasApiTokens;

	protected $table = 'pengguna';
	public $timestamps = false;

	protected $casts = [
		'peran_id' => 'int',
		'aktif' => 'bool'
	];

	protected $hidden = [
		'kata_sandi'
	];

	protected $fillable = [
		'peran_id',
		'nama',
		'username',
		'kata_sandi',
		'no_hp',
		'aktif'
	];

	public function peran()
	{
		return $this->belongsTo(Peran::class);
	}

	public function kunjungans()
	{
		return $this->hasMany(Kunjungan::class, 'didaftarkan_oleh');
	}

	public function pembelian_obats()
	{
		return $this->hasMany(PembelianObat::class, 'dicatat_oleh');
	}

	public function pemeriksaans()
	{
		return $this->hasMany(Pemeriksaan::class, 'diperiksa_oleh');
	}

	public function penyesuaian_stoks()
	{
		return $this->hasMany(PenyesuaianStok::class, 'dicatat_oleh');
	}

	public function transaksis()
	{
		return $this->hasMany(Transaksi::class, 'dicatat_oleh');
	}
}