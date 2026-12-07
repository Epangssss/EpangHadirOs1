# HadirOS - Aplikasi Absensi Karyawan Outsourcing per Site

Aplikasi web absensi karyawan outsourcing (OS) berbasis lokasi penempatan (**site**) yang dibangun dengan **Laravel 13** dan **Go 1.27 REST API** (dengan fallback otomatis ke Laravel standalone serta dukungan database **MySQL** maupun **SQLite**).

---

## Mode Live

Aplikasi dapat langsung dicoba secara online pada tautan berikut:

- **Live Demo:** https://epang.42web.io/

---

## Pratinjau Tampilan Aplikasi

<table>
  <thead>
    <tr>
      <th>Tampilan Desktop</th>
      <th>Tampilan Mobile</th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td align="center" valign="middle">
        <img src="docs/images/desktop-preview.png" width="520" alt="Tampilan Desktop HadirOS">
      </td>
      <td align="center" valign="middle">
        <img src="docs/images/mobile-preview.png" width="230" alt="Tampilan Mobile HadirOS">
      </td>
    </tr>
  </tbody>
</table>

> **Simulasi Layar HP Scrollable (Full Page):**  
> Untuk menggulir seluruh halaman tampilan ponsel dari atas ke bawah di dalam bingkai iPhone 13 Pro, buka [**`docs/mobile-preview.html`**](docs/mobile-preview.html) di browser.

---

## Waktu Pengerjaan

Total waktu pengerjaan proyek pada workspace `tugas-maganghub` di Visual Studio Code tercatat selama **1 jam 47 menit 55 detik** (`1:47:55`).

<img src="docs/images/waktu-pengerjaan.png" width="340" alt="Bukti waktu pengerjaan 1 jam 47 menit 55 detik di Visual Studio Code pada workspace tugas-maganghub">

---

## Fitur Utama

1. **Data Karyawan & Site Penempatan**
   - Memuat **2 site** (`SITE-JKT` Site Jakarta Pusat dan `SITE-BKS` Site Bekasi) serta **6 karyawan fiktif** (`OS-001` hingga `OS-006`) dengan ID karyawan, nama lengkap, dan lokasi penempatan masing-masing.
2. **Absen Masuk & Pulang Otomatis (`Asia/Jakarta`)**
   - Tanggal dan jam tercatat otomatis oleh server pada zona waktu WIB saat tombol **Absen Masuk** atau **Absen Pulang** ditekan.
3. **Validasi Absensi Ketat**
   - Mencegah absen masuk lebih dari sekali pada hari yang sama.
   - Mencegah absen pulang sebelum melakukan absen masuk.
   - Mencegah absen pulang lebih dari sekali pada hari yang sama.
4. **Aturan Jadwal Shift (`08:00 - 17:00 WIB`)**
   - Tombol tetap terbuka untuk simulasi kapan saja, sementara status ketepatan waktu dihitung otomatis:
     - Masuk `<= 08:00:00 WIB` -> **Tepat Waktu**, `> 08:00:00 WIB` -> **Terlambat (+X mnt / +Xj Ym)**
     - Pulang `>= 17:00:00 WIB` -> **Sesuai Jadwal**, `< 17:00:00 WIB` -> **Pulang Cepat (-X mnt / -Xj Ym)**
5. **Riwayat & Rekap Operasional dengan Filter**
   - Menampilkan nama, kode karyawan, site, tanggal, jam masuk, jam pulang, dan status.
   - Dilengkapi filter **Tanggal**, **Site Penempatan**, tombol cepat **Hari Ini**, dan **Reset**.
6. **Tampilan Responsif (Desktop & Ponsel)**
   - Navigasi **burger menu** pada layar mobile (`< 768px`) dan tabel riwayat yang otomatis berubah menjadi kartu bertumpuk 3-tingkat tanpa gulir horizontal.

---

## Tutorial Penggunaan Aplikasi

### 1. Memilih Site & Karyawan
1. Pada panel utama **Catat Kehadiran Karyawan Per Site**, klik pil site (`Semua Site`, `SITE-BKS`, atau `SITE-JKT`) untuk menyaring daftar dropdown karyawan.
2. Pilih nama karyawan pada kolom **Pilih Karyawan** (atau klik tombol **Pilih untuk Absen** dari bagian **Daftar Karyawan per Site**).
3. Panel **Status Karyawan & Site** di sebelah kanan (atau di bawah pada layar ponsel) langsung menampilkan status kehadiran hari ini serta jam masuk/pulangnya.

### 2. Melakukan Absen Masuk & Absen Pulang
1. Klik **Absen Masuk** untuk mencatat kehadiran awal hari ini. Pesan konfirmasi hijau akan tampil lengkap dengan jam WIB dan evaluasi jadwal (`Tepat Waktu` atau `Terlambat`).
2. Jika tombol **Absen Masuk** diklik lagi untuk karyawan yang sama di hari yang sama, sistem menampilkan peringatan penolakan.
3. Jika tombol **Absen Pulang** diklik sebelum **Absen Masuk**, sistem menolak aksi tersebut.
4. Setelah selesai bekerja, pilih karyawan yang sama lalu klik **Absen Pulang**. Status pada rekap berubah dari **`Belum Pulang`** menjadi **`Lengkap`**.

### 3. Memfilter Riwayat & Rekap Absensi
1. Gulir ke bagian **Riwayat & Rekap Absensi** (atau klik menu **Riwayat & Rekap** dari navbar / menu burger mobile).
2. Pilih **Filter Tanggal** dan/atau **Filter Site Penempatan**, lalu tekan **Terapkan Filter**.
3. Gunakan tombol **Hari Ini** untuk melihat catatan tanggal aktif saja, atau **Reset** untuk menampilkan seluruh riwayat kembali.

---

## Panduan Instalasi & Menjalankan Lokal

### Prasyarat
- **PHP 8.2+** (dengan ekstensi `pdo_mysql` atau `pdo_sqlite`) & **Composer**
- **Go 1.24+** (terpasang di `C:\Program Files (x86)\Go` atau `PATH`)
- **Node.js & npm** (untuk build aset Vite)

### Langkah Menjalankan
1. **Pasang dependensi & bangun aset frontend**:
   ```powershell
   composer install
   npm install
   npm run build
   ```
2. **Konfigurasi `.env` & jalankan migrasi + seeder**:
   ```powershell
   php artisan migrate:fresh --seed
   ```
   *(Jika memakai SQLite di Windows saat `pdo_sqlite` tidak aktif di `php.ini`, tambahkan `-d extension=pdo_sqlite -d extension=sqlite3` sebelum `artisan`.)*
3. **Jalankan Laravel + Go REST API sekaligus**:
   ```powershell
   .\serve.ps1
   ```
   - Layanan Go berjalan di `http://127.0.0.1:8081`
   - Aplikasi Web Laravel berjalan di `http://127.0.0.1:8000`
   - Buka `http://127.0.0.1:8000` di browser komputer atau ponsel.

---

## Pengujian Otomatis

- **Pengujian Laravel (PHPUnit)**:
  ```powershell
  php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
  ```
- **Pengujian Go API**:
  ```powershell
  cd go-service
  & "C:\Program Files (x86)\Go\bin\go.exe" test -v ./...
  ```
