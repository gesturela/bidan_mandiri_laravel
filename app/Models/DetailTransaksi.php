<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class DetailTransaksi
 * 
 * @property int $id
 * @property int $transaksi_id
 * @property string $jenis_item
 * @property int|null $layanan_id
 * @property int|null $obat_id
 * @property int|null $jenis_imunisasi_id
 * @property int|null $metode_kb_id
 * @property string $nama_item
 * @property int $jumlah
 * @property float $harga_satuan
 * @property float $subtotal
 * 
 * @property JenisImunisasi|null $jenis_imunisasi
 * @property Layanan|null $layanan
 * @property MetodeKb|null $metode_kb
 * @property Obat|null $obat
 * @property Transaksi $transaksi
 *
 * @package App\Models
 */
class DetailTransaksi extends Model
{
	protected $table = 'detail_transaksi';
	public $timestamps = false;

	protected $casts = [
		'transaksi_id' => 'int',
		'layanan_id' => 'int',
		'obat_id' => 'int',
		'jenis_imunisasi_id' => 'int',
		'metode_kb_id' => 'int',
		'jumlah' => 'int',
		'harga_satuan' => 'float',
		'subtotal' => 'float'
	];

	protected $fillable = [
		'transaksi_id',
		'jenis_item',
		'layanan_id',
		'obat_id',
		'jenis_imunisasi_id',
		'metode_kb_id',
		'nama_item',
		'jumlah',
		'harga_satuan',
		'subtotal'
	];

	public function jenis_imunisasi()
	{
		return $this->belongsTo(JenisImunisasi::class);
	}

	public function layanan()
	{
		return $this->belongsTo(Layanan::class);
	}

	public function metode_kb()
	{
		return $this->belongsTo(MetodeKb::class);
	}

	public function obat()
	{
		return $this->belongsTo(Obat::class);
	}

	public function transaksi()
	{
		return $this->belongsTo(Transaksi::class);
	}
}
