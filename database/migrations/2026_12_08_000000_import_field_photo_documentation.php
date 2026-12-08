<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Memasukkan foto dokumentasi lapangan (folder Google Drive tim) ke
 * `tree_photos`.
 *
 * Berkasnya sudah ada di Cloudflare R2 — diunggah dari laptop dengan
 * `php artisan foto:pindahkan`. Yang dibawa migration ini hanya barisnya:
 * pohon mana, URL, keterangan, tanggal. Ditulis sebagai migration supaya
 * ikut berjalan sendiri saat Railway deploy, tanpa perlu masuk ke server.
 *
 * Aman di basis data mana pun:
 *   - pohon yang tidak ada di sana dilewati (foreign key akan menolaknya);
 *   - foto yang URL-nya sudah tercatat dilewati, jadi laptop yang barisnya
 *     sudah ada tidak mendapat duplikat.
 */
return new class extends Migration
{
    public function up(): void
    {
        $berkas = database_path('data/foto_dokumentasi_lapangan.json');
        if (! is_file($berkas)) {
            return;
        }

        $foto = json_decode(file_get_contents($berkas), true, flags: JSON_THROW_ON_ERROR);

        $pohonAda = DB::table('trees')->pluck('id')->flip();
        $sudahAda = DB::table('tree_photos')->pluck('photo_url')->flip();

        $baru = [];
        foreach ($foto as $f) {
            if (! isset($pohonAda[$f['tree_id']]) || isset($sudahAda[$f['photo_url']])) {
                continue;
            }
            $baru[] = $f + ['updated_at' => $f['created_at']];
        }

        foreach (array_chunk($baru, 200) as $potongan) {
            DB::table('tree_photos')->insert($potongan);
        }
    }

    public function down(): void
    {
        $berkas = database_path('data/foto_dokumentasi_lapangan.json');
        if (! is_file($berkas)) {
            return;
        }

        $url = array_column(json_decode(file_get_contents($berkas), true), 'photo_url');
        foreach (array_chunk($url, 200) as $potongan) {
            DB::table('tree_photos')->whereIn('photo_url', $potongan)->delete();
        }
    }
};
