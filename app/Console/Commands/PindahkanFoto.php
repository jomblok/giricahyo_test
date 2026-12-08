<?php

namespace App\Console\Commands;

use App\Models\TreePhoto;
use App\Support\PhotoStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Memindahkan berkas foto pohon dari satu disk ke disk lain dan memperbarui
 * `tree_photos.photo_url`. Dipakai sekali, saat foto pindah dari disk lokal
 * ke Cloudflare R2:
 *
 *   php artisan foto:pindahkan --dari=public --ke=r2 --uji   (lihat dulu)
 *   php artisan foto:pindahkan --dari=public --ke=r2
 *
 * Aman diulang: baris yang URL-nya sudah menunjuk ke disk tujuan dilewati,
 * dan berkas yang sudah ada di tujuan tidak diunggah ulang. Berkas di disk
 * asal TIDAK dihapus — itu cadangan sampai hasilnya diperiksa.
 */
class PindahkanFoto extends Command
{
    protected $signature = 'foto:pindahkan
        {--dari=public : Disk asal}
        {--ke=r2 : Disk tujuan}
        {--uji : Hanya hitung, tanpa mengunggah atau mengubah basis data}';

    protected $description = 'Memindahkan berkas foto pohon ke disk lain (mis. Cloudflare R2) dan memperbarui URL-nya';

    public function handle(): int
    {
        $asal   = Storage::disk($this->option('dari'));
        $tujuan = Storage::disk($this->option('ke'));
        $uji    = (bool) $this->option('uji');
        $awalanTujuan = rtrim($tujuan->url(''), '/');

        $opsi = ['ContentType' => 'image/webp', 'CacheControl' => 'public, max-age=31536000, immutable'];
        $hitung = ['dipindah' => 0, 'sudah' => 0, 'bukan_milik_kita' => 0, 'berkas_hilang' => 0];

        TreePhoto::query()->select(['id', 'photo_url'])->orderBy('id')
            ->chunkById(100, function ($foto) use ($asal, $tujuan, $uji, $awalanTujuan, $opsi, &$hitung) {
                foreach ($foto as $f) {
                    if (str_starts_with($f->photo_url, $awalanTujuan . '/')) {
                        $hitung['sudah']++;
                        continue;
                    }

                    $nama = PhotoStorage::namaBerkas($f->photo_url);
                    if ($nama === null) {
                        $hitung['bukan_milik_kita']++;   // data URI lama atau URL luar
                        continue;
                    }

                    $tampil = 'foto-pohon/' . $nama;
                    $kecil  = 'foto-pohon/kecil/' . $nama;
                    if (! $asal->exists($tampil)) {
                        $hitung['berkas_hilang']++;
                        $this->warn("Berkas tidak ada di disk asal: {$tampil} (foto #{$f->id})");
                        continue;
                    }

                    if (! $uji) {
                        foreach ([$tampil, $kecil] as $path) {
                            if ($asal->exists($path) && ! $tujuan->exists($path)) {
                                $tujuan->put($path, $asal->get($path), $opsi);
                            }
                        }
                        // Tanpa updated_at: foto tidak berubah, hanya alamatnya.
                        TreePhoto::whereKey($f->id)->toBase()->update(['photo_url' => $tujuan->url($tampil)]);
                    }
                    $hitung['dipindah']++;
                }
                $this->output->write('.');
            });

        $this->newLine();
        $this->table(['Hasil', 'Jumlah'], collect($hitung)->map(fn ($n, $k) => [$k, $n])->values());
        if ($uji) {
            $this->info('Mode uji: tidak ada yang diunggah atau diubah.');
        }

        return $hitung['berkas_hilang'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
