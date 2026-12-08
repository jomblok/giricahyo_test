<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Menyimpan foto pohon sebagai BERKAS, bukan base64 di basis data.
 *
 * MASALAH YANG DIPECAHKAN. Foto sebelumnya disimpan utuh sebagai data URI di
 * kolom `longtext`. Satu foto hasil kompresi ~220 KB, dan base64 menambah ~33%
 * lagi di atas ukuran aslinya. Akibatnya terukur:
 *
 *   1.000 foto  ->  ~215 MB di dalam MySQL
 *   5.000 foto  ->  ~1 GB
 *
 * Itu bukan sekadar boros. Basis data sebesar itu membuat setiap `mysqldump`
 * berjam-jam, setiap pemulihan berisiko, dan setiap `SELECT *` yang lupa
 * mengecualikan kolomnya menarik ratusan megabita. Terukur juga: satu balasan
 * `GET /trees/{id}` membengkak dari 1,1 KB jadi 2,2 MB hanya dengan 5 foto.
 *
 * KENAPA SEKARANG. Tabel `tree_photos` saat ini berisi NOL baris. Mengubah
 * cara penyimpanan hari ini tidak perlu memigrasi apa pun; menundanya sampai
 * ada ribuan foto berarti memindahkan ratusan megabita sambil sistem berjalan.
 *
 * TETAP MENERIMA BENTUK LAMA. Kolom `photo_url` sekarang bisa berisi tiga hal:
 * path berkas (baru), data URI base64 (lama), atau URL http(s) ke luar. Ketiga
 * bentuk itu sama-sama sah di atribut `src` sebuah <img>, jadi antarmuka tidak
 * perlu tahu bedanya — dan foto lama, kalau nanti ada, tidak rusak.
 */
class PhotoStorage
{
    /** Folder foto pohon di disk tujuan (lihat disk()). */
    private const FOLDER = 'foto-pohon';

    /** Subfolder versi kecil, dengan nama berkas yang sama dengan versi tampil. */
    private const KECIL = 'kecil';

    // Ukuran dan mutu WebP, dipilih dari pengukuran pada foto lapangan:
    // 1024 px cukup tajam untuk layar ponsel beresolusi tinggi (375 px × 3),
    // 320 px cukup untuk kotak linimasa dan kartu.
    private const SISI_TAMPIL = 1024;
    private const MUTU_TAMPIL = 70;
    private const SISI_KECIL  = 320;
    private const MUTU_KECIL  = 60;

    /**
     * Mengubah data URI base64 jadi berkas, lalu mengembalikan URL-nya.
     *
     * Masukan yang BUKAN data URI (URL http/https dari luar) dikembalikan apa
     * adanya — tidak ada gunanya mengunduh lalu menyimpan ulang gambar yang
     * sudah punya alamat sendiri, dan melakukannya justru menjadikan server
     * ini perantara yang bisa dipakai memuat berkas dari mana saja.
     */
    public static function simpan(string $isi, string $treeId): string
    {
        if (! str_starts_with(strtolower($isi), 'data:image/')) {
            return $isi;
        }

        if (! preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,(.+)$/is', $isi, $cocok)) {
            // Bentuknya mengaku data URI gambar tapi tidak bisa diurai.
            // Dikembalikan apa adanya supaya validasi di controller yang
            // menolaknya, bukan kelas ini yang melempar galat teknis ke
            // pengguna.
            return $isi;
        }

        $ekstensi = strtolower($cocok[1]) === 'jpeg' ? 'jpg' : strtolower($cocok[1]);
        $biner = base64_decode($cocok[2], true);

        if ($biner === false || $biner === '') {
            return $isi;
        }

        // Isinya diperiksa, bukan cuma label yang diklaim pengirim.
        //
        // Sebelum ini validasinya berhenti pada awalan data URI. Terbukti:
        // sebuah skrip PHP yang di-base64 lalu diberi awalan
        // "data:image/png;base64," diterima HTTP 201 dan tersimpan di disk
        // sebagai .png yang isinya justru kode PHP. Ekstensinya
        // mengikuti klaim pengirim, jadi di setup biasa PHP tidak
        // mengeksekusi .png — tapi menyimpan byte sembarang berlabel gambar
        // tetap salah, dan ini berjalan di XAMPP.
        //
        // getimagesizefromstring() membaca header gambar sungguhan; apa pun
        // yang bukan gambar mengembalikan false.
        $ukuran = @getimagesizefromstring($biner);
        if ($ukuran === false) {
            throw ValidationException::withMessages([
                'photo_url' => ['Berkas yang dikirim bukan gambar yang bisa dibaca.'],
            ]);
        }

        // Tipe yang SEBENARNYA harus cocok dengan yang diklaim. Tanpa ini,
        // GIF berlabel png lolos — perbedaan kecil, tapi artinya label di
        // data URI masih menentukan nama berkas sementara isinya lain.
        $tipeAsli = [
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF  => 'gif',
        ][$ukuran[2]] ?? null;

        if ($tipeAsli === null || $tipeAsli !== $ekstensi) {
            throw ValidationException::withMessages([
                'photo_url' => ['Jenis gambar tidak cocok dengan isinya.'],
            ]);
        }

        // Nama berkas memuat ID pohon supaya mudah ditelusuri saat memeriksa
        // folder langsung, dan sebuah string acak supaya dua unggahan untuk
        // pohon yang sama pada detik yang sama tidak saling menimpa. Nama acak
        // itu juga yang membuat berkasnya aman disimpan peramban selamanya:
        // isi sebuah nama tidak pernah berubah.
        $dasar = sprintf(
            '%s_%s.webp',
            preg_replace('/[^A-Za-z0-9\-]/', '', $treeId),
            Str::lower(Str::random(10))
        );

        [$tampil, $kecil] = self::olah($biner, $tipeAsli);

        // Nama berkas tidak pernah dipakai ulang, jadi peramban dan CDN boleh
        // menyimpannya setahun penuh tanpa bertanya lagi. Opsi ini dibaca
        // oleh R2; disk lokal mengabaikannya.
        $opsi = ['ContentType' => 'image/webp', 'CacheControl' => 'public, max-age=31536000, immutable'];
        self::disk()->put(self::FOLDER . '/' . $dasar, $tampil, $opsi);
        self::disk()->put(self::FOLDER . '/' . self::KECIL . '/' . $dasar, $kecil, $opsi);

        // URL penuh, bukan path relatif: frontend berjalan di origin yang
        // BERBEDA dari API (5173 vs 8000), jadi path relatif akan menunjuk ke
        // server frontend yang tidak punya berkasnya. URL versi kecil tidak
        // disimpan — ia diturunkan dari URL ini oleh kecil().
        return self::disk()->url(self::FOLDER . '/' . $dasar);
    }

    /**
     * Disk tujuan: "public" di laptop, "r2" (Cloudflare) di server online.
     * Diatur lewat PHOTO_DISK; lihat config/filesystems.php.
     */
    public static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(config('filesystems.photo_disk', 'public'));
    }

    /**
     * Nama berkas dari URL foto milik kita, atau null kalau URL itu bukan
     * foto yang dibuat simpan(). Bentuk URL-nya berbeda per disk —
     * `http://localhost:8000/storage/foto-pohon/x.webp` di laptop,
     * `https://pub-….r2.dev/foto-pohon/x.webp` di R2 — tapi keduanya diakhiri
     * `/foto-pohon/<nama>`. Nama yang kita buat hanya berisi huruf, angka,
     * tanda hubung, dan garis bawah, jadi pola ketat ini tidak akan cocok
     * dengan URL luar yang kebetulan memuat kata "foto-pohon".
     */
    public static function namaBerkas(?string $photoUrl): ?string
    {
        if (! $photoUrl || ! preg_match('~/' . self::FOLDER . '/([A-Za-z0-9_\-]+\.(?:webp|png|jpe?g|gif))$~', $photoUrl, $m)) {
            return null;
        }
        return $m[1];
    }

    /**
     * URL versi kecil (320 px) dari sebuah foto, untuk daftar, kartu, dan
     * linimasa. Foto yang tidak dibuat oleh simpan() versi WebP — data URI
     * lama, URL luar, atau JPEG dari sebelum perubahan ini — tidak punya
     * versi kecil, jadi URL aslinya yang dikembalikan.
     */
    public static function kecil(?string $photoUrl): ?string
    {
        $nama = self::namaBerkas($photoUrl);
        if ($nama === null || ! str_ends_with($nama, '.webp')) {
            return $photoUrl;
        }
        return substr($photoUrl, 0, -strlen($nama)) . self::KECIL . '/' . $nama;
    }

    /**
     * Menyeragamkan foto sebelum disimpan, apa pun yang dikirim peramban:
     * diputar sesuai orientasi kamera, diperkecil, dan disimpan ulang sebagai
     * WebP — sekali ukuran tampil (sisi terpanjang 1024 px) dan sekali ukuran
     * kecil (320 px).
     *
     * Terukur pada foto dokumentasi lapangan (rata-rata asli 386 KB): versi
     * tampil ±120 KB, versi kecil ±14 KB. Halaman yang memuat enam foto kecil
     * cukup mengunduh ±85 KB, bukan ±720 KB.
     *
     * Menyimpan ulang lewat GD juga MEMBUANG seluruh metadata, termasuk
     * koordinat GPS yang ditanam kamera ponsel. Foto pohon tampil di halaman
     * publik; lokasi persis tempat petani berdiri saat memotret — sering
     * kebunnya sendiri, kadang rumahnya — tidak boleh ikut terbit.
     *
     * @return array{0: string, 1: string} [biner WebP tampil, biner WebP kecil]
     */
    private static function olah(string $biner, string $tipe): array
    {
        $gambar = @imagecreatefromstring($biner);
        if ($gambar === false) {
            throw ValidationException::withMessages([
                'photo_url' => ['Gambar tidak bisa dibaca. Coba foto ulang atau pilih berkas lain.'],
            ]);
        }

        // Kamera ponsel menyimpan foto "miring" dan menandai arah tegaknya di
        // EXIF. GD tidak membaca tanda itu, jadi tanpa ini foto tegak tampil
        // terbaring. Hanya JPEG yang membawa EXIF orientasi.
        if ($tipe === 'jpg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($biner));
            $putar = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
            if ($putar !== 0) {
                $tegak = imagerotate($gambar, $putar, 0);
                imagedestroy($gambar);
                $gambar = $tegak;
            }
        }

        $hasil = [
            self::perkecil($gambar, self::SISI_TAMPIL, self::MUTU_TAMPIL),
            self::perkecil($gambar, self::SISI_KECIL, self::MUTU_KECIL),
        ];
        imagedestroy($gambar);
        return $hasil;
    }

    private static function perkecil(\GdImage $sumber, int $sisiMaks, int $mutu): string
    {
        $l = imagesx($sumber);
        $t = imagesy($sumber);
        $skala = min(1, $sisiMaks / max($l, $t));   // tidak pernah memperbesar
        $lBaru = max(1, (int) round($l * $skala));
        $tBaru = max(1, (int) round($t * $skala));

        $kanvas = imagecreatetruecolor($lBaru, $tBaru);
        // Pertahankan transparansi PNG/WebP; WebP mendukung kanal alfa.
        imagealphablending($kanvas, false);
        imagesavealpha($kanvas, true);
        imagecopyresampled($kanvas, $sumber, 0, 0, 0, 0, $lBaru, $tBaru, $l, $t);

        ob_start();
        imagewebp($kanvas, null, $mutu);
        $webp = ob_get_clean();
        imagedestroy($kanvas);
        return $webp;
    }

    /**
     * Menghapus berkas yang pernah disimpan di sini.
     *
     * Aman dipanggil untuk nilai apa pun: data URI lama dan URL luar diabaikan
     * karena tidak ada berkas milik kita untuk dihapus. Tanpa penjagaan itu,
     * menghapus pohon berfoto lama akan melempar galat.
     */
    public static function hapus(?string $photoUrl): void
    {
        $nama = self::namaBerkas($photoUrl);
        if ($nama === null) {
            return;
        }

        // Versi kecilnya ikut dihapus. Menghapus berkas yang tidak ada (foto
        // lama tanpa versi kecil) bukan galat, baik di disk lokal maupun R2.
        self::disk()->delete([
            self::FOLDER . '/' . $nama,
            self::FOLDER . '/' . self::KECIL . '/' . $nama,
        ]);
    }
}
