<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use Illuminate\Database\Eloquent\Model;

class Teknisi extends Model
{
    protected $table = 'ms_teknisi';
    protected $primaryKey = 'id_teknisi';

    protected $fillable = ['nama_teknisi', 'id_cabang'];

    protected static function booted()
    {
        // Admin cabang melihat teknisi cabangnya + teknisi bersama (id_cabang kosong)
        static::addGlobalScope(new CabangScope(null, true));

        // Teknisi yang dibuat admin cabang otomatis milik cabang itu.
        // Teknisi yang dibuat owner = bersama (id_cabang kosong).
        static::creating(function ($model) {
            $user = auth()->user();
            if ($user && $user->id_cabang !== null) {
                $model->id_cabang = $user->id_cabang;
            }
        });
    }
}