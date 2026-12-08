# RKA White-Label Platform — Implementasi, Pengujian, dan Kebijakan Rilis

## Pembaruan: pemisahan analisis anggaran dari KPI

Tidak ada modul atau penilaian KPI aktif. Ringkasan Anggaran memakai kalkulasi keuangan yang sama, termasuk klasifikasi pendapatan/beban, Sharing Budget, realisasi, surplus/defisit, deviasi, dan rekonsiliasi. Siklus baru memakai `budget_profile`; siklus existing dengan `kpi_profile` tetap dibaca dan tidak ditulis ulang otomatis karena settings termasuk dalam hash sumber closing. Perubahan profil yang diizinkan pada draft lama tetap menggunakan key historisnya. Prefix template baru `ANGGARAN|` menghasilkan `unit_budget`; template dan blok lama `KPI|`/`unit_kpi` tetap dapat dibaca untuk kompatibilitas. Buku baru memiliki `reporting_schema_version=2` dan lembar Anggaran dan Realisasi; snapshot terbit lama dan nama lembar historis tidak dimigrasi. Gate publikasi resmi tetap berlaku.

## Prinsip mutlak

- Dua dokumen RKA yang diunggah pengguna adalah **template referensi format**, bukan acuan organisasi, unit, jabatan, COA, ketentuan anggaran, maupun data master. Tidak ada seeder nama sekolah, unit, program, akun, persentase alokasi, judul bab atau pertanyaan dari contoh.
- Fitur baru berada dalam namespace tabel **rka_*** dan dirancang secara additive. Tabel, histori serta resource Filament RKA existing tetap dipertahankan. Belum ada konversi otomatis data legacy menjadi angka resmi.
- **Sistem pembukuan asal tetap menjadi otoritas realisasi.** Impor jurnal ke rkaytb adalah salinan untuk rekonsiliasi, bukan pembuatan atau pembaruan transaksi akuntansi.
- Akses dibatasi oleh keanggotaan organisasi aktif, siklus, unit, tugas, dan peran. Role global Spatie tidak otomatis memberi akses ke organisasi lain.

## Inventaris fitur yang telah diimplementasikan

| Modul | Kemampuan | Batasan penting |
|---|---|---|
| Organisasi | Identitas, warna, mata uang, locale, zona waktu, unit, keanggotaan, role standar dan role approval khusus organisasi | Logo dan identitas dokumen lanjutan belum lengkap |
| Budget | Draft budget → pemeriksa independen; penambahan/persetujuan ditolak setelah periode closed | Revisi pagu sederhana tersedia untuk satu unit dan maksimal dua baris disetujui; transfer antarunit, rincian periode, dan perubahan Sharing Budget belum dicakup |
| Sharing Budget | Cost pool equal/weighted dan penilaian dampak per versi/hash: informasi rutin dari baseline terdahulu yang closed, review parameter dengan respons unit, baseline/perpindahan tanggung jawab dengan persetujuan formal; eskalasi review lewat dua pejabat setelah tenggat, tanpa auto-approve | Siklus existing tetap memakai approval sebelumnya; revisi alokasi approved, notifikasi otomatis, dan driver tambahan belum lengkap |
| Jurnal XLSX | Mapping header, staging, idempotensi hash file dan source line ID, pemeriksaan format dan peringatan balance | Tidak mem-post jurnal asli; konektor API belum ada |
| COA Mapping | Aturan per sumber, akun, tanggal efektif, unit default, klasifikasi P&L/internal/clearing dan kategori pendapatan, maker-checker | Multi-entity dan jurnal koreksi/reversal kompleks belum seluruhnya dicakup |
| Rekonsiliasi | Sumber verified, saldo jurnal, klasifikasi akun, clearing, internal transfer dipasangkan berdasar source/reference; blocker, snapshot dan SHA | Kesalahan struktural tidak dapat diberi pengecualian |
| Anggaran dan Realisasi | Per unit dan konsolidasi, budget vs actual, surplus dan deviasi, dengan/tanpa kategori pendapatan khusus sesuai profil organisasi, kebijakan sharing yang sudah/ belum termasuk biaya | Forecast, multi-year comparison dan skenario multi-entity belum lengkap |
| Materialitas | Batas **nominal dan persentase secara bersamaan**; policy dan pengecualian maker-checker; total pengecualian tidak bisa melampaui limit; jumlah/nominal yang dikecualikan ditampilkan dalam rekonsiliasi dan Buku RKA | Hanya kategori budget approved yang belum termapping, bukan exception jurnal |
| Approval | 2–5 tingkat berdasarkan role organisasi/risiko; kebijakan impact sharing approval/review/inform diaudit, independen dan terikat hash; eskalasi manual untuk tier review dengan tenggat dan dua pengambil keputusan | Pengingat otomatis, delegasi sementara, eskalasi persetujuan formal dan hierarki jabatan lanjut belum lengkap |
| Closing | Rekonsiliasi verified versi terbaru dengan nol blocker, multi-step approval, snapshot immutable, hash sumber, reopen berjenjang | Pembukuan koreksi tetap dilakukan pada sistem sumber |
| Narasi | Bank pertanyaan, penugasan reviewer per pertanyaan, undangan, kontribusi versi, sintesis, konflik, evidence privat/verified | Kontrol kualitas semantik dan virus scan belum lengkap |
| Buku RKA | Template judul sendiri, blok NARASI/KONSOLIDASI/ANGGARAN/SHARING/REKONSILIASI, editor/reviewer, snapshot angka hanya dari closing sah | Drag-and-drop, daftar isi otomatis, styling profesional kompleks belum lengkap |
| Ekspor | DOCX/PDF/XLSX dari snapshot identik, tabel konsolidasi, Anggaran dan Realisasi per unit, Sharing Budget, rekonsiliasi dan grafik | QA visual dokumen panjang masih diperlukan |
| RKA existing | **Preview legacy baca-saja oleh superadmin**; investasi/maintenance/consumable/operasional/pendapatan memakai transaksi dan perhitungan ulang parent pada save/delete; **56 penyimpanan dari formatter tabel dihilangkan**; enam resource dibatasi aksesnya termasuk view/edit/delete per record | Gaji tetap memakai isian total manual. Data historis tidak ditulis ulang otomatis; setiap modul perlu UAT browser dengan data nyata |

## Aturan perhitungan dan kontrol data

1. Rencana menggunakan hanya baris anggaran dan alokasi approved pada organisasi/siklus.
2. Realisasi menggunakan baris jurnal berstatus posted dari batch impor verified; approval batch terpisah dari posting pembukuan.
3. Setiap baris yang diperlukan harus mempunyai tepat satu mapping akun aktif pada sumber dan tanggal terkait. Mapping ambigu atau kosong memblokir rekonsiliasi.
4. Debit dan kredit harus seimbang dalam satu sumber, nomor jurnal, dan tanggal. Akun clearing terbuka dan reversal tanpa referensi valid adalah blocker.
5. Dalam tampilan **unit manajerial**, biaya dan pendapatan internal tetap muncul sebagai charge yang dibukukan. Pada **konsolidasi organisasi**, pasangan internal income/internal expense dengan sumber dan reference sama serta jumlah identik dieliminasi satu kali. Reclassification biasa tidak dieliminasi kembali.
6. Kategori pendapatan/biaya, inclusion of Sharing Budget, dan jenis pendapatan khusus diatur **per profil organisasi**, tanpa kode sekolah atau Dana Pembangunan yang di-hardcode.
7. Materialitas tidak menghapus/mengabaikan jurnal, clearing, duplicate, atau eliminasi yang bermasalah. Pengecualian administratif yang diizinkan hanya unmapped budget category yang disahkan oleh pihak berbeda, ditelusuri per budget line, dan diperiksa limit absolut sekaligus basis poin kumulatif.
8. Selisih antara realisasi dan anggaran adalah deviasi manajerial, bukan otomatis error rekonsiliasi. Kecacatan sumber berbeda dari varians anggaran.
9. Closing mensyaratkan snapshot rekonsiliasi **terbaru**, disahkan independen, masih cocok dengan source hash, dan tanpa blocker termasuk status persetujuan tiap unit Sharing Budget sesuai kebijakan siklus. Persetujuan closing berjenjang disimpan sebagai jejak audit. Reopen tidak menimpa snapshot lama.
10. Penerbitan Buku RKA resmi mensyaratkan closed cycle dan hash laporan/sumber yang masih cocok; semua teks/review harus lengkap. Ekspor menggunakan snapshot yang sudah diterbitkan, tidak menghitung ulang data hidup.

## Operasional melalui Filament

Buat organisasi dan siklus sendiri, lalu tetapkan unit, membership dan role/jabatan khusus. **Siklus baru di Workspace RKA menggunakan kebijakan impact-based**, sedangkan siklus existing tetap memakai pengaturan historisnya. Keuangan membuat penilaian dampak per pool: **baseline awal dan perpindahan tanggung jawab harus approval formal**; perubahan parameter membutuhkan review atau approval; hanya biaya rutin dengan metode, bobot, penerima yang sama pada baseline sebelumnya yang approved/closed dapat memakai tier informasi. Pengusul dan pengesah klasifikasi wajib berbeda, termasuk pembuat alokasi. Penanggung jawab unit (`unit_manager`) merespons biaya unitnya pada versi/hash yang tepat; perubahan versi memaksa penilaian dan persetujuan ulang. Untuk tier review, tenggat dan eskalasi dua pejabat merupakan tindakan eksplisit; diamnya unit tidak pernah dianggap menyetujui. Sengketa terbuka selalu memblokir. Role kustom dipakai sebagai approver tanpa mewarisi izin admin/finance. Masukkan anggaran dan cost pool, serta periksa hasil alokasinya. Impor jurnal sumber XLSX ke staging, minta reviewer berbeda memverifikasi batch, lalu atur mapping COA sesuai sumber akuntansi.

Gunakan menu **Rekonsiliasi, Eliminasi Internal dan Anggaran dan Realisasi** untuk menyimpan run baru dan membaca blocker. Atur kebijakan materialitas dan pengecualian hanya untuk kategori anggaran belum terpetakan. Seluruh sengketa unit harus diselesaikan dan diaudit. Rekonsiliasi bersih disahkan oleh reviewer berbeda; closing diajukan dengan alasan, disetujui dalam 2–5 tahapan role, dan menyimpan snapshot terpisah.

Untuk Buku RKA, pengguna membuat daftar judul bagian bebas. Awalan **NARASI|, KONSOLIDASI|, KPI|, SHARING|, REKONSILIASI|** menentukan blok otomatis, misalnya **ANGGARAN|Ringkasan Anggaran dan Realisasi**; judul lainnya menjadi narasi. Seluruh publikasi resmi tetap dibatasi oleh konfigurasi **RKA_ENABLE_OFFICIAL_PUBLICATION=false** secara default. Jangan mengaktifkan flag di produksi tanpa validasi sumber, QA dan persetujuan release.

## Perlindungan tambahan pada RKA legacy

- **Tulis-saat-edit, bukan tulis-saat-baca.** Pada modul Investasi, Maintenance, Consumable, Operasional, dan Pendapatan, formulir/table inline menyimpan angka input; `HasLegacyRkaTotals` menyinkronkan total rincian, total induk hingga akar, dan bulan pada satu transaksi.
- Parent harus masih merupakan induk, berada dalam unit legacy yang sama, dan tidak membuat hubungan melingkar. Parent tidak boleh dipindah ke unit lain saat masih memiliki anak, dihapus sebelum anak dipindah, atau dikonversi ke leaf secara sepihak. Penyusunan total manual yang bertentangan dengan volume × harga diganti dengan nilai formula saat penyimpanan.
- Permission `canViewAny/canCreate/canView/canEdit/canDelete` ditambahkan pada enam resource RKA lama untuk mencegah akses record lintas unit. Daftar **RKA Gaji** juga kini dibatasi berdasarkan unit untuk pengguna biasa; peran `admin-keuangan` dan `superadmin` tetap dapat melihat seluruh data Gaji sesuai hak akses lama.
- **Tanpa migrasi massal**: perubahan tidak menjalankan backfill total historis, penggantian kode unit, atau pemetaan angka buku ke modul baru. Data yang dahulu salah tetap membutuhkan penilaian/rekonsiliasi terkontrol.
- Operasi SQL langsung, query-builder mass update/delete, dan integrasi pihak ketiga yang tidak memakai `Model::save/delete` dapat melewati hook agregasi. Audit integrasi produksi diperlukan sebelum GO LIVE.

## Hardening terakhir dan pengujian otomatis (11 November 2026)

### Audit data historis tanpa mengubah data

Perintah `php artisan rka:audit-legacy --json` membaca enam tabel arsip (termasuk Gaji manual) serta tabel RKA aktif `rka_entries`, dan melaporkan:
- total leaf tidak sama dengan volume × harga (desimal eksak), nilai di luar rentang, total manual atau nominal bulanan tidak valid;
- total induk dan kolom Januari–Desember tidak sesuai penjumlahan anak;
- induk hilang, induk bukan parent, loop parent, hubungan lintas unit atau kategori, serta unit rujukan yang tidak ditemukan;
- alokasi bulanan melebihi total sebagai temuan, dan jadwal belum lengkap atau flag migrasi historis sebagai catatan review terpisah;
- status `incomplete_scan` saat jumlah baris melebihi `--limit` (default 200000). Agregat induk pada scan parsial tidak diklaim lengkap.

Keluaran JSON memisahkan `active_issue_count`, `archive_issue_count`, dan `advisories_by_type`. Temuan arsip tidak otomatis berarti data aktif rusak; sebaliknya, arsip bersih tidak menjamin data aktif bersih. Flag migrasi historis tetap perlu ditinjau karena bisa merujuk masalah yang telah diselesaikan. Perintah bukan alat pemetaan otomatis unit/tahun/akun ke Workspace.

Perintah ini **hanya SELECT** dan mengeluarkan jumlah temuan serta maksimal 30 sampel **ID record**, tanpa nama atau isi data pribadi. Gunakan `--strict` untuk exit code tidak nol bila terdapat anomali. Pada data historis yang berpotensi besar, jalankan pada salinan database terisolasi. Tidak ada pemutakhiran massal atau koreksi otomatis. Anomali pada data NULL/format angka lama dapat tetap memerlukan pemeriksaan bisnis.

### Perlindungan akses HTTP dan ekspor

Tes HTTP benar-benar memanggil route unduhan: bukti terikat izin per pertanyaan, organisasi lain dan keanggotaan nonaktif ditolak. Buku RKA resmi hanya dapat diunduh oleh **owner/admin/editor/publisher** organisasi; role reviewer pertanyaan saja tidak dapat mengunduh keseluruhan buku. Pengunjung tanpa login diarahkan ke login Filament (bukan gagal karena route Laravel `login` tidak tersedia). Perubahan status membership harus langsung menghilangkan hak unduh.

### CI migrasi dan batas rollback

GitHub Actions pada **setiap PR update** menjalankan lint PHP penuh, Composer, full suite SQLite/MySQL 8, Blade compile, route list dan pemeriksaan pendaftaran perintah audit.

Rehearsal CI secara eksklusif menggunakan database temporer `ci_upgrade_test.sqlite` atau server MySQL service lokal `rka_test` dan mensyaratkan `CI=true`, `GITHUB_ACTIONS=true`, `APP_ENV=testing`. Prosedur: bangun schema legacy 2014/2019/2023 → sisipkan sentinel finansial legacy → jalankan **9 migrasi additive** → verifikasi nilainya tidak berubah → rollback **seluruh 9 migrasi** → verifikasi tabel baru hilang dan legacy tetap sama → reapply 9 migrasi.

**Penting:** SQLite hanya mendukung rollback **seluruh paket migrasi platform** dalam rehearsal ini, bukan rollback parsial di tengah rentang migrasi yang punya kolom foreign key. SQLite tidak mendukung `DROP FOREIGN KEY` sendiri, sehingga down beberapa migrasi sengaja membiarkan kolom yang akan hilang ketika migrasi awal menghapus tabel platform. MySQL mendukung penurunan foreign key secara eksplisit. Operasi rollback yang sama tidak boleh dijalankan di produksi; penanganan rollback produksi berupa rencana terverifikasi dengan backup dan migrasi maju yang tidak merusak histori.

### Cakupan tes baru

- Reconciliation → verified approval → close berjenjang → Buku RKA official → GET ekspor PDF/DOCX/XLSX, termasuk pemeriksaan hash satu snapshot.
- Perubahan sumber jurnal di tengah approval harus memblokir closing.
- HTTP cross-tenant dan unauthorized evidence/book export; pencabutan membership menolak export baru.
- Audit historis baca-saja tidak boleh menjalankan write SQL, mendeteksi stale total/cross-unit, dan menandai partial scan.
- Upgrade, rollback, reapply secara otomatis pada SQLite dan MySQL sementara.

**Batas yang belum bisa dibuktikan dengan tool GitHub saja:** browser UAT pada database organisasi nyata, kebenaran nominal sumber akuntansi yang diotorisasi, penilaian dokumen panjang oleh aplikasi Word/Excel, dan penetrasi keamanan operasional. Kelulusan full CI dapat mengizinkan **merge kode terkontrol**, tetapi tidak berarti deployment produksi atau aktivasi flag penerbitan.

## Quality gates dan deployment

1. Cadangkan database, clone ke staging isolasi, cek semua migration tambahan dan izin user. Jangan jalankan migrate:fresh di production.
2. Jalankan instalasi menggunakan composer.lock, lakukan migrasi pada staging, dan verifikasi seluruh resource existing.
3. GitHub Actions menjalankan PHP lint, composer validate, **seluruh test suite Laravel** (termasuk regresi legacy), Blade compilation, route:list, serta matriks SQLite dan MySQL 8. Lulus CI **bukan** jaminan produksi.
4. UAT akses negatif lintas organisasi, unit, pertanyaan, bukti, siklus, dan custom role; self-approval harus ditolak.
5. UAT tiap variasi jurnal dan eliminasi: source berbeda, transaksi reversal, clearing, internal charges, journal unbalanced, mapping account konflik, duplikasi berkas dan perubahan source setelah rekonsiliasi.
6. UAT materialitas dekat threshold: batas nominal, basis poin, agregasi bruto, sengketa unit, serta pelarangan exception untuk blocker struktural.
7. UAT closing, pembukaan kembali dan approval dinamis, termasuk identitas SHA snapshot sebelum/sesudah perubahan serta validasi angka lintas unit.
8. Lakukan **browser UAT** dan **visual QA DOCX/PDF/XLSX** pada banyak unit, bab panjang, tabel banyak halaman dan data organisasi riil. Bandingkan angka hingga sen, grafik, metadata, pagination dan kelengkapan bukti.
9. Tetapkan mekanisme expand → reconcile → switch dan rollback dengan menjaga histori data lama. Penggantian sistem akuntansi tidak termasuk scope.

## Kekurangan dan batas cakupan yang perlu dievaluasi sebelum produksi

- Konversi RKA existing dengan mapping unit/akun/tahun/parent-child dan koreksi nilai string yang diverifikasi, tanpa merusak histori.
- Multi badan hukum, eliminasi antar-legal entity, koreksi jurnal lintas periode, transaksi pajak dan rekonsiliasi source ERP/API yang terautentikasi.
- Pendorong biaya bersama tambahan, forecast, dan perbandingan anggaran multi-year tidak ditambahkan tanpa kebutuhan bisnis. Revisi anggaran, transfer antarunit, Sharing Budget dengan penerima yang sama, serta revisi jadwal bulanan valid sudah tersedia; batas lainnya dijelaskan pada tahap C/D di bawah. Eskalasi tier approval yang memindahkan tanggung jawab tetap diblokir tanpa mandat legal yang ditetapkan organisasi.
- SLA/pengingat otomatis (meskipun tenggat manual dan eskalasi dua pejabat sudah ada), delegasi, role hierarchy dinamis, evidence antivirus, penetrasi keamanan.
- Buku RKA skema 3 telah memiliki identitas, daftar bagian, nomor halaman, tabel cetak terkelompok dan lampiran bulanan. Logo serta daftar isi dengan nomor halaman per bab belum tersedia; QA Word/Excel dan pemeriksaan dengan data organisasi nyata tetap diperlukan. Builder bebas bukan prasyarat jika keluaran standar diterima pengguna.
- Lima model RKA legacy yang memiliki volume/harga dan hirarki kini menghitung total dan dua belas bulan saat save/delete dalam transaksi. Semua formatter tabelnya hanya membaca, dan setiap akses record Filament membatasi unit sesuai kebijakan lama. Model Gaji memiliki total manual dan tidak diubah formulanya. Tetap perlu **audit nonmutatif** atas nilai historis yang sudah stale, uji browser, serta uji bulk import/query-builder yang secara alami dapat melewati Eloquent model hooks; operasi koreksi histori harus disahkan dan dilakukan terpisah.

**Batas finansial:** mesin angka saat ini memakai dua desimal untuk semua mata uang. Organisasi yang memakai presisi selain dua desimal (contohnya JPY atau KWD) memerlukan perluasan skema dan kalkulator sebelum digunakan untuk laporan resmi.

**Release policy:** merge kode ke main hanya setelah review dan CI kandidat lulus; merge bukan izin deploy produksi. Publikasi resmi tetap dimatikan secara default sampai business UAT dan quality gate disetujui.


## Otomatisasi workflow (branch pengembangan)

- Tugas Saya berbasis kewenangan organisasi, dengan penanda tenggat lewat dan tautan cepat ke pekerjaan. Tidak menambahkan izin baru.
- Siapkan Penugasan memproses pertanyaan berdasarkan role, unit dan rules. Pemilik ambigu/reviewer tak tersedia dilewati; penugasan existing tidak ditimpa.
- Draf sintesis dibuat dari jawaban revisi terbaru, tetap perlu disunting dan diverifikasi independen.
- Perubahan keuangan menyiapkan rekonsiliasi draft hanya bila source hash berubah; tidak ada approval otomatis.
- Profil anggaran valid dari periode terdahulu diwariskan sebagai konfigurasi editable; tidak ada auto-persist approval/jurnal yang telah disahkan.
- Input klasifikasi anggaran/pertanyaan menggunakan formulir biasa dengan opsi JSON lanjutan.
- Email pengingat bersifat opt-in: RKA_TASK_REMINDER_MAIL_ENABLED=false secara default; RKA_TASK_REMINDER_DAYS_AHEAD=3. Pastikan konfigurasi MAIL_* serta cron Laravel schedule:run sudah aktif. Jalankan php artisan rka:remind-tasks --dry-run untuk simulasi. Jadwal 07.30 zona waktu konfigurasi RKA_TIMEZONE. Gunakan cache persisten/shared pada multi-server untuk deduplikasi sekali per user/siklus/hari. Isi email hanya judul tugas dan tenggat.
- QA browser, UAT real-data dan release approval tetap wajib sebelum production.

## Revisi pagu sederhana (tahap C1)

- Keuangan, administrator atau owner menggunakan simulasi yang sama, lalu mengisi alasan dan memilih **Ajukan revisi**. Tidak ada role atau menu baru.
- Maksimal dua baris disetujui (IDR). Satu pengajuan pending per unit terkait; pengusul dapat membatalkan, pemeriksa independen dapat menyetujui atau menolak melalui Tugas Saya. Riwayat menyimpan nominal awal, usulan, identitas pengusul/pemeriksa, dan snapshot baseline.
- Persetujuan memeriksa ulang baseline di dalam transaksi, menerapkan nominal pada baris approved, dan menyiapkan rekonsiliasi draft baru. Rekonsiliasi/closing lama tidak ditimpa. Closing dan revisi pending saling memblokir agar persetujuan tidak berkonflik.
- Revisi atas baris dengan rincian periode tidak valid atau pengecualian materialitas aktif ditolak; jadwal yang valid dapat direvisi sebagaimana D3. Tidak mengubah jurnal, Sharing Budget, aturan approval closing, atau buku yang telah diterbitkan.
- Transfer lintas unit: pilih unit tujuan opsional pada simulasi yang sama, dua baris belanja approved dengan kategori biaya yang telah dipetakan, dan satu nominal. Pagu asal dikurangi dan pagu tujuan ditambah otomatis dengan selisih total nol; kedua unit dicadangkan sampai keputusan. Proses persetujuan dan riwayat tetap sama.
- Revisi alokasi Sharing Budget menggunakan workflow existing sebagaimana dijelaskan di bawah. Jangan menambah role atau konfigurasi sebelum kebutuhan operasional jelas.


## Revisi Sharing Budget (tahap C4)

- Pilih **Revisi alokasi** pada cost pool yang disetujui di Workspace RKA. Formulir existing memuat nominal, metode, dan bobot. Isi alasan lalu ajukan; tidak ada menu, role, atau aturan approval tambahan.
- Tahap ini hanya mengubah nominal/metode/bobot dengan daftar penerima positif dan aktif yang sama serta baseline yang dapat dihitung ulang. Pool tanpa driver historis, perubahan penerima, sengketa terbuka, dan periode terkunci ditolak.
- Versi lama dan hasil usulan tercatat dalam riwayat revisi. Selama pending, perhitungan manajerial menggunakan baseline disetujui, rekonsiliasi diberi blocker, dan closing/publikasi tidak dapat dilakukan.
- Kebijakan existing tetap berlaku. Untuk impact-based, penilaian formal otomatis dibuat untuk disahkan oleh owner/admin independen. Unit terdampak menyetujui versi baru melalui panel yang sama. Pemeriksa pusat menyetujui setelah persetujuan unit lengkap; untuk kebijakan legacy, review pusat tetap berlaku. Tombol menyertakan versi yang dilihat agar klik lama tidak mengesahkan versi lain.
- Penolakan/pembatalan mengembalikan versi disetujui beserta jejak persetujuannya; nomor versi usulan yang dibatalkan tidak digunakan kembali. Rekonsiliasi draft disiapkan ulang tanpa mengesahkan jurnal, closing atau buku secara otomatis.


## Monev anggaran baca-saja (tahap D1)

- Owner/admin/finance dapat membuka Monev di panel Rekonsiliasi dan Realisasi Anggaran. Tidak menambah menu, role, input realisasi, approval atau tabel baru. Perhitungan hanya dimuat saat panel Monev dibuka, dan ditutup/reset saat siklus berganti.
- Ringkasan manajerial per unit menggunakan klasifikasi dan debit/kredit existing: pendapatan rencana/aktual, pagu beban (Sharing Budget ditambahkan hanya bila belum tercakup), beban aktual, dan sisa pagu siklus. Rincian bulanan berisi jurnal posted terpetakan dari batch terverifikasi; data kosong ditandai tidak tersedia, bukan diasumsikan nol. Tidak menjumlahkan unit sebagai konsolidasi atau membagi pagu tahunan menjadi target bulanan tanpa data.
- Data yang memiliki blocker tetap diberi label pratinjau dan tidak mengesahkan laporan. Jika sumber cocok dengan rekonsiliasi terakhir yang terverifikasi, ditandai terverifikasi tetapi belum closing. Siklus closed memakai snapshot tervalidasi; detail bulanan hanya muncul jika hash sumber tetap sama.
- Proyeksi Monev tidak mengubah hasil/hash rekonsiliasi existing, snapshot, jurnal, atau approval. Penilaian capaian program/nonkeuangan masih di luar cakupan D1; target bulanan eksplisit ditambahkan pada D2. Hak akses laporan keuangan tidak diperluas ke role lain.


## Rencana bulanan dan timeline anggaran (tahap D2)

- Pada draf anggaran existing, buka Rencana bulanan (opsional). Isikan alokasi hanya untuk bulan yang dibutuhkan. Jumlah alokasi harus sama dengan nominal baris. Tidak ada perubahan alur bagi pengguna yang belum merencanakan bulanan.
- Gunakan kolom period_amounts existing dengan key YYYY-MM; data lama berkunci 1–12 hanya dibaca bila siklus berada dalam satu tahun kalender. Jadwal di luar siklus, nominal tidak valid, duplikasi bulan, atau jumlah yang tidak sama dengan pagu tidak dianggap target lengkap. Form mendukung siklus hingga 24 bulan tanpa membuat tabel baru.
- Reviewer independen dapat melihat jadwal saat memeriksa draf. Monev hanya menggunakan jadwal baris disetujui dan kategori terpetakan. Jika baris terkait belum memiliki jadwal lengkap, target agregat dan selisih bulan tidak ditampilkan. Jika Sharing Budget terpisah belum memiliki jadwal, target beban manajerial bulanan tidak dipaksakan.
- Monev menunjukkan target pendapatan/beban, aktual dari sumber yang sama, selisih beban, surplus aktual dan daftar ringkas baris belanja terjadwal. Bulan tanpa jurnal tidak dianggap nol. Timeline adalah jadwal penggunaan anggaran, bukan bukti kegiatan selesai.
- Tidak ada perluasan akses, input realisasi, alur persetujuan atau migrasi. Jadwal historis tidak ditulis ulang dan snapshot closing tetap immutable. Revisi baris yang memiliki jadwal menggunakan D3; sinkronisasi RKA legacy tetap memerlukan mapping terverifikasi dan tidak dilakukan otomatis.


## Revisi rencana bulanan (tahap D3)

- Simulasi revisi existing memuat jadwal approved yang valid secara otomatis. Ubah nominal bulan yang diperlukan; total usulan dihitung dari jumlah alokasi. Perpindahan jadwal dengan pagu tahunan tetap dapat diajukan melalui persetujuan yang sama.
- Transfer antarunit tetap menggunakan satu nominal. Hanya baris dengan jadwal bulanan memerlukan pemilihan bulan asal/tujuan. Transfer tidak boleh melampaui nominal pada bulan asal dan perubahan kedua baris harus seimbang.
- Riwayat revisi dan tampilan pemeriksa menampilkan bulan yang berubah, nilai sebelumnya serta nilai usulan. Baseline diperiksa kembali di dalam transaksi; jadwal dan pagu diterapkan bersamaan, lalu rekonsiliasi draf disiapkan.
- Tidak ada tabel, migrasi, role, menu atau jalur persetujuan baru. Data historis dengan jadwal tidak valid tetap diblokir. Baris tanpa jadwal tetap memakai nominal biasa; penambahan jadwal pertama pada baris lama yang telah disetujui tidak termasuk tahap ini. Siklus yang telah ditutup tidak dapat direvisi.


## Penyempurnaan keluaran Buku RKA (tahap E1)

- Publikasi baru menyimpan identitas organisasi/brand dan nama siklus dalam snapshot skema 3. PDF/DOCX menampilkan identitas, daftar bagian bernomor, heading, warna organisasi dan nomor halaman. Daftar bagian tidak mengklaim nomor halaman tiap bab.
- Tabel keuangan unit yang lebar dibagi menjadi tiga kelompok cetak dengan seluruh kolom tetap tersedia; XLSX mempertahankan tabel lengkap. Grafik bitmap yang dibatasi 12 unit diberi keterangan, bukan disajikan seolah mencakup semua unit.
- Lampiran Rencana bulanan dan worksheet Rencana Bulanan dihasilkan otomatis dari period_amounts anggaran disetujui dalam snapshot. Jadwal kosong atau tidak valid diberi status tersendiri; tidak ada prorata tahunan atau klaim kegiatan telah terlaksana. XLSX menyimpan nominal dengan lebih dari 15 digit signifikan sebagai teks agar presisi tidak hilang.
- Tidak ada perubahan menu, role, template, input, approval, atau migrasi. Snapshot skema 1/2 tetap menggunakan tata letak dan nama lembar lama tanpa ditulis ulang. Ekspor tidak membaca data finansial hidup, dan publikasi tetap tunduk pada closing sah serta flag existing.
- Logo yang belum dibekukan dalam snapshot, daftar isi dengan referensi halaman bab, dan verifikasi visual pada pembaca dokumen target tetap memerlukan QA; jangan memakai logo dari path hidup untuk dokumen terbit.


## Kesiapan operasional (tahap F1)

Audit yang sudah tersedia diperluas untuk mencakup RKA aktif, bukan hanya arsip. Tidak ada UI, role, konfigurasi atau migrasi baru. Gunakan [checklist penerimaan operasional](RKA_OPERATIONAL_ACCEPTANCE.md) pada salinan database terisolasi; hasil otomatis bukan persetujuan bisnis atau izin deploy. Publikasi dan pengingat email tetap dinonaktifkan secara default sampai disetujui.

## G1.1 — Rincian penyusunan dan sumber dokumen

- Penyusunan baru menggunakan satu record leaf BudgetLine yang sudah membawa organisasi, siklus, unit, akun, kategori, nominal, jadwal, status dan pembuat/pemeriksa. Metadata budget_detail menyimpan kelompok/subkelompok dan rincian perhitungan opsional; tidak ada tabel saldo/nominal kedua, tidak ada migrasi schema. Subtotal dihitung pada penyajian, bukan record finansial.
- Penanggung jawab unit dapat membuat draf hanya untuk unit aktif yang tercatat pada membership, dengan kategori yang sudah ditetapkan keuangan. Persetujuan tetap oleh keuangan/admin/owner independen; halaman finansial lain tidak dibuka untuk unit. Formulir yang sama dipakai oleh keuangan. Daftar unit sementara menampilkan 30 baris terbaru.
- Nominal manual tetap default; pilihan volume x harga menghitung desimal eksak di server. Anggaran awal masih nonnegatif; diskon/contra-income bertanda negatif dan formula tarif majemuk belum didukung. Jika revisi nominal existing mengubah hasil volume x harga, detail formula awal tetap tercatat tetapi angka volume/harga tidak ditampilkan sebagai formula baru yang salah (label Nominal revisi).
- Publikasi baru skema 4 membekukan rincian yang efektif. Worksheet Rincian Anggaran berisi leaf, subtotal subkelompok/kelompok/kategori, kolom bulan sesuai siklus, nomor akun sebagai teks, dan status rencana. Subtotal bulan dikosongkan bila ada rincian tanpa jadwal valid; total tahunan tetap berdasarkan nominal resmi. Filter Jenis baris = Rincian jika menjumlahkan seluruh leaf. Laporan keuangan dan timeline existing tetap memakai sumber yang sama. Dokumen lama skema 1-3 tidak ditulis ulang.
- Batas tahap: ini pembuktian jalur baru, bukan cutover legacy atau selesainya G1. Pemetaan eksplisit dari rka_entries (tahun, organisasi, unit, kategori, akun, hierarki), impor massal dengan preview, pengelolaan draf skala besar, revisi volume/harga, serta pencegahan input legacy ganda per siklus masih perlu diselesaikan. Lampiran landscape PDF/DOCX lengkap dan penerbitan perencanaan sebelum closing adalah tahap berikutnya; flag publikasi resmi tetap false secara default.

## G1.2a — Impor Excel penyusunan anggaran

Di formulir penyusunan existing, perluas "Impor anggaran dari Excel" dan unduh template sesuai siklus. Finance memilih satu unit aktif; penanggung jawab unit otomatis menggunakan unit sendiri. Kategori ditetapkan oleh profil keuangan. Isi lembar Anggaran (rincian saja, bukan subtotal), unggah, periksa total per kategori dan contoh 10 baris, lalu konfirmasi. Maksimal 500 rincian/5 MB per file; formula dan nominal tidak valid ditolak, kode akun menggunakan teks. Tanggal bulan mengikuti siklus. Preview tidak menulis data; konfirmasi mengulang validasi, memeriksa unit/aktor/siklus dan fingerprint, serta menulis semua draf dalam satu transaksi. Impor aditif, bukan upsert: rincian identik dalam file atau yang sudah tersedia ditolak, termasuk rincian impor lama yang kemudian direvisi. Angka impor menjadi BudgetLine yang sama untuk approval, rekonsiliasi dan ekspor; bukan tabel staging finansial baru. Nominal yang berubah bukan mekanisme update; gunakan alur revisi existing.

Batas: template standar, bukan pembaca otomatis layout Excel lama yang beragam. Belum ada pemetaan/cutover legacy, pengelolaan draf dan review massal skala penuh, atau penguncian jalur input lama per siklus. Tidak mengaktifkan publikasi resmi ataupun mengubah data produksi. Pembuktian volume riil dan dokumen landscape lengkap tetap diperlukan.

## G1.2b — Review massal rincian impor

Keuangan/owner/admin independen mendapatkan satu tugas "Periksa anggaran impor" per unit (maks. 25 unit ditampilkan per giliran), bukan satu tugas per baris impor. Tinjau seluruh rincian dalam tabel (maks. 500 tertua per tindakan), termasuk penyusun, kategori, akun, formula, nominal dan rencana bulanan. Konfirmasi hanya menyetujui kumpulan rincian yang ditampilkan; draf manual, draf sendiri dan unit lain tidak ikut. Jika data berubah atau ada closing, transaksi ditolak; buka ulang pratinjau. Gunakan persetujuan satuan existing untuk rincian tertentu. Setiap baris memiliki audit approval existing, rekonsiliasi draf diperbarui satu kali setelah tindakan. Tidak ada role/menu/schema baru. Sisa di atas batas tetap menunggu. Belum menyediakan edit/hapus draf massal atau cutover legacy; tahap selanjutnya tetap pemetaan sumber, bukan duplikasi input.

## G1.3a — Pemetaan eksplisit data aktif legacy

Superadmin yang juga memiliki kewenangan finansial pada organisasi tujuan membuka bagian Audit Referensi RKA Existing. Bagian arsip tetap read-only; "Pindahkan anggaran aktif ke Workspace" membaca rka_entries. Pilih unit dan kategori sumber, unit dan kategori tujuan pada siklus aktif Januari–Desember, periksa pratinjau, pastikan tahun yang benar secara manual, konfirmasi. Maksimal 2.000 baris sumber per pasangan, tanpa migrasi schema. Arah kategori harus sama; kategori target harus kosong. Validasi semua rincian, hierarki dan subtotal induk (termasuk bulan), formula dan master akun. Nama akun lama digunakan sebagai referensi kode akun target dengan ID sumber tercatat; bukan mapping jurnal otomatis. Angka tidak dibulatkan ulang untuk menyembunyikan selisih. Alokasi positif parsial ditolak; alokasi nol untuk nominal positif ditandai belum ada jadwal, tidak dibagi secara otomatis. Jalur hierarki sumber disimpan pada metadata, kelompok/subkelompok dipakai untuk laporan. Rincian saja disalin sebagai draf BudgetLine, dengan audit event dan identitas sumber; persetujuan menggunakan review massal existing. Konfirmasi memeriksa ulang sumber/tujuan dan fingerprint di dalam transaksi; transfer ulang pasangan sumber ditolak lintas siklus/organisasi, karena sumber tidak memiliki tahun yang dapat diverifikasi. Sumber dan arsip tidak diubah.

Batas cutover: ini perpindahan terkontrol ke draf, bukan penguncian otomatis aplikasi lama. Operator wajib memverifikasi tahun, akun dan kategori dengan pemilik data, mencocokkan seluruh nominal pada clone, lalu mengalihkan penulisan ke Workspace. Data legacy masih dapat diedit melalui jalur lama; diperlukan kebijakan cutover eksplisit dan mekanisme penguncian yang teruji sebelum mengklaim single source of truth selesai. Tidak ada migrasi otomatis produksi, auto-approval, pemetaan historis lintas tahun, atau asumsi terhadap akun yang tidak dikenal.

## G1.3b — Satu jalur penulisan setelah pengalihan

Konfirmasi pemetaan G1.3a kini sekaligus mengunci unit/kategori legacy dalam transaksi yang sama dengan pembuatan draf. Satu tabel rka_legacy_cutovers dengan unique key pasangan sumber, FK restrict dan fingerprint menyimpan pengalihan secara permanen; bukan flag UI atau audit event yang dapat hilang bersama organisasi. Tidak ada konfigurasi baru untuk pengguna. Data lama tetap dapat dibaca/diekspor, termasuk oleh role lama sesuai scope existing. Aksi tambah, ubah, duplikat, pindah masuk/keluar dan hapus ditolak melalui model RkaEntry di bawah lock kategori; form dan tabel menghindari pilihan sumber terkunci. Unit/kategori lain tetap beroperasi. Impor ulang arsip dan rollback pengalihan yang sudah digunakan ditolak. Migrasi menolak riwayat transfer pra-penguncian agar tidak mengunci data yang belum direkonsiliasi. Karena G1.3a belum dirilis, deploy keduanya sebagai satu kandidat, jangan melakukan transfer melalui G1.3a saja.

Draf di Workspace dapat dicari melalui uraian/akun (30 hasil terbaru) dan dikoreksi dengan form penyusunan yang sama oleh finance/owner/admin atau penanggung jawab unit sesuai scope. Unit, kategori, provenance legacy dan kunci impor tidak berubah. Setiap koreksi material mencatat seluruh pembuat/pengoreksi; persetujuan tunggal dan massal tetap independen dari mereka semua. Jika pemeriksa ikut mengoreksi, diperlukan pemeriksa lain yang tidak terlibat. Fingerprint menolak simpan atau approval atas rincian yang berubah setelah dibuka. Anggaran disetujui tetap mengikuti workflow revisi existing. Tidak ada hapus massal draf atau pengalihan ulang otomatis.

Sebelum penggunaan riil: backup/restore, audit legacy ketat, konfirmasi tahun/unit/akun/kategori dan membership unit tujuan, validasi tersedianya pemeriksa independen, rekonsiliasi nominal di clone, UAT. Tidak ada pemetaan atau penguncian produksi dalam pengembangan ini. Penguncian aplikasi tidak menggantikan pembatasan akses SQL langsung oleh operator database.

## G2 — RKA perencanaan dan versi resmi sebelum closing

Form Buku RKA existing memilih jenis dokumen (default UI: RKA perencanaan; laporan akhir tahun tetap pilihan kedua). Kolom kind pada rka_books default closing untuk mempertahankan seluruh buku historis dan perilaku existing. Template yang sama dapat digunakan kembali; jenis tabel otomatis pada buku perencanaan memakai judul sesuai cakupan rencana, dan blok rekap organisasi, anggaran per unit serta Sharing Budget ditambahkan otomatis bila belum tersedia. Editor dapat membuat buku dari template existing tanpa kewenangan mengubah template.

RKA perencanaan bersumber dari BudgetLine dan Sharing Budget disetujui secara independen, dengan klasifikasi pendapatan/beban dan kebijakan penyertaan Sharing Budget yang eksplisit. Menggunakan penjumlahan desimal eksak, tanpa jurnal, angka aktual fiktif, eliminasi transaksi internal, atau asumsi kas. Tolak anggaran kosong/tidak disetujui, unit tidak valid, kategori belum dipetakan, rencana bulanan yang tidak konsisten, alokasi sharing tidak lengkap, revisi/sengketa/konflik terbuka, dan siklus sedang/sudah closing. Jadwal yang memang belum diisi ditandai, bukan direka. Persetujuan bagian termasuk narasi dipasangkan dengan fingerprint isi dan data sumber; setelah perubahan sumber, tinjau ulang bagian pada buku yang masih draf. Editor dapat mengoreksi bagian narasi draf perencanaan dan mengirim ulang review. Publisher hanya menerbitkan kumpulan bagian yang sudah direview pada sumber yang sama, dengan konfirmasi dan pengecekan fingerprint di server. Flag publikasi resmi tetap nonaktif secara default.

Snapshot perencanaan skema 5 menyimpan versi, tautan buku sebelumnya, data anggaran, sharing, periode, identitas organisasi, narasi dan sintesis terverifikasi. Tidak mengubah status siklus menjadi closed; penerbitan berikutnya membuat buku/versi baru, tidak menimpa snapshot sebelumnya. PDF/DOCX menandai jenis dan versi, tabel dan grafik hanya menampilkan angka rencana; XLSX menampilkan identitas, validasi, anggaran per unit, rincian dan jadwal. Buku lama dan penerbitan closing tetap menggunakan aturan sebelumnya.

Uji sintetis: 23 tes/365 assertions untuk publikasi, ekspor, closing dan migrasi; browser desktop/mobile membuat buku, mengisi narasi, memeriksa tabel, menyetujui bagian, dan memverifikasi flag publikasi tetap nonaktif (2/2 lulus). Penerbitan resmi hanya diaktifkan sementara pada tes backend terisolasi. Tidak ada perubahan produksi. Batas: belum ada unduh dokumen draf lengkap, pengelolaan program/timeline fisik, proyeksi kas/historis, atau lampiran rinci PDF/DOCX landscape; belum ada persetujuan kebijakan lembaga atau pemeriksaan Word/Excel oleh pengguna. G3 melengkapi generator dokumen, bukan report builder baru.

## G3a — Lampiran rinci lengkap dan unduhan draf

Buku dengan snapshot skema >=4 menggunakan sumber lampiran yang sama dengan lembar Rincian Anggaran XLSX. PDF dan DOCX menempatkan isi utama pada A4 portrait dan lampiran pada A3 landscape. Kelompok per ID unit/kategori memuat seluruh rincian dan subtotal; nomor baris konsisten antara tabel nominal dan matriks empat bulan. Header diulang, nilai belum tersedia/invalid tetap kosong, subtotal merupakan baris penyajian (jangan dijumlahkan ulang), presisi desimal dipertahankan. Lampiran lengkap menggantikan daftar bulanan panjang pada cetakan; XLSX tetap menyimpan matriks lengkap dan lembar rencana bulanan. Buku skema 1–3 tetap memakai format existing. Snapshot historis tidak diubah; cetak ulang skema 4/5 memperoleh layout lampiran lengkap dari data yang sudah dibekukan.

Dompdf merender portrait/landscape secara terpisah, FPDI/FPDF menggabungkan halaman PDF asli tanpa rasterisasi dengan nomor halaman kontinu. Dua dependensi Composer kecil, tanpa layanan eksternal, dan batch internal maksimum 100 baris per tabel untuk kategori besar; tidak ada pilihan layout baru bagi pengguna.

Unduh draf PDF/DOCX/XLSX tersedia pada Buku RKA perencanaan belum terbit bagi role ekspor yang sudah ada (owner/admin/editor/publisher), termasuk anggaran belum disetujui dan alokasi sharing yang tersimpan. Draf mempunyai tanda belum disahkan, status rincian/pool, informasi keterbatasan dan narasi yang belum diisi; perubahan formal yang menunggu memakai baseline tersimpan. Tetap memerlukan klasifikasi dan kebijakan sharing valid serta nominal/alokasi yang dapat dihitung. Tidak mengisi nilai kosong sebagai data sah. Akses lintas organisasi dan reviewer pertanyaan/contributor tidak diperluas; route preview eksplisit, snapshot draf hanya di memori, tanpa perubahan buku/anggaran/audit dan tanpa melewati gate publikasi. File resmi tetap hanya dari buku terbit.

QA lokal: 26 tes/721 assertions pada suite publikasi, ekspor, closing dan HTTP isolation; dua tes lampiran/draf kembali lulus setelah perbaikan batch. Browser desktop/mobile pembuatan, review, dan unduhan draf XLSX 2/2. PDF sintetis 45 rincian (termasuk angka besar dan jadwal tidak valid), 15 halaman: seluruh rincian, ukuran halaman, angka presisi, dan nomor halaman diperiksa; bagian tabel yang semula terpisah dirapikan. DOCX diverifikasi struktur XML, grid, section, footer dan isi; belum dirender pada Microsoft Word/LibreOffice. XLSX dibaca kembali. Uji 500 rincian sintetis awal berhasil tetapi puncak memori 492,5 MiB; batch render mengatasi risiko tersebut. Validasi volume riil dan UAT tetap dibutuhkan. Tidak ada produksi yang diubah.

Belum selesai: katalog seluruh tabel khusus berdasarkan dokumen referensi riil, narasi terstruktur yang terhubung otomatis dengan anggaran, data historis, proyeksi kas, timeline program fisik, dan tata letak final sesuai referensi YTB. Jangan mengklaim generator lengkap setara dokumen aktual sebelum verifikasi tersebut.

## G3b.1 — Katalog tabel perencanaan tahun berjalan

Referensi format: Draft_Narasi_RKA_2027 - Edited 30102026.docx (Prognosa Pendapatan, tabel biaya per unit dan per komponen, surplus/defisit dengan/tanpa DP, Sharing Budget terpusat) serta Pengantar+Draft_Narasi_RKA_2027+Lampiran(2).pdf (Tabel 6, 8–12). Data dan nama kategori/unit dalam contoh tidak ditanamkan ke kode.

Tujuh tabel standar dihasilkan dari rincian BudgetLine, klasifikasi pendapatan/beban existing, kelompok pendapatan, unit, kebijakan pengecualian dan alokasi Sharing Budget. Rekap kategori pendapatan/beban, komponen pendapatan per unit, komponen beban langsung per unit, surplus dengan/tanpa pendapatan pengecualian, rasio beban rencana/pendapatan dan margin surplus, serta alokasi sharing per unit beserta persentase proporsi alokasi dan pendapatan. Tidak ada report builder, form, konfigurasi, role, menu, migrasi atau workflow persetujuan baru. Tabel menempel ke blok consolidated, unit_budget, shared_cost existing; pratinjau reviewer dan PDF/DOCX memakai tabel yang sama, XLSX menyediakan lembar per tabel. Rekap komponen tidak mencakup unit yang belum memiliki rincian/alokasi; pembagi nol kosong, rasio total dihitung dari total (bukan rata-rata rasio unit). Beban langsung tetap terpisah dari alokasi sharing, penambahan alokasi mengikuti kebijakan existing. Tidak menganggap investasi sebagai operasional atau memetakan kategori dari nama/teks secara otomatis.

Snapshot perencanaan skema 6 membekukan katalog dalam financial_report.catalog dan ID unit pada rekap manajerial. Service menghitung nilai desimal dari setiap leaf dan alokasi, memeriksa kesamaan dengan laporan utama per unit dan organisasi (termasuk pengecualian dan kebijakan sharing). Review hash mencakup katalog sehingga perubahan data/versi membatalkan persetujuan draf lama. Snapshot skema 1–5 dan closing tetap tidak diubah. Tabel versi lama tidak diam-diam ditambah dengan angka hidup. Persetujuan ketat tetap berlaku, draf tetap berlabel belum disahkan.

Batas cakupan: kolom tahun berjalan dari referensi; bukan prognosa peserta didik dari tarif/jumlah siswa, bukan CIR operasional terverifikasi, bukan perbandingan historis atau realisasi triwulan. Investasi dan carry over harus mempunyai klasifikasi/sumber yang eksplisit; subtotal per kategori saja belum membuktikan pemisahan capex dari beban operasional. Tahap berikutnya menyelesaikan klasifikasi dan perbandingan sumber historis secara terkontrol, baru proyeksi kas/program fisik. Jangan membuat angka nol seolah data historis tersedia.

## G3b.2 — Investasi terpisah dari beban rencana

Klasifikasi menggunakan profil anggaran existing: investment_categories adalah subset unik expense_categories. Tidak ada migrasi database, kategori hardcoded untuk organisasi, kolom baru per rincian, role/menu/approval baru, atau konfigurasi rumus. Pada form klasifikasi finance/owner/admin tersedia pilihan belum dipisahkan (kompatibilitas), tidak ada kategori investasi (daftar eksplisit kosong), atau pisahkan investasi dari biaya (kode kategori). Penyusun unit memilih kategori anggaran seperti sebelumnya. Profil mengikuti mekanisme pewarisan siklus dan dikunci sebelum approval pertama. Untuk siklus yang sudah mempunyai anggaran disetujui, tidak ada reklasifikasi otomatis: perubahan memerlukan penyelesaian terkontrol sebelum data digunakan dalam siklus baru. Pemetaan legacy investasi/biaya bawaan tidak boleh terbalik setelah klasifikasi dikonfirmasi. Kategori legacy kustom tidak ditafsirkan dari kode/nama. Pengalihan yang sudah dikonfirmasi melindungi klasifikasi yang telah dipilih. Fingerprint persetujuan satuan dan massal sekarang mencakup profil, sehingga perubahan klasifikasi menuntut review ulang; tidak menambah langkah pada alur normal.

Planning snapshot skema 7: bila investasi diklasifikasikan eksplisit, plan_expense/direct_expense adalah beban tanpa investasi. Sharing tetap mengikuti kebijakan existing dan diasumsikan biaya (bukan investasi); surplus rencana sebelum investasi = pendapatan minus beban setelah sharing. Investasi disajikan terpisah; total belanja = beban setelah sharing + investasi; selisih setelah investasi = surplus rencana - investasi, bukan saldo kas dan bukan laba akuntansi terverifikasi. Katalog menambah tiga tabel: investasi per kategori, investasi per unit/kategori, selisih setelah investasi; rasio menggunakan beban tanpa investasi, tidak mengklaim CIR akuntansi tanpa validasi komponen pendapatan/beban. Seluruh rincian dan jadwal investasi tetap ada di lampiran. Draft dan resmi memakai sumber/profil yang sama, dengan gate masing-masing. Snapshot skema lama tetap utuh; draft buku yang sudah direview harus diperiksa ulang bila fingerprint berubah.

Untuk profil yang eksplisit, rekonsiliasi dan Monev menggunakan pagu beban tanpa investasi (termasuk agregat bulan); pagu investasi, total belanja dan selisih rencana setelah investasi tersedia secara terpisah. Pemetaan kategori investasi sebagai klasifikasi P&L ditolak saat buat/approve; jurnal posted dengan mapping lama yang bertentangan memunculkan blocker INVESTMENT_PNL_MAPPING. Akun neraca non_pnl tetap bukan realisasi beban. Ini bukan mesin realisasi investasi: jangan menjumlahkan semua mutasi neraca sebagai investasi atau kas. Laporan closing dengan profil baru menyertakan pagu investasi; profil lama tanpa key investment_categories mempertahankan struktur dan hitungan historis. Verifikasi jenis akun, kebijakan sharing, cakupan penyusutan/amortisasi, carry over, data aktual investasi serta komponen pendapatan lainnya oleh finance tetap diperlukan.

Regresi lokal 50 tes / 1305 assertions, ditambah 2 tes fokus / 37 assertions setelah guard kategori legacy kustom. Pengujian mencakup kedua kebijakan sharing, surplus positif dengan selisih setelah investasi negatif, stale review setelah profil berubah, legacy transfer, jurnal aset non-P&L, blocker mapping, closing, Monev, ekspor PDF/DOCX/XLSX. PDF sintetis 10 halaman dicek teks, nilai, nomor halaman, dan contact sheet; DOCX XML dan XLSX readback, belum rendering Word. Tidak ada perubahan produksi atau data RKA riil. Tahap berikutnya G4a: perbandingan RKA/RKAP dan realisasi historis terverifikasi, bukan imputasi tahun kosong.

## G4a.1 — Perbandingan historis dari buku terbit dan closing

Katalog historis tingkat organisasi otomatis menempel pada bagian Rekap Anggaran Organisasi, tanpa menu, konfigurasi, role, input angka, atau approval tambahan. Sumber perencanaan: versi pertama dan versi terbit terakhir untuk siklus saat ini dan tahun sebelumnya (satu siklus per organisasi/tahun; periode harus sepadan dan mata uang identik). Tidak mengasumsikan judul/versi revisi sebagai RKAP resmi. Dokumen terbit dipilih melalui nomor versi, rantai supersedes, identitas, hash, dan audit penerbitan; tidak menggunakan draf/angka hidup. Tabel memuat pendapatan, biaya langsung, sharing, beban setelah sharing, surplus, pendapatan pengecualian, investasi dan total belanja jika tersedia. Persentase perubahan = (rencana kini - versi terbit terakhir)/versi terbit terakhir * 100; v1 digunakan jika memang belum ada revisi. Jika versi terbaru rusak/tidak terverifikasi, tidak diam-diam menggantinya dengan versi lama. Persentase kosong untuk profil berbeda dan pembagi nol/negatif. Nilai sumber tetap dapat dibaca dengan cakupan sesuai profil aslinya.

Realisasi historis hanya dari siklus sebelumnya yang masih berstatus closed, closing dengan permintaan disahkan, run terverifikasi pemeriksa independen, hash laporan/identitas/period/mata uang cocok dan tanpa blocker. Tidak menghitung ulang jurnal lama. Rekap konsolidasi setelah eliminasi ditampilkan terpisah dari capaian manajerial (pagu dan aktual dari snapshot closing yang sama, termasuk transaksi internal). Capaian dihitung hanya bila pemisahan investasi sudah eksplisit dan tidak ada pengecualian pagu; pembagi nonpositif kosong. Ini bukan realisasi investasi, estimasi kas atau pembandingan P&L konsolidasi terhadap anggaran manajerial. Tidak ada realisasi tahun berjalan yang disisipkan dalam rekap anggaran perencanaan. Jika closing belum ada, dibuka ulang, atau tidak valid, status sumber tampil, tanpa tabel realisasi palsu.

Snapshot perencanaan skema 8 membekukan tabel, referensi dan fingerprint SHA-256 penuh dalam financial_report.historical_fingerprints. Review/publikasi menangkap ulang sumber; perubahan sumber historis membatalkan review lama. Dokumen terbit sebelumnya tidak berubah. Hash publikasi perencanaan baru mengurutkan key object secara deterministik sambil mempertahankan urutan list agar stabil setelah JSON disimpan di MySQL/SQLite. Snapshot lama tetap memakai algoritme lama; jika hash lama tidak bisa diverifikasi (misalnya urutan object JSON lama berubah oleh MySQL), nilai itu tidak digunakan otomatis. Tidak melakukan re-sign/backfill hash historis tanpa verifikasi. Ini masih memerlukan penanganan data legacy historis dan pemeriksaan dokumen riil.

Rekap historis muncul di pratinjau reviewer serta PDF, DOCX dan XLSX; bagian sumber historis mencatat status versi dan referensi hash ringkas. Tabel ringkas PDF tidak dipisah dari judul; bila tidak ada alokasi sharing, ringkasan nol cukup tanpa header rincian kosong. Workspace memilih tahun tertinggi sebagai siklus awal, bukan ID terbaru, agar memasukkan siklus historis tidak mengalihkan pekerjaan unit ke tahun lama. Pemilihan siklus manual tetap tersedia.

QA lokal: regresi 47 tes/1245 assertions; tes fokus setelah perbaikan layout/versi dan default tahun 6/111. Uji publikasi v1/v2, penurunan/kenaikan, nol, profil berubah, periode berbeda, organisasi asing, hash/rantai rusak, closing dibuka ulang, stale review dan ekspor dari snapshot; PDF sintetis 10 halaman dibaca kembali dan contact sheet diperiksa, judul/rekap utuh; DOCX XML dan XLSX readback. Browser desktop/mobile 2/2 setelah koreksi skenario pemilihan siklus; pemeriksaan akhir default tahun dilaporkan pada PR. Tidak ada data produksi diubah. Berikutnya G4a.2: rekap historis per unit/kategori dengan identitas stabil, keterbandingan eksplisit, dan sumber data historis nyata (termasuk RKAP yang benar-benar ditetapkan); jangan mengisi realisasi triwulan, carry over atau kategori yang tidak dapat diverifikasi.

## G4a.2 — Perbandingan per unit dan kategori dari sumber beku

Katalog historis skema perencanaan 9 menambah tabel perbandingan versi serta antar tahun per unit dan per kategori/unit; tabel terpasang otomatis di bagian Ringkasan Anggaran per Unit. Tidak ada role/menu/form, tabel database, dependensi, pengaturan, atau tahap persetujuan baru. Pratinjau detail dapat dibuka sesuai kebutuhan; dokumen PDF/DOCX/XLSX menyertakan tabel lengkap jika tersedia. Subtotal kategori organisasi ditandai, tidak dijumlahkan lagi dengan rincian per unit.

Proyeksi menggunakan ID unit dari leaf anggaran dan alokasi sharing dalam snapshot sumber yang lolos pemeriksaan versi, periode, mata uang, audit dan hash G4a.1. Nama/kode mengikuti identitas terbaru yang tersedia; ID dicantumkan untuk mencegah penggabungan unit berbeda dengan nama/kode yang sama. Unit historis yang tidak aktif tetap muncul jika memiliki rincian. Angka nol eksplisit dibedakan dari tidak ada rincian pada versi tertentu. Persentase perubahan memerlukan nilai pembanding positif, nilai rencana tersedia, serta profil yang sebanding. Kategori dikelompokkan dengan jenis pendapatan/beban/investasi menurut profil masing-masing snapshot, tanpa menduga klasifikasi dari nama kategori. Jumlah leaf dan alokasi diverifikasi terhadap rekap organisasi, dan terhadap rekap per ID unit jika tersedia. Snapshot lama yang memiliki leaf dan identitas yang sah masih dapat diproyeksikan walaupun rekap per unit belum menyimpan ID; snapshot tanpa rincian sah tidak dipaksa menghasilkan detail.

Rekonsiliasi yang dibuat setelah perubahan menyimpan ID/kode unit, jumlah rincian pagu/alokasi dan jumlah baris P&L yang terpetakan dalam laporan beku. Closing sah dengan metadata ini dapat menampilkan realisasi manajerial per unit (termasuk transaksi internal), bukan hasil eliminasi konsolidasi. Capaian dan deviasi hanya tersedia bila pagu sebanding (investasi telah dipisahkan secara eksplisit, tanpa pengecualian pagu), serta unit memiliki pagu dan aktivitas P&L; unit tanpa aktivitas tidak dipaksakan memiliki realisasi nol. Rekap aktual diperiksa terhadap total bruto closing. Closing lama tanpa metadata tetap menampilkan realisasi organisasi yang sah, bukan melakukan pencocokan unit menurut nama. Tidak ada backfill/re-sign atau perubahan snapshot terdahulu; rekonsiliasi existing yang sumbernya sama tetap memakai hasil lama, dan rekonsiliasi baru menggunakan metadata baru. Realisasi investasi maupun aktual per kategori belum dapat disimpulkan dari ringkasan ini.

QA lokal: 58 tes / 1517 assertions regresi gabungan, 2 tes fokus / 278 assertions setelah pemeriksaan tambahan salah alokasi unit dengan total organisasi sama, snapshot tanpa leaf, snapshot lama, versi rusak dan rantai terputus. Browser desktop/mobile 2/2 tanpa retry, menguji tampilan detail yang dapat dibuka, subtotal dan persentase, review dan unduhan draf. PDF sintetis 13 halaman diperiksa teks, nomor halaman, dan visual tabel historis; Word XML dan XLSX dibaca kembali (belum rendering Word). Tidak ada data produksi diubah. Selanjutnya lengkapi sumber historis riil dan penetapan RKAP secara eksplisit, atau lanjutkan proyeksi arus kas dari data yang sah; tidak mengasumsikan revisi sebagai RKAP, jurnal neraca sebagai investasi atau realisasi historis per kategori tanpa pemetaan.
