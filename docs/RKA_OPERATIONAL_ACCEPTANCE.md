# Penerimaan operasional RKA

Tujuan: memutuskan apakah release dapat dipakai dalam alur kerja organisasi nyata, tanpa membuat mekanisme approval, layar, atau role baru. Checklist ini untuk penanggung jawab aplikasi dan bisnis; pengguna tetap menjalankan alur existing.

**Status awal: belum disetujui untuk produksi.** CI hijau adalah syarat teknis, bukan pengganti verifikasi data dan UAT. Isi kolom bukti pada catatan rilis (commit, tanggal, pemeriksa, hasil dan referensi bukti); jangan menyimpan data rahasia ke Git.

## 1. Rehearsal instalasi dan upgrade

Gunakan release yang sama dengan kandidat CI dan salinan database terisolasi yang telah disetujui untuk pengujian. Pisahkan URL, kredensial, penyimpanan, email, dan scheduler dari produksi. Tetap gunakan APP_KEY existing untuk data yang membutuhkan key tersebut. Pastikan publikasi resmi dan pengingat email dinonaktifkan.

Setelah migrasi maju pada **salinan**, jalankan dengan runtime PHP 8.4 yang sama:

~~~bash
composer check-platform-reqs --no-dev
php artisan migrate:status
php artisan rka:sync-permissions --dry-run
php artisan rka:audit-legacy --json --strict
php artisan rka:remind-tasks --dry-run
php artisan schedule:list
~~~

- Migration status: semua migrasi kandidat sudah terpasang. Tidak menjalankan rollback bisnis, migrate:fresh, atau seeder browser pada produksi.
- Permission dry-run: catat permission yang masih kurang. Lengkapi menggunakan perintah existing pada rehearsal; verifikasi assignment pengguna tidak berubah.
- Audit: catat hasil data aktif, arsip, dan catatan review secara terpisah. Exit 1 pada strict berarti terdapat temuan/incomplete scan; jangan mengabaikannya hanya karena data masih dapat dibuka. Tinjau arsip secara independen, jangan mengubahnya untuk mengejar nol temuan. Catatan review (misalnya rencana bulanan parsial) bukan bukti data rusak.
- Backup: buktikan pemulihan cadangan database, file privat, konfigurasi, dan APP_KEY pada lingkungan isolasi; bandingkan jumlah record dan angka kontrol. Jangan mencatat rahasia pada bukti UAT.
- Validasi web: PHP-FPM/CLI, HTTPS, document root public, debug off, cache persisten, izin file, session login dan unggahan privat.

## 2. Skenario penerimaan bisnis

Pakai akun uji dengan role existing dan data contoh yang disetujui. Satu skenario boleh mencakup beberapa kontrol; tidak perlu membuat test case terpisah untuk setiap tombol.

| Skenario | Bukti minimum untuk PASS |
|---|---|
| RKA lama dan kategori aktif | Total per kategori/unit cocok dengan sumber kontrol; Gaji tetap manual, hierarki benar; arsip tidak tertimpa. |
| Akses dan pemisahan tugas | Penanggung jawab unit hanya mengakses ruang lingkupnya; finance read-only pada resource legacy sesuai aturan; kontributor, reviewer, editor, publisher tidak memperoleh akses finansial tambahan; cross-tenant dan self-approval ditolak. |
| Draf hingga persetujuan anggaran | Simpan, ajukan/tinjau sesuai workflow existing; revisi nominal dan perpindahan jadwal tampil dalam histori; transfer seimbang dan tidak melewati pagu. |
| Sharing Budget | Alokasi lama tetap berlaku saat revisi pending; mekanisme persetujuan unit/pusat dan pembatalan sesuai kebijakan yang dipakai organisasi. |
| Jurnal, rekonsiliasi, Monev | Jurnal sumber dan eliminasi benar; data belum terverifikasi ditandai; target parsial tidak dianggap lengkap; total periode dan sampel bulanan cocok dengan sumber. |
| Closing dan Buku RKA | Pemeriksa independen, snapshot sah, perubahan sumber tidak meloloskan closing; PDF/DOCX/XLSX cocok dengan angka snapshot dan narasi. Uji di pembaca asli yang akan digunakan. |
| Usability | Pengguna per role mampu menyelesaikan tugas tanpa akun admin pinjaman, input ganda, atau membuka halaman yang bukan tanggung jawabnya. Uji desktop dan perangkat mobile representatif. |

Untuk validasi publikasi resmi, gunakan hanya lingkungan rehearsal: aktifkan flag sementara bila seluruh prasyarat terpenuhi, lakukan penerbitan contoh, lalu kembalikan ke false. Pastikan dokumen hasil ekspor tidak mengubah snapshot.

## 3. Batas konversi data

Migrasi konsolidasi legacy ke rka_entries berbeda dari migrasi ke Workspace RKA multi-organisasi. Arsip tidak memiliki mapping tahun/organisasi yang terjamin. Jangan mengimpor atau menyalin anggaran dari arsip atau RKA aktif secara otomatis. Untuk setiap unit yang akan pindah ke Workspace, pemilik data harus menyetujui mapping organisasi, siklus, unit, kategori, akun, nilai dan jadwal. Bandingkan jumlah baris leaf (jangan menghitung parent dua kali) serta total pendapatan/beban per unit dan kategori. Jurnal resmi tetap berasal dari sumber akuntansi yang disahkan. Rekap historis yang mencampur realisasi dan proyeksi, serta daftar perubahan RKAP, bukan sumber transaksi jurnal. Cocokkan versi anggaran berlaku, total Detail terhadap Rekap, dan total bulanan terhadap nominal tahunan sebelum menyetujui mapping. Gunakan nilai sumber yang telah disetujui; jangan mengimpor subtotal atau membuat jurnal lawan untuk menutup selisih.

## 4. Keputusan rilis

GO hanya jika:

- kandidat CI lulus dan commit yang diuji sama dengan release;
- rehearsal instalasi/upgrade serta pemulihan berhasil;
- audit selesai, anomali aktif ditangani, temuan arsip dan catatan review diputuskan oleh pemilik data, angka kontrol disetujui;
- skenario bisnis, akses, visual dokumen dan usability yang relevan lulus;
- angka kontrol mencakup transaksi pada hari pertama dan terakhir siklus. Jika kandidat baru menemukan transaksi akhir periode yang belum tercakup dalam closing historis, tinjau selisih dengan pemilik data; jangan menimpa snapshot lama;
- pemilik bisnis dan penanggung jawab TI menyetujui batas cakupan dan rencana rollback.

Selain itu: NO-GO, catat blocker yang spesifik. Tidak perlu menambahkan fitur opsional untuk mencapai GO bila tidak diperlukan bisnis, tetapi jangan menyatakan suatu fitur wajib sudah selesai jika belum teruji. Logo, referensi halaman tiap bab, evaluasi fisik program, serta mapping ke Workspace harus diputuskan sesuai kebutuhan organisasi; fitur ini tidak boleh dianggap otomatis selesai.

Gunakan [panduan aaPanel](AAPANEL_DEPLOYMENT.md) untuk jendela deployment. Setelah release, lakukan smoke test dan pantau log. Bila gagal, pertahankan maintenance mode sampai pilihan pemulihan sesuai runbook disetujui. Rollback kode hanya aman bila kompatibilitas skema dan data teruji; setelah cutover atau penulisan data bisnis baru, jangan kembali ke kode yang melemahkan penguncian atau tidak memahami data baru. Publikasi resmi tetap false sampai persetujuan tersendiri.
