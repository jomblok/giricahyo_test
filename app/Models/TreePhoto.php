<?php

namespace App\Models;

use App\Support\PhotoStorage;
use Illuminate\Database\Eloquent\Model;

class TreePhoto extends Model
{
    protected $fillable = [
        'tree_id',
        'photo_url',
        'caption',
        'measurement_date',
        'dbh_cm',
        'height_m',
    ];

    // Ikut di setiap balasan API: frontend memakai thumb_url untuk daftar dan
    // linimasa, photo_url hanya saat fotonya dibuka. Lihat PhotoStorage.
    protected $appends = ['thumb_url'];

    public function getThumbUrlAttribute(): ?string
    {
        return PhotoStorage::kecil($this->photo_url);
    }

    public function tree()
    {
        return $this->belongsTo(Tree::class);
    }
}
