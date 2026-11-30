# Backend — Giricahyo Carbon

REST API untuk dasbor manajemen karbon komunitas **Koperasi Griya Jati Rasa,
Desa Giricahyo, Gunungkidul**: inventaris pohon, perhitungan serapan karbon,
dana karbon, gaji karbon petani, dan sertifikat adopsi pohon untuk pembeli.

Frontend-nya repositori terpisah:
[jomblok/giricahyo_test1](https://github.com/jomblok/giricahyo_test1) (React).

| | |
|---|---|
| Kerangka | Laravel 11, PHP **8.2.35+** |
| Basis data | MySQL / MariaDB |
| Autentikasi | JWT (`tymon/jwt-auth`) |
| Impor/ekspor survei | `phpoffice/phpspreadsheet` (butuh ekstensi `gd` dan `zip`) |
| Hosting | Railway — dibangun oleh Railpack, dijalankan FrankenPHP |

---

## Struktur direktori

```
giricahyo-backend/
├── app/
│   ├── Console/Commands/          4 perintah artisan (lihat "Perintah artisan")
│   ├── Http/
│   │   ├── Controllers/           15 controller
│   │   └── Middleware/
│   │       ├── JwtMiddleware      cek token + peran
│   │       ├── SecurityHeaders    header keamanan tiap respons
│   │       └── ServerTiming       rincian waktu per permintaan (opsional)
│   └── Models/                    15 model Eloquent + User
├── bootstrap/app.php              susunan middleware, penanganan galat JSON
├── database/
│   ├── migrations/                34 berkas
│   └── seeders/                   10 berkas
├── routes/api.php                 63 endpoint
└── .env.example                   semua variabel beserta penjelasannya
```

---

## Rumus karbon

Satu-satunya tempat CO₂ dihitung adalah **`Tree::hitungCo2()`**
(`app/Models/Tree.php`). Jangan membuat jalur perhitungan kedua — dua bagian
dasbor akan menampilkan angka berbeda untuk pohon yang sama.

```
AGB = 0,0673 × (ρ × D² × H)^0,976     biomassa di atas tanah (Chave dkk. 2014)
BGB = AGB × 0,26                      biomassa akar
TB  = AGB + BGB                       biomassa total
C   = TB × 0,5                        stok karbon
CO₂ = C × 44/12                       setara CO₂
```

`D` = DBH (cm), `H` = tinggi (m), `ρ` = densitas kayu (g/cm³) dari katalog
jenis. 44/12 adalah perbandingan massa molekul CO₂ terhadap atom C, ditulis
sebagai pecahan alih-alih 3,67 yang sudah dibulatkan.

Konstanta 0,26 / 0,5 / 44⁄12 **sama dengan yang dipakai tim survei lapangan**
di berkas Excel-nya. Sebelum November 2026 aplikasi memakai 0,24 / 0,47 / 3,67,
sehingga setiap angkanya ±7,4% di bawah hitungan tim lapangan. Migrasi
`2026_10_29_000000_recalculate_carbon_with_field_constants` menghitung ulang
seluruh data lama dari DBH, tinggi, dan ρ yang tersimpan.

Contoh, pohon `GJR-L1-003` (Jati, D = 19 cm, H = 7,5 m, ρ = 0,6), dihitung
langsung oleh `Tree::hitungCo2()`:

```
ρ × D² × H = 0,6 × 19² × 7,5          = 1.624,50
AGB = 0,0673 × 1.624,50^0,976          =    91,55 kg
BGB = 91,55 × 0,26                     =    23,80 kg
TB  = 91,55 + 23,80                    =   115,36 kg
C   = 115,36 × 0,5                     =    57,68 kg
CO₂ = 57,68 × 44/12                    =   211,49 kg
```

(Angka antara dibulatkan untuk tampilan; perhitungannya memakai nilai penuh.)

---

## Hal yang jangan diubah tanpa berpikir dua kali

**`Tree::hitungCo2()`** — lihat bagian di atas. Bila konstantanya diubah, tulis
migrasi yang menghitung ulang data lama, seperti migrasi 2026_10_29.

**`TreeAdoption::generateCertNo()`** membuat nomor sertifikat
`GJR-CERT-{TAHUN}-{NNNN}`. Nomornya diambil dari tabel `certificate_sequences`
di dalam transaksi ber-`lockForUpdate()`, bukan dari `COUNT(*) + 1`: dua admin
yang menekan Simpan pada detik yang sama akan mendapat nomor kembar kalau
memakai cara menghitung. Nomor yang pernah dipakai tidak didaur ulang.

**`TIER_MONTHS` / `FIXED_PACKAGE_MONTHS`** di `TreeAdoption.php` menentukan masa
berlaku sertifikat: paket adopsi pohon, tourism, dan ESG **12 bulan**; Basic
Carbon 1 / 3 / 6 bulan. Tanggal berakhirnya dihitung sekali saat sertifikat
dibuat lalu disimpan.

**`FIXED_PACKAGE_PRICES`** menyimpan nama paket Tree Adoption gaya lama. Jangan
dihapus — sertifikat yang sudah terbit menyimpan nama itu, dan tanpa tabel ini
harganya berubah jadi `null` saat ditampilkan ulang.

---

## Pola otorisasi

Setiap endpoint yang menerima `{id}` milik orang lain **wajib** memakai bentuk
daftar-putih:

```php
$boleh = $account->role === 'admin'
      || ($account->role === 'farmer' && $account->linked_id === $id);

if (! $boleh) {
    return response()->json(['message' => '…'], 403);
}
```

Bentuk sebaliknya — *"kalau peran X dan bukan miliknya, tolak"* — pernah dipakai
di sini dan terbukti bocor: setiap peran yang tidak disebut lolos tanpa
diperiksa.

Identitas selalu diambil dari token (`$request->attributes->get('account')`),
tidak pernah dari parameter yang dikirim peramban.

---

## Endpoint

63 endpoint di bawah `/api`. **Akses**: *publik* = tanpa login; *admin* = khusus
admin (middleware `jwt:admin`); *semua peran* = login dengan peran apa pun,
lalu controller sendiri membatasi data per peran (petani hanya pohonnya,
pembeli hanya adopsinya). Semua rute melewati pembatas laju 600 permintaan per
menit per IP; login dibatasi lebih ketat.

<details>
<summary>Daftar lengkap</summary>

| Metode | Endpoint | Akses | Controller |
|---|---|---|---|
| GET | `/api/accounts` | admin | AccountController@index |
| POST | `/api/accounts` | admin | AccountController@store |
| PATCH | `/api/accounts/{id}/activate` | admin | AccountController@activate |
| PATCH | `/api/accounts/{id}/deactivate` | admin | AccountController@deactivate |
| PATCH | `/api/accounts/{id}/password` | admin | AccountController@updatePassword |
| GET | `/api/adoptions` | admin | TreeAdoptionController@index |
| POST | `/api/adoptions` | semua peran | TreeAdoptionController@store |
| GET | `/api/adoptions/expiring` | semua peran | TreeAdoptionController@expiring |
| GET | `/api/adoptions/pohon-saya` | semua peran | TreeAdoptionController@pohonSaya |
| DELETE | `/api/adoptions/{id}` | admin | TreeAdoptionController@destroy |
| POST | `/api/adoptions/{id}/renew` | semua peran | TreeAdoptionController@renew |
| PATCH | `/api/adoptions/{id}/verify` | admin | TreeAdoptionController@verify |
| GET | `/api/audit-logs` | admin | AuditLogController@index |
| POST | `/api/auth/login` | publik | AuthController@login |
| POST | `/api/auth/logout` | semua peran | AuthController@logout |
| GET | `/api/auth/me` | semua peran | AuthController@me |
| GET | `/api/buyers` | admin | BuyerController@index |
| GET | `/api/buyers/{id}` | semua peran | BuyerController@show |
| POST | `/api/buyers/{id}/share` | semua peran | BuyerController@terbitkanToken |
| DELETE | `/api/buyers/{id}/share` | semua peran | BuyerController@cabutToken |
| GET | `/api/carbon-fund/distribution` | admin | CarbonFundController@distribution |
| GET | `/api/carbon-fund/income` | admin | CarbonFundController@income |
| POST | `/api/carbon-fund/income` | admin | CarbonFundController@storeIncome |
| PATCH | `/api/carbon-fund/income/{id}` | admin | CarbonFundController@updateIncome |
| DELETE | `/api/carbon-fund/income/{id}` | admin | CarbonFundController@destroyIncome |
| GET | `/api/carbon-fund/summary` | admin | CarbonFundController@summary |
| GET | `/api/carbon-fund/transparansi` | semua peran | CarbonFundController@transparansi |
| GET | `/api/carbon-salaries` | admin | CarbonSalaryController@index |
| POST | `/api/carbon-salaries/compute` | admin | CarbonSalaryController@compute |
| GET | `/api/dampak-publik/{token}` | publik | BuyerController@dampakPublik |
| GET | `/api/dashboard/summary` | admin | DashboardController@summary |
| GET | `/api/dashboard/trend` | admin | DashboardController@trend |
| GET | `/api/farmers` | admin | FarmerController@index |
| GET | `/api/farmers/perbandingan` | semua peran | FarmerController@perbandingan |
| GET | `/api/farmers/{id}` | semua peran | FarmerController@show |
| GET | `/api/farmers/{id}/profil-publik` | semua peran | FarmerController@profilPublik |
| PATCH | `/api/farmers/{id}/status` | admin | FarmerController@updateStatus |
| GET | `/api/measurement-cycles` | semua peran | MeasurementCycleController@index |
| POST | `/api/measurement-cycles` | admin | MeasurementCycleController@store |
| PATCH | `/api/measurement-cycles/{id}` | admin | MeasurementCycleController@update |
| GET | `/api/measurement-cycles/{id}/breakdown` | admin | MeasurementCycleController@breakdown |
| GET | `/api/notifications` | semua peran | NotificationController@index |
| PATCH | `/api/notifications/read-all` | semua peran | NotificationController@readAll |
| PATCH | `/api/notifications/{id}/read` | semua peran | NotificationController@read |
| GET | `/api/public/stats` | publik | PublicController@stats |
| GET | `/api/reports` | semua peran | TreeReportController@index |
| POST | `/api/reports` | semua peran | TreeReportController@store |
| PATCH | `/api/reports/{id}/review` | admin | TreeReportController@review |
| GET | `/api/species` | semua peran | SpeciesController@index |
| POST | `/api/species` | admin | SpeciesController@store |
| PATCH | `/api/species/{id}` | admin | SpeciesController@update |
| DELETE | `/api/species/{id}` | admin | SpeciesController@destroy |
| GET | `/api/trees` | semua peran | TreeController@index |
| POST | `/api/trees` | admin | TreeController@store |
| GET | `/api/trees/available` | semua peran | TreeController@available |
| GET | `/api/trees/map` | semua peran | TreeController@map |
| GET | `/api/trees/{id}` | semua peran | TreeController@show |
| PATCH | `/api/trees/{id}` | admin | TreeController@update |
| DELETE | `/api/trees/{id}` | admin | TreeController@destroy |
| GET | `/api/trees/{id}/growth` | semua peran | TreeController@growth |
| PATCH | `/api/trees/{id}/health` | admin | TreeController@updateHealth |
| POST | `/api/trees/{id}/photos` | semua peran | TreeController@storePhoto |
| GET | `/api/trees/{id}/public` | publik | TreeController@showPublic |

</details>

Tabel ini dibuat dari `php artisan route:list --path=api`. Jalankan perintah itu
bila ragu — rutenya yang benar, bukan dokumen ini.

---

## Menjalankan secara lokal

Butuh **PHP 8.2.35 atau lebih baru**, MySQL/MariaDB, dan ekstensi `pdo_mysql`,
`mbstring`, `openssl`, `fileinfo`, `gd`, `zip`. Batas bawah versi itu bukan
formalitas: PHP 8.2.12–8.2.34 rentan PHP2Shell (CVE-2026-109618/109619), RCE
tanpa login yang sudah dieksploitasi. Periksa dengan `php -v` sebelum mulai.

```bash
# 1. Dependensi. composer.phar ikut di repo, jadi Composer global tidak wajib.
php composer.phar install

# 2. Environment
cp .env.example .env
php artisan key:generate
php artisan jwt:secret

# 3. Buat basis data kosong dengan nama sesuai DB_DATABASE di .env,
#    lalu isi DB_USERNAME / DB_PASSWORD.

# 4. Tabel + data demo — HANYA pada basis data kosong, lihat bagian Seeder
php artisan migrate --seed

# 5. Server
php artisan serve --host=127.0.0.1 --port=8000
```

`--host=127.0.0.1` disengaja: frontend memanggilnya lewat proxy Vite
(`/api` → `127.0.0.1:8000`), jadi backend tidak perlu terlihat dari jaringan.

**Nyalakan OPcache** di `php.ini` (`zend_extension=opcache`, `opcache.enable=1`,
`opcache.enable_cli=1`). Terukur di Windows/XAMPP: setiap permintaan turun dari
±0,25 dtk menjadi ±0,04 dtk. Biarkan `opcache.revalidate_freq` pada bawaannya
(2) — nilai 0 membuat setiap permintaan memeriksa ratusan berkas dan memakan
separuh keuntungannya.

Akun demo ada di `database/seeders/AccountSeeder.php`. **Kata sandinya
publik** — tertulis di repositori ini — jadi wajib diganti sebelum dipakai
sungguhan.

---

## Variabel lingkungan penting

Daftar lengkap beserta penjelasannya ada di `.env.example`.

| Variabel | Nilai produksi | Kenapa |
|---|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | `APP_DEBUG=true` membocorkan jejak galat dan konfigurasi |
| `APP_KEY`, `JWT_SECRET` | baru, jangan disalin dari laptop | |
| `DB_HOST`, `DB_PORT` | jaringan **privat** (di Railway: `${{MySQL.MYSQLHOST}}` dan `${{MySQL.MYSQLPORT}}`) | lewat proxy publik, setiap permintaan ber-database terukur 4–21 dtk |
| `CACHE_STORE` | `file` | bawaan Laravel (`database`) membuat pembatas laju dan cache menulis ke MySQL di setiap permintaan |
| `FRONTEND_URL` / `CORS_ALLOWED_ORIGINS` | domain Vercel | izin CORS |
| `SERVER_TIMING` | `false` (nyalakan sementara saat menyelidiki) | lihat "Mendiagnosis kelambatan" |
| `RAILPACK_PHP_EXTENSIONS` | `gd,zip` (khusus Railway) | lihat "Deploy ke Railway" |

---

## Deploy ke Railway

Railway membangun repositori ini dengan **Railpack**: PHP dijalankan FrankenPHP,
`config:cache` / `route:cache` dibuat otomatis, dan **`php artisan migrate`
berjalan sendiri setiap kali start** (tanpa `db:seed`). Akibatnya:

- Migrasi baru langsung berlaku di basis data produksi begitu push ke `main`.
  Tulis migrasi data dengan hati-hati dan sediakan `down()`.
- Push ke `main` = deploy produksi. Backend tidak melayani ±1–2 menit selama
  deploy.

**Ekstensi PHP.** Sejak akhir November 2026 Railpack tidak lagi memasang `gd`
dan `zip` hanya dari `ext-*` di `composer.json`; build berhenti dengan
*"phpoffice/phpspreadsheet requires ext-gd — it is missing from your system"*.
Isi variabel layanan `RAILPACK_PHP_EXTENSIONS=gd,zip`. Bila build gagal karena
ekstensi lain, tambahkan namanya ke daftar itu, dipisah koma.

`nixpacks.toml` masih ada untuk pembangun Nixpacks lama; Railpack mengabaikannya.

---

## Mendiagnosis kelambatan

Dengan `SERVER_TIMING=true`, setiap respons `/api` membawa header
`Server-Timing`, terbaca di DevTools → Network → (permintaan) → Timing:

| Bagian | Arti |
|---|---|
| `boot` | waktu menyalakan Laravel (puluhan ms bila OPcache aktif) |
| `db-first` | query pertama, **termasuk membuka sambungan** MySQL |
| `db` | total semua query, beserta jumlahnya |
| `total` | seluruh permintaan |

`db-first` jauh di atas query lainnya berarti sambungannya yang lambat; `db`
besar dengan banyak query berarti endpoint-nya terlalu sering bertanya ke basis
data. Matikan lagi setelah selesai.

---

## Migrasi data penting

| Migrasi | Isi |
|---|---|
| `2026_10_07_100000_add_provenance_to_carbon_measurements` | setiap pengukuran menyimpan masukannya (DBH, tinggi, ρ) dan asal-usulnya |
| `2026_10_29_000000_recalculate_carbon_with_field_constants` | hitung ulang CO₂ seluruh pohon dan pengukuran dengan konstanta tim lapangan; `carbon_salaries` (catatan pembayaran) sengaja tidak disentuh |
| `2026_10_29_010000_drop_trend_data_and_rename_admin` | hapus tabel `trend_data` (angka isian lama grafik tren; grafik kini dihitung dari pengukuran) dan ganti nama akun admin menjadi "Koperasi Griya Jati Rasa" |

---

## Seeder

`DatabaseSeeder` memanggil 9 seeder berurutan dan menghasilkan satu sistem demo
yang lengkap. Seeder memakai `DB::table()->insert()` dengan ID tetap, jadi
**hanya boleh dijalankan pada basis data kosong** — kalau tidak, ia berhenti di
`Duplicate entry 'F001' for key 'PRIMARY'`.

`TreeSeeder` membuat 10 pohon contoh berpola `GJR-001-001`. Data survei yang
sesungguhnya berasal dari `import:tree-survey` dan berpola `GJR-L1-…`. Jangan
menjalankan seeder di atas data survei.

---

## Perintah artisan

| Perintah | Kegunaan |
|---|---|
| `php artisan import:tree-survey berkas.xlsx [--dry-run]` | impor survei lapangan; `--dry-run` hanya menampilkan hasil baca. Menulis `storage/app/tree-survey-import-log.csv` yang membandingkan CO₂ aplikasi dengan angka Excel tim lapangan per pohon |
| `php artisan export:tree-survey` | ekspor data pohon ke CSV yang bisa dibuka Excel |
| `php artisan db:backup` | cadangkan basis data ke berkas .sql dan buang cadangan lama |
| `php artisan audit:keamanan` | periksa lima hal keamanan yang wajib dibereskan sebelum go-live |

---

## Konvensi respons

Pesan galat memakai Bahasa Indonesia dan menyebut apa yang harus dilakukan,
bukan hanya apa yang salah. Proyek ini tidak memasang berkas bahasa Indonesia
untuk Laravel, jadi **tulis pesan validasi sendiri** di setiap `validate()`
(contoh: `AuthController`, `SpeciesController`) — tanpa itu pengguna membaca
pesan bawaan berbahasa Inggris.

Sebagian besar endpoint membalas `{ message, data }`. Pengecualiannya
`GET /trees/{id}/public`, yang membalas objek datar tanpa pembungkus.
