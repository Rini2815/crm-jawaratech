<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use Illuminate\Database\Eloquent\Model;

class Konsumen extends Model
{
    protected $table = 'ms_konsumen';
    protected $primaryKey = 'id_konsumen';

    protected $fillable = ['kode_konsumen', 'id_cabang', 'cabang_lainnya', 'nama', 'no_whatsapp', 'alamat'];

    protected static function booted()
    {
        static::addGlobalScope(new CabangScope);

        // Akun admin cabang: id_cabang selalu mengikuti cabang akunnya
        static::creating(function ($model) {
            $user = auth()->user();
            if ($user && $user->id_cabang !== null) {
                $model->id_cabang = $user->id_cabang;
            }
        });
    }

    public function unit()
    {
        return $this->hasMany(Unit::class, 'id_konsumen', 'id_konsumen');
    }
}