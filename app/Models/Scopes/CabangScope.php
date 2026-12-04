<?php

// FILE BARU: app/Models/Scopes/CabangScope.php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class CabangScope implements Scope
{
    // $relasi null = tabel punya kolom id_cabang sendiri
    // $termasukKosong = baris dengan id_cabang NULL ikut tampil (untuk teknisi bersama)
    public function __construct(private ?string $relasi = null, private bool $termasukKosong = false) {}

    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        // belum login, atau id_cabang kosong (owner & marketing) = tidak difilter
        if (!$user || $user->id_cabang === null) {
            return;
        }

        $idCabang = $user->id_cabang;

        if ($this->relasi === null) {
            $kolom = $model->getTable() . '.id_cabang';

            $builder->where(function ($q) use ($kolom, $idCabang) {
                $q->where($kolom, $idCabang);
                if ($this->termasukKosong) {
                    $q->orWhereNull($kolom);
                }
            });
        } else {
            $builder->whereHas($this->relasi, fn ($q) => $q->where('id_cabang', $idCabang));
        }
    }
}