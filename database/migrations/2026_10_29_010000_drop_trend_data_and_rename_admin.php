<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dua pembersihan dari laporan uji UI/UX.
 *
 * 1. Tabel trend_data dihapus. Isinya angka isian dari seeder (1.240–1.935
 *    pohon, 18–89 t CO₂) yang selama ini digambar sebagai grafik tren dan
 *    melahirkan "+25,4% vs periode lalu" di kartu KPI (temuan F23). Grafik
 *    kini dihitung langsung dari pengukuran (DashboardController::trend),
 *    jadi tabel ini tidak dibaca siapa pun lagi — dan membiarkannya berarti
 *    angka palsu itu menunggu dipakai ulang oleh orang berikutnya.
 *
 * 2. Akun admin "Koperasi Giricahyo" berganti nama menjadi "Koperasi Griya
 *    Jati Rasa", nama lembaga yang dipakai di kaki halaman dan dokumen PKM
 *    (temuan F34). Hanya baris yang namanya PERSIS nama lama yang diubah:
 *    kalau pengurus sudah menggantinya sendiri lewat menu Pengguna, nama
 *    pilihan mereka tidak ditimpa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('trend_data');

        DB::table('accounts')
            ->where('role', 'admin')
            ->where('name', 'Koperasi Giricahyo')
            ->update(['name' => 'Koperasi Griya Jati Rasa']);
    }

    public function down(): void
    {
        // Strukturnya dikembalikan, isinya tidak: angka isian itu memang
        // tidak pernah benar.
        Schema::create('trend_data', function (Blueprint $table) {
            $table->id();
            $table->year('year')->unique();
            $table->decimal('total_co2_ton', 10, 2)->default(0);
            $table->integer('certificates_sold')->default(0);
            $table->integer('total_trees')->default(0);
            $table->timestamps();
        });

        DB::table('accounts')
            ->where('role', 'admin')
            ->where('name', 'Koperasi Griya Jati Rasa')
            ->update(['name' => 'Koperasi Giricahyo']);
    }
};
