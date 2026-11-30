<?php

use App\Models\Tree;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Menghitung ulang angka karbon yang tersimpan dengan konstanta tim lapangan.
 *
 * Tree::hitungCo2() berganti dari BGB ×0.24, C ×0.47, CO₂ ×3.67 menjadi
 * BGB ×0.26, C ×0.5, CO₂ ×44/12 — konstanta yang dipakai tim survei di
 * berkas Excel-nya. Tanpa migrasi ini basis data memuat dua generasi angka:
 * pohon lama dengan rumus lama, pohon baru dengan rumus baru, dan rantai
 * hitungan di halaman pohon menampilkan "BGB = AGB × 0,26" di samping BGB
 * yang sebenarnya dihitung dengan 0,24.
 *
 * Yang dihitung ulang, dari MASUKAN yang tersimpan (DBH, tinggi, ρ) — bukan
 * dengan mengalikan hasil lama dengan suatu faktor, supaya hasilnya persis
 * sama dengan yang akan dihasilkan Tree::hitungCo2() untuk pohon baru:
 *   - trees.co2_eq_kg
 *   - carbon_measurements: agb, bgb, total biomassa, stok karbon, CO₂ —
 *     hanya baris yang masukannya tercatat. Baris "tidak_tercatat" (tanpa
 *     DBH/tinggi/ρ) dibiarkan: tanpa masukan, angka barunya hanya tebakan.
 *
 * Yang SENGAJA tidak disentuh: carbon_salaries. Itu catatan pembayaran yang
 * sudah terjadi; mengubah total CO₂-nya sesudahnya berarti menulis ulang
 * sejarah keuangan. Gaji periode berikutnya otomatis memakai angka baru.
 * (Proporsi per petani tidak berubah: semua pohon naik dengan faktor yang
 * sama, ±8%.)
 *
 * Aman dijalankan ulang: hasilnya ditentukan sepenuhnya oleh masukan.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->hitungUlang(fn ($d, $h, $rho) => Tree::hitungCo2($d, $h, $rho));
    }

    /**
     * Kembali ke konstanta lama. Disalin di sini, bukan dipanggil dari
     * Tree::hitungCo2(), karena fungsi itu sekarang sudah memakai yang baru.
     */
    public function down(): void
    {
        $this->hitungUlang(function ($d, $h, $rho) {
            $agb = 0.0673 * pow($rho * $d * $d * $h, 0.976);
            $bgb = $agb * 0.24;
            $tb  = $agb + $bgb;
            $c   = $tb * 0.47;
            return [
                'agb_kg'           => round($agb, 2),
                'bgb_kg'           => round($bgb, 2),
                'total_biomass_kg' => round($tb, 2),
                'carbon_stock_kg'  => round($c, 2),
                'co2_eq_kg'        => round($c * 3.67, 2),
            ];
        });
    }

    private function hitungUlang(callable $rumus): void
    {
        DB::transaction(function () use ($rumus) {
            DB::table('trees')
                ->whereNotNull('dbh_cm')->whereNotNull('height_m')->whereNotNull('density_rho')
                ->orderBy('id')
                ->each(function ($t) use ($rumus) {
                    $hasil = $rumus((float) $t->dbh_cm, (float) $t->height_m, (float) $t->density_rho);
                    DB::table('trees')->where('id', $t->id)->update(['co2_eq_kg' => $hasil['co2_eq_kg']]);
                });

            DB::table('carbon_measurements')
                ->whereNotNull('dbh_cm')->whereNotNull('height_m')->whereNotNull('density_rho')
                ->orderBy('id')
                ->each(function ($m) use ($rumus) {
                    $hasil = $rumus((float) $m->dbh_cm, (float) $m->height_m, (float) $m->density_rho);
                    DB::table('carbon_measurements')->where('id', $m->id)->update([
                        'agb_kg'           => $hasil['agb_kg'],
                        'bgb_kg'           => $hasil['bgb_kg'],
                        'total_biomass_kg' => $hasil['total_biomass_kg'],
                        'carbon_stock_kg'  => $hasil['carbon_stock_kg'],
                        'co2_eq_kg'        => $hasil['co2_eq_kg'],
                    ]);
                });
        });

        // Angka halaman login disimpan 5 menit (PublicController::stats).
        // Tanpa ini, total CO₂ lama masih tampil sampai simpanannya habis.
        Cache::forget('public.stats');
    }
};
