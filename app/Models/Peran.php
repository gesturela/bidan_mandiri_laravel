<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Class Peran
 * 
 * @property int $id
 * @property string $nama_peran
 * @property string|null $keterangan
 * 
 * @property Collection|Pengguna[] $penggunas
 *
 * @package App\Models
 */
class Peran extends Model
{
	protected $table = 'peran';
	public $timestamps = false;

	protected $fillable = [
		'nama_peran',
		'keterangan'
	];

	public function penggunas()
	{
		return $this->hasMany(Pengguna::class);
	}
}
