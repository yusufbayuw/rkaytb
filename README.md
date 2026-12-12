# RKA Platform

Aplikasi Rencana Kerja dan Anggaran dengan Laravel 13, Filament 5, dan Livewire 4. Modul RKA existing tetap tersedia bersama Workspace RKA untuk organisasi, anggaran, sharing budget, jurnal, approval, rekonsiliasi, closing, narasi, bukti privat, dan Buku RKA.

Modul Employee KPI Score, Employee, KPI Target, dan Position telah dihapus pada 13 November 2026, termasuk resource, halaman, model, event, listener, dan fixture terkait. Panel memiliki 13 resource aktif. Migrasi serta tabel historis pegawai dipertahankan untuk kompatibilitas database existing; penghapusan modul tidak menghapus data historis. Audit lama tetap dapat dibaca dan diekspor. Analisis anggaran dan realisasi di Workspace merupakan bagian dari alur keuangan RKA, bukan modul KPI. Pengaturan historis dan snapshot publikasi lama dibaca tanpa penulisan ulang; siklus dan buku baru menggunakan nomenklatur anggaran.

## Kebutuhan

- PHP 8.4 dan Composer 2.
- Ekstensi PHP: bcmath, ctype, curl, dom, fileinfo, filter, gd, iconv, intl, json, mbstring, openssl, pdo_mysql/pdo_sqlite, simplexml, tokenizer, xml, xmlreader, xmlwriter, zip, zlib.
- Node.js 24 LTS dan npm untuk membangun aset.
- SQLite untuk instalasi lokal atau MySQL 8 untuk server. CI memeriksa MySQL 8.0 dan 8.4.
- Untuk unggahan 10 MB: `upload_max_filesize=12M`, `post_max_size=16M`; rekomendasi `memory_limit=512M` atau lebih.
- Untuk tabel 500 baris dalam mode edit, gunakan `memory_limit=1024M`, `max_execution_time=180`, dan timeout request web server minimal 180 detik. Pilih ukuran halaman lebih kecil untuk penyuntingan yang lebih ringan.

## Instalasi baru di Windows dan Herd

Gunakan PHP 8.4 untuk proyek ini. Dari direktori proyek, `herd isolate 8.4` memilih PHP proyek tanpa mengganti versi aplikasi lain.

```powershell
composer install
if (!(Test-Path .env)) { Copy-Item .env.example .env }
if (!(Test-Path database/database.sqlite)) { New-Item -ItemType File database/database.sqlite }
```

Isi `APP_URL` sesuai alamat lokal. Pada instalasi baru dengan `APP_KEY` kosong, jalankan `php artisan key:generate`. Simpan key yang sudah ada saat melakukan upgrade.

```powershell
php artisan migrate
php artisan rka:install
npm ci
npm run build
```

`rka:install` meminta nama, email, dan kata sandi administrator minimal 12 karakter serta menyiapkan pengaturan teknis dan permission. Pengulangan tidak mengubah administrator yang sudah ada dan tidak menaikkan hak akses akun biasa.

### Data demo untuk latihan/UAT

Pada instalasi interaktif di environment `local`, `testing`, atau `staging`, perintah yang sama menanyakan **Isi data demo lengkap untuk UAT?** Pilih yes untuk mengisi data sintetis, atau no (default) untuk instalasi tanpa contoh. Pilih kata sandi demo bersama minimal 12 karakter, sebaiknya berbeda dari kata sandi superadmin. Tidak ada kata sandi bawaan atau akun demo pada instalasi produksi. Opsi `php artisan rka:install --demo` memilih mode demo secara eksplisit, tetapi bukan perintah baru.

Gunakan database baru yang benar-benar terpisah. Installer menolak mode demo di produksi atau pada database yang sudah memiliki data bisnis/pengguna selain administrator instalasi. Pengulangan demo tidak menambah, mengatur ulang, atau mengganti data yang sudah dibuat.

Data contoh berlabel DEMO: Yayasan, TK, SD, SMP, SMA, Universitas; satu siklus historis closed dan satu siklus aktif; kategori/akun, anggaran bulanan, sharing dan persetujuan unit, revisi kegiatan, jurnal seimbang, rekonsiliasi, Monev, narasi dan Buku RKA. Angka sepenuhnya sintetis dan bukan anggaran/jurnal resmi YTB. Master unit dan akun legacy tersedia; nominal anggaran tidak disalin lagi ke modul legacy. Publikasi resmi tetap memakai pengaturan existing; installer tidak mengaktifkan flag publikasi atau pengiriman email.

Akun demo menggunakan domain `@rka-demo.example.test`. Masuk ke `/admin/login` dengan kata sandi demo yang Anda pilih:

| Role | Awalan email |
|---|---|
| Pemilik organisasi / admin organisasi | owner / admin |
| Penyusun / pemeriksa keuangan | finance / finance-review |
| Pemeriksa narasi / editor / penerbit | reviewer / editor / publisher |
| Kontributor | contributor |
| Penanggung jawab unit | unit-yayasan, unit-tk, unit-sd, unit-smp, unit-sma, unit-univ |

Contoh: `finance-review@rka-demo.example.test`. Superadmin menggunakan email dan kata sandi instalasi sendiri. Buka Workspace RKA, pilih siklus aktif dan gunakan Tugas Saya sesuai role. Untuk memeriksa snapshot historis dan Monev closed, pilih tahun sebelumnya. Akun demo bukan akun fixture browser.

Buka `/admin/login` pada alamat Herd, atau jalankan `php artisan serve`. Administrator dapat membuat unit lama untuk modul legacy dan membuat organisasi serta membership sendiri melalui Workspace RKA. Anggota Workspace tidak wajib memiliki unit legacy.

## Pengujian

```powershell
php artisan test
npm run build
npx playwright install chromium
npm run test:browser
```

PHPUnit memakai SQLite memory secara default. Untuk MySQL, gunakan database **khusus tes** bernama `rka_test`, lalu set `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE=rka_test`, `DB_USERNAME`, dan `DB_PASSWORD` pada environment proses pengujian. Suite migrasi memang menghapus dan membangun ulang database tes yang dibatasi tersebut.

Pengujian browser memakai `.tools/rka_browser.sqlite`, cache file persisten, environment `browser-testing`, dan server sementara port 8771. Runner membangun ulang hanya database browser ini. Akun fixture pengujian otomatis dibuat oleh `BrowserTestSeeder` yang menolak database dan environment lain. Jangan gunakan akun fixture pada instalasi aplikasi; gunakan mode demo `rka:install` di database non-produksi terpisah untuk UAT.

Untuk menyimpan contoh ekspor panjang bagi QA:

```powershell
$env:RKA_EXPORT_QA='1'
php artisan test --filter RkaPlatformBookExportTest
Remove-Item Env:RKA_EXPORT_QA
```

Artefak tersimpan di `.tools/export-qa`, dan tidak masuk Git.

## Role dan pertukaran master data XLSX

Settings → Role menampilkan role global Filament (termasuk `superadmin` dan `admin-keuangan`). `rka:install` dan `rka:sync-permissions` menyiapkan role keuangan global bila belum ada, tanpa mengubah assignment atau permission role existing. Role organisasi (owner, admin, finance, reviewer, editor, publisher, contributor, unit_manager) dikelola melalui Workspace RKA → Pengaturan Organisasi, Unit dan Pengguna. Gunakan tautan Peran organisasi pada daftar role untuk menuju Workspace; jangan membuat salinan role organisasi di Shield.

Pada menu Unit, Akun, Kategori RKA, Permission, Role, Pengguna, dan Setting tersedia Ekspor XLSX, Template XLSX, dan Impor XLSX sesuai kewenangan. Ekspor mengikuti query/filter tabel. Unduh template, isi satu lembar tanpa rumus, lalu impor maksimal 5.000 baris/10 MB. Data identik dilewati; data master/access yang berbeda dengan identitas existing ditolak (ubah melalui UI), dan seluruh transaksi dibatalkan jika ada kesalahan. Setting hanya dapat memperbarui nilai/status pengaturan existing dengan ID/nama yang sesuai; tidak membuat atau mengganti identitas pengaturan. Role/permission menggunakan nama pada guard panel, dipisahkan titik koma. Impor pengguna baru meminta password minimal 12 karakter di kolom password (hapus berkas impor setelah digunakan dan ganti password awal); ekspor tidak menyertakan password/hash dan tidak memperbarui akun existing. Penambahan superadmin melalui impor pengguna dilarang. Pengguna biasa hanya mengekspor data yang berhak dilihat, bukan role global pengguna lain. Pengelolaan akses organisasi tetap menggunakan membership.

## Konfigurasi operasional

Enam plugin pelengkap (Shield, audit, health, pembaca log, sticky header, dan drag scroll) dijelaskan dalam [panduan plugin](docs/FILAMENT_PLUGINS.md). Sesudah upgrade, jalankan `php artisan rka:sync-permissions`; instalasi pertama melalui `rka:install` sudah menjalankannya. Permission lama tetap dipertahankan dan perubahan akses hanya untuk superadmin.

- `FILAMENT_PATH`, `FILAMENT_DOMAIN`, dan `FILAMENT_AUTH_GUARD` mempertahankan kontrak panel existing. Default: `/admin` dan guard `web`.
- Profil tersedia di `/admin/profile`. Endpoint Sanctum `/api/user` serta unduhan buku/bukti tetap dipertahankan.
- Bukti privat tetap berada di disk `local` dengan root `storage/app`.
- Gunakan cache persisten `file` pada satu server atau Redis bersama pada beberapa server. Notifikasi Filament 5 dan deduplikasi email membutuhkan cache yang bertahan lintas request; `array` hanya cocok untuk tes backend.
- Session memakai serialisasi JSON. Pengguna perlu login kembali ketika berpindah dari rilis lama.
- Publikasi resmi dan pengingat email dimatikan secara default. Aktifkan hanya setelah konfigurasi dan verifikasi alur bisnis yang relevan.
- Scheduler: jalankan `php artisan schedule:run` setiap menit. Pengingat berjalan pukul 07.30 menurut `RKA_TIMEZONE`; simulasi tersedia melalui `php artisan rka:remind-tasks --dry-run`.

## Deployment dan rollback

Lingkungan proyek ini adalah lokal untuk pengujian dan aaPanel untuk production. Bangun serta uji release secara lokal menggunakan lockfile. Cadangkan database, seluruh `storage/app`, `.env`, dan `APP_KEY`; siapkan PHP 8.4 serta ekstensi yang sama pada aaPanel.

Template `.env.production.example` disediakan untuk satu server HTTPS dengan MySQL 8. Panduan langkah rilis dan rollback tersedia di [deployment aaPanel](docs/AAPANEL_DEPLOYMENT.md). Template ini tidak mengaktifkan pengiriman email/publikasi resmi.

Pada release produksi, gunakan `composer install --no-dev --optimize-autoloader` dan aset dari `npm ci && npm run build`. Jalankan migrasi maju dengan `php artisan migrate --force`, bersihkan cache permission (`php artisan permission:cache-reset`), lalu bangun cache konfigurasi, route, dan view. Pastikan server dapat menulis `storage` dan `bootstrap/cache`, dan arahkan document root ke `public`.

Selesaikan login, akses peran/unit/organisasi, unggahan, ekspor, dan pengecekan angka secara lokal sebelum beralih ke release baru, lalu lakukan pemeriksaan singkat di production dalam jendela pemeliharaan. Jika perlu rollback, kembalikan pasangan kode, aset, konfigurasi, dan runtime PHP release sebelumnya; jangan menjalankan rollback migrasi atau `migrate:fresh` pada data produksi. Pulihkan database hanya melalui prosedur pemulihan yang telah diverifikasi.

Rincian perubahan dan matriks penerimaan tersedia di [catatan upgrade](docs/LARAVEL_FILAMENT_UPGRADE.md). Sebelum GO LIVE, gunakan [checklist penerimaan operasional](docs/RKA_OPERATIONAL_ACCEPTANCE.md) untuk mencatat bukti verifikasi data, akses, dan alur bisnis. Aturan dan batas fungsi RKA tersedia di [dokumentasi platform](docs/RKA_WHITE_LABEL_IMPLEMENTATION.md).


### Anggaran RKA (Workspace) — satu sumber, beberapa tampilan

Mulai dari menu **Anggaran** (/admin/rka-budget) setelah organisasi, keanggotaan, unit, siklus dan kategori disiapkan di Workspace RKA. Pilih organisasi/tahun/unit, lalu Bulanan (default, kolom periode dan subtotal hierarkis), Rincian (volume/harga/satuan), atau Ringkasan (draf/disetujui per unit/kategori). Pilihan tampilan dan siklus diingat dalam sesi pengguna. Pencarian, status, kategori dan pagination berlaku pada data Workspace yang sama. Subtotal tabel adalah subtotal halaman; Ringkasan mencakup seluruh hasil filter. Rencana belum lengkap ditampilkan sebagai tanda —, bukan nol.

Tambah rincian, koreksi draf, duplikat (mengisi formulir tanpa menyimpan), edit bulan langsung pada satu baris, atau tempel sel Excel (tepat satu baris berisi jumlah bulan dalam siklus, desimal titik, tanpa pemisah ribuan). Simpan bulan menghitung nominal tahunan; jika volume × harga berubah, gunakan koreksi rincian. Draf dan reviewer independen menggunakan layanan existing. Salin tahun lalu hanya untuk unit kosong dengan siklus Januari–Desember, maksimal 500 rincian approved; status persetujuan tidak disalin, periode dan jadwal dipindahkan ke tahun tujuan. Ubah angka tahun baru melalui draf/revisi, bukan mengedit historis.

Impor XLSX menyediakan format Anggaran lengkap (template existing) dan Detail (contoh ADM: root, child, kode akun dengan header kosong, URAIAN, bulan 1–12). Pilih satu unit dan tahun; baca kelompok Detail (satu root utama dengan child 0 atau kosong), petakan ke kategori siklus (harus kosong), periksa nominal langsung pada induk dan konfirmasi hanya jika tambahan tersendiri, lalu pratinjau dan impor draf. Struktur arbitrer ditampilkan sebagai kelompok/subkelompok dengan path gabungan; path yang melebihi batas model ditolak, tidak dipotong. Tidak ada subtotal yang disalin sebagai nominal, tidak menyalin data atau persetujuan legacy. Batas 500 rincian/5 MB; nilai tanpa rumus, kode akun sebagai teks.

Ekspor Anggaran mengambil semua rincian satu unit (bukan hanya halaman/filter); data yang belum dijadwalkan tetap kosong. Ekspor Detail hanya tersedia untuk siklus Januari–Desember dan menolak rencana yang tidak lengkap; menyertakan juga lembar Anggaran lengkap agar volume/harga/jadwal kegiatan dapat dipertahankan saat pertukaran. Impor tetap menambah draf dan menolak duplikat, bukan mengganti data existing. Reviewer, editor, kontributor dan penerbit tetap memakai pekerjaan sesuai role di Workspace; menu Anggaran hanya bagi role finansial atau unit_manager.

Menu RKA Lama tetap tersedia dengan kewenangan existing selama transisi. Jangan menginput ulang anggaran yang sama; gunakan mapping legacy yang telah disetujui pemilik data sebelum menutup alur lama. Tidak ada pemindahan data produksi otomatis.


### Transisi menuju satu sumber anggaran

Untuk organisasi yang sudah menggunakan RKA lama, mulai dari Workspace RKA → Master RKA. Unit Workspace berlaku untuk semua siklus. Gunakan **Gunakan unit RKA lama** hanya bila yakin unit sumber milik organisasi tersebut: pilih unit existing, atau biarkan kosong untuk membuat dari nama lama bila belum ada. Hubungan unit dicatat pada atribut unit Workspace dan audit; hubungan berbeda/duplikat ditolak. Tidak ada sinkronisasi dua arah atau perubahan nama/unit di sumber. Jika master kategori siklus pertama masih kosong dan belum ada anggaran, **Gunakan kategori lama** mengisi formulir dari kode kategori legacy aktif. Keuangan memeriksa klasifikasi investasi dan sharing lalu menyimpan. Siklus berikutnya membawa profil kategori valid dari siklus sebelumnya.

Menu Data Lama hanya untuk pemeliharaan transisi dan arsip. Pintasan Workspace (Anggaran, Master RKA, Narasi, Sharing, Jurnal, Monev, Buku, Closing, Arsip & migrasi) mengikuti kewenangan yang sudah ada. Pintasan membuka bagian relevan pada halaman yang sama; pemeriksaan, revisi dan persetujuan tetap memakai layanan existing.

Superadmin dengan role keuangan organisasi membuka **Arsip & migrasi → Periksa status transisi**. Laporan mencakup seluruh cakupan aktif unit/kategori legacy pada database (bukan hanya organisasi terpilih), maksimal 100 cakupan ditampilkan dengan masalah/pending diprioritaskan; semua dihitung dan diperiksa. Petakan cakupan yang belum dipindahkan secara eksplisit pada organisasi dan siklus yang tepat, periksa total, konfirmasi tahun/unit/kategori, pindahkan sebagai draf. Hubungan unit yang sudah dibuat dan kecocokan kode kategori hanya memberi saran; tujuan tetap diperiksa oleh layanan cutover. Setiap cutover mengunci penulisan pada cakupan sumber. Pemeriksa independen meninjau draf menggunakan alur approval anggaran yang sudah tersedia.

Arsipkan RKA Lama hanya setelah semua cakupan terverifikasi: tidak ada sumber invalid, provenance satu-ke-satu lengkap, hash rincian sumber sesuai, dan anggaran tujuan telah disetujui pemeriksa independen. Jika perlu, periksa sumber historis serta backup database dan berkas sebelum mengambil keputusan. Tombol finalisasi memerlukan pratinjau terbaru dan konfirmasi global, mengaktifkan Kunci Anggaran existing serta mencatat audit. Penulisan model legacy ditolak selama lock aktif, termasuk aksi lama yang dibuka sebelum pengarsipan. Anggaran Workspace tidak dipengaruhi. Menu penyusunan dan master legacy disembunyikan setelah pengarsipan, tetapi tautan baca tetap tersedia untuk admin; akun legacy-only mendapat tautan Arsip RKA. Menonaktifkan Kunci Anggaran secara eksplisit dapat memunculkan kembali menu, namun cakupan cutover tetap terkunci permanen. Navigasi memeriksa keputusan pengarsipan terakhir dan cakupan sumber yang tidak berubah; cakupan baru memerlukan finalisasi ulang. Pemeriksaan provenance rinci tetap tersedia lewat Periksa status transisi, bukan setiap kali halaman dibuka. Tidak ada penghapusan tabel, pemindahan otomatis production atau penebakan tahun. Arsip historis yang tidak memiliki tahun atau organisasi tidak dimasukkan ke anggaran aktif.


### Pertukaran Detail XLSX pada RKA Lama (masa transisi)

Di Data Lama → RKA Lama, superadmin mendapatkan Template Detail XLSX dan Impor Detail XLSX, serta Ekspor Detail XLSX untuk unit yang dapat dibaca. Lembar Detail mengikuti format root, child, header kode akun kosong, URAIAN, bulan 1–12. Template dibentuk dari kategori aktif; hapus cabang contoh yang tidak digunakan, isi nama/nominal, gunakan kode akun sebagai teks, tanpa rumus. Akar tunggal berisi judul tanpa nominal dan child 0 atau kosong. Pilih unit, unggah, periksa pratinjau, dan petakan setiap kelompok ke kategori aktif berbeda yang masih kosong. Semua nilai bulanan dihitung sebagai total; kategori berbasis volume/harga memakai volume 1 karena format tidak membawa informasi tersebut.

Nominal langsung pada baris induk hanya dipecah menjadi rincian anak jika pengguna mengonfirmasi bahwa nilai itu tambahan, bukan subtotal. Sel lebih dari dua desimal dapat dibulatkan half-up per bulan ke dua desimal dengan persetujuan eksplisit; pratinjau menampilkan jumlah sel dan perkiraan perubahan total. Kebijakan pembulatan ini khusus impor Detail legacy; import Workspace tetap memakai validasi presisi sebelumnya. Kode akun existing harus cocok persis, dan superadmin dapat memilih untuk menambahkan hanya kode yang belum tersedia dan ditampilkan pada pratinjau. Nomor Akun Otomatis harus dinonaktifkan melalui Setting jika sumber memiliki kode akun. Import transaksi tunggal; formula, struktur invalid, duplikasi identitas, kategori berisi data, akun ambigu, data cutover dan Kunci Anggaran ditolak. Tidak mengubah setting atau mengisi Workspace otomatis.

Ekspor Detail mengambil seluruh hierarki yang dapat dibaca pada satu unit, tidak hanya filter tabel. Nominal subtotal induk dikosongkan supaya tidak terhitung dua kali. Jika subtotal atau rencana bulanan tidak sama dengan total, akun belum terhubung, atau hierarki rusak, gunakan Ekspor laporan biasa dan periksa data sebelum pertukaran Detail. Batas 5.000 baris/10 MB. RKA Lama tidak menyimpan tahun; untuk penyusunan tahun baru tetap gunakan Anggaran Workspace dan hindari input ganda.

### Antarmuka Filament native Workspace

Konfigurasi organisasi, unit, anggota/role, siklus, pertanyaan, penugasan, kategori, serta rincian anggaran menggunakan Filament Schemas. Form mengikat state existing dan tetap memanggil validasi, otorisasi, serta layanan bisnis yang sama. Master unit menggunakan Filament Tables (pencarian, sorting, pagination) dan dibatasi pada organisasi yang dipilih oleh owner/admin. Tampilan Rincian Anggaran menggunakan Filament Tables dan tindakan koreksi/duplikasi/persetujuan. Modal approval mempertahankan fingerprint saat dibuka; perubahan draf atau klasifikasi setelah modal dibuka mewajibkan pemeriksaan ulang. Tampilan Bulanan tetap berupa grid untuk hierarki, freeze column dan paste Excel; Ringkasan tetap menghitung seluruh hasil filter. Tombol Workspace memakai komponen Filament dan panel Tugas Saya/Monev memakai Section. Tidak ada perubahan skema, role, atau sumber data.

Ini tahap pertama refactoring: panel workflow lanjutan (sharing, jurnal, narasi, buku, closing, arsip), tabel laporan dan navigasi berbasis pintasan masih memiliki Blade custom. Jangan mengubah format data, status approval, atau batas akses semata-mata untuk membuat tampilan native.


### Ruang kerja Anggaran seperti RKA Lama

Buka menu Anggaran, pilih siklus dan unit bila memiliki kewenangan beberapa unit, lalu klik tab kategori. Organisasi yang tunggal tidak perlu dipilih kembali. Pilihan konteks, kategori dan kolom diingat dalam sesi pengguna. Tampilan Bulanan menjadi ruang kerja utama: uraian/akun dan tindakan tetap terlihat di kolom kiri, total tahunan berada di dekat uraian, dan kolom volume/harga serta bulan dapat ditampilkan bersamaan atau disembunyikan. Rincian (Filament Tables) dan Ringkasan tetap memakai sumber BudgetLine yang sama.

Gunakan **Edit baris** pada draf untuk mengoreksi uraian, akun, kelompok/subkelompok, volume, satuan, harga, total dan rencana bulan langsung pada satu baris. Untuk nominal langsung, bila rencana bulanan diisi, total mengikuti jumlah bulan. Jika belum ada alokasi, isi nominal tahunan; volume × harga tetap dihitung oleh layanan existing dan harus cocok dengan jumlah bulan bila dialokasikan. Simpan baris menyimpan satu transaksi melalui BudgetDraftService dengan fingerprint awal, otorisasi unit/siklus, audit dan maker history; Batal tidak menulis data. Metadata jadwal kegiatan dan provenance dipertahankan. Anggaran disetujui atau siklus terkunci tidak bisa diedit langsung. Edit bulan dan paste satu baris Excel tetap tersedia. Data yang sudah berubah sejak mulai edit memerlukan pembukaan ulang.

Gunakan **Tambah anak** pada kelompok atau subkelompok untuk membuka form dengan unit, kategori dan kelompok terisi. Tambahkan kelompok baru dengan mengisi nama kelompok pada rincian pertamanya; tidak ada baris induk bernilai nominal atau tabel anggaran baru. Hierarki berbasis metadata kelompok/subkelompok yang mendukung jalur bertingkat; relasi dapat diubah pada draf. Subtotal kategori/kelompok/subkelompok mencakup seluruh hasil filter (termasuk halaman lain), bukan hanya 50 rincian yang terlihat. Subtotal adalah jumlah nominal rincian, dan rencana bulan yang belum lengkap tetap tampil sebagai —, bukan nol. Filter status membedakan draf/disetujui; Ringkasan tetap menyajikan kedua status secara terpisah. Tidak ada sinkronisasi dua arah atau perubahan schema.

Tahap awal mendukung edit satu baris; tambahan berikutnya memperluas hierarki virtual dan penyuntingan beberapa baris tanpa menambah sumber data.


#### Hierarki fleksibel, edit beberapa baris, dan pemeriksaan draf

Subkelompok dapat memiliki beberapa tingkat dengan pemisah ` / `, misalnya kelompok Gedung, subkelompok Lantai 3 / Aula / Listrik. Tabel dan ekspor Detail membentuk semua tingkat tersebut; subtotal setiap leluhur dihitung dari rincian yang sama, termasuk halaman lain. Tambah anak tersedia pada setiap kelompok; isi subkelompok bertingkat jika ingin menambah cabang lebih dalam. Format Anggaran tetap menggunakan kolom Kelompok/Subkelompok yang kompatibel. Panjang jalur mengikuti batas field existing (120 karakter untuk kelompok dan 120 untuk subkelompok). Tidak ada induk kosong independen, pemindahan seluruh subtree, atau parent bernominal. Label yang telah memakai pemisah ` / ` kini ditampilkan sebagai jalur bertingkat.

Centang 1–20 draf di halaman Bulanan, lalu pilih Edit beberapa baris. Edit uraian, akun, nominal, dasar perhitungan dan bulan dalam satu tabel. Urutan blok Excel mengikuti nomor baris di editor (bukan urutan mencentang). Tempel jumlah baris yang dipilih × jumlah bulan siklus, tanpa header atau pemisah ribuan; sel kosong dalam blok menjadi nol. Terapkan blok hanya mengisi sel. Simpan semua baris memakai satu transaksi; jika satu draf berubah, tidak berhak diakses, terkunci atau tidak cocok perhitungannya, tidak ada baris yang tersimpan. Unit, kategori, kelompok, subkelompok, jadwal kegiatan dan provenance dipertahankan. Hanya mengedit draf existing; penambahan massal masih melalui impor XLSX.

Owner/admin/finance memperoleh pilihan Tinjau draf di Anggaran dan pintasan dari Workspace. Mode ini hanya memuat draf independen dari pemeriksa (termasuk riwayat maker), dengan tindakan approval per versi. Form penyusunan tidak ditampilkan di mode tinjau. Susun anggaran mengembalikan tampilan yang biasa dipilih pengguna. Unit manager tidak mendapat mode pemeriksa. Revisi formal, rekonsiliasi dan closing tetap melalui workflow yang sudah ada.

#### Mode spreadsheet (Anggaran - Bulanan)

Pilih tahun, unit dan kategori, lalu klik **Edit anggaran** untuk membuka mode spreadsheet semua draf pada halaman aktif. Pilih 25, 50, atau 100 baris per halaman (diingat dalam sesi pengguna); maksimal 100 rincian termasuk baris baru. Draf pada kelompok yang sedang dilipat tetap masuk editor jika berada pada halaman tersebut; anggaran disetujui tidak dimasukkan. Pilihan **Edit beberapa baris** tetap tersedia untuk 1–20 draf tertentu. Keduanya memakai editor dan penyimpanan existing; tidak ada sumber anggaran kedua.

- Navigasi Tab/Shift+Tab dan Enter/Shift+Enter, panah atas/bawah; panah kiri/kanan di batas teks. Dropdown mempertahankan navigasi bawaan.
- Tempel blok Excel langsung dari sel awal. Kolom yang sedang disembunyikan dilewati; blok harus muat seluruhnya dalam baris dan kolom terlihat. Gunakan TSV persegi tanpa header, sel multiline/quoted atau rumus. Nilai angka menerima format standar dan format Indonesia (misalnya 1.500.000,50); kode akun tetap teks. Pada volume dan harga satuan, titik tunggal dengan maksimal empat angka di belakangnya tetap berarti desimal: gunakan 1500 atau 1.500,0 untuk seribu lima ratus. Jika blok melewati akhir editor, baris baru ditambahkan otomatis dengan unit/kategori/kelompok baris terakhir yang ada, selama masih dalam batas 100 baris. Blok yang tidak muat secara horizontal atau memiliki nominal/kolom tidak valid ditolak sebelum pengisian.
- Undo/Redo (tombol atau Ctrl+Z/Y) untuk perubahan sel dalam sesi editor (maksimal 100 langkah); tidak menghapus baris existing, tidak mengembalikan transaksi yang telah disimpan. Untuk membuang baris baru gunakan tombolnya. Riwayat sel direset saat membuang baris baru atau menggunakan aksi paste bulanan lama yang terpisah. Undo pada blok yang menambah baris mengosongkan kembali sel, bukan menghapus baris baru; buang baris kosong yang tidak diperlukan sebelum menyimpan.
- Pilih sel bulan lalu Salin bulan ke kanan untuk mengisi bulan berikutnya yang terlihat. Jumlah bulan, total setiap baris dan subtotal kelompok di editor diperbarui sebagai pratinjau desimal tepat. Pratinjau subtotal hanya mencakup rincian dalam editor, bukan halaman lain atau anggaran disetujui. Perhitungan yang tidak valid atau tidak cocok dengan alokasi ditandai Periksa isian. Validasi resmi tetap di server.
- Kolom editor individual dan layar penuh adalah preferensi tampilan lokal pada sesi editor. Kelompok dapat dilipat/dibuka pada tabel baca. Subtotal tetap mencakup seluruh hasil filter, bukan hanya yang tidak terlipat.
- Tambah baris dari kategori/unit terpilih atau tambah di kelompok baris existing. Unit dan kategori dikunci oleh server; Kelompok dan Subkelompok dapat diubah di spreadsheet. Baris baru baru masuk database setelah Simpan semua baris. Anggaran yang belum dialokasikan tetap dapat memakai nominal tahunan.
- Duplikat kelompok menyiapkan salinan seluruh subtree pada unit/kategori sumber (termasuk rincian di halaman lain, di luar filter pencarian/status), maksimal 100. Nama cabang salinan dibedakan; periksa semua baris sebelum menyimpan. Jadwal kegiatan dan nominal disalin, bukan persetujuan, riwayat maker sumber, atau provenance migrasi. Tidak ada perubahan pada sumber. Kelompok lebih besar menggunakan ekspor/impor.
- Simpan semua baris atomik: pembuatan draf baru dan perubahan draf existing memakai layanan anggaran yang sama dengan fingerprint dan audit. Jika satu baris gagal, seluruh transaksi dibatalkan. Kembali ke tampilan lihat membuang sesi edit setelah konfirmasi. Peringatan perubahan belum disimpan melindungi navigasi Livewire dan keluar/reload halaman sesuai dukungan browser; ini bukan autosave atau pemulihan tab yang ditutup paksa. Filter dan konteks tidak dapat berubah selama mode spreadsheet aktif. Workflow persetujuan, revisi formal, dan closing tetap berlaku.

Tidak ada migrasi atau dependensi baru. Mode ini bukan mesin formula Excel, tidak menyalin format cell, dan belum mengedit beberapa halaman secara bersamaan.
