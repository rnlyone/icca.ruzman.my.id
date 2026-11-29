# Latihan Soal — icca.ruzman.my.id

Isi folder ini:

| File | Fungsi |
|---|---|
| `index.html` | Halaman latihan untuk murid (satu soal per layar, peta soal, tandai soal, kirim hasil ke WhatsApp) |
| `dashboard.php` | Dashboard pengelola set soal: upload JSON, tempel JSON, buat dari template, edit, terbitkan/sembunyikan, tampil di halaman depan, duplikat, unduh, ganti alamat, hapus, ganti password |
| `sets/` | Salinan publik set soal yang **diterbitkan** (dibaca `index.html`) |
| `sets/bindo-sas-kelas3.json` | Soal Bahasa Indonesia Icca (Set 1 & Set 2) yang sudah dikonversi |
| `.htaccess` | Link pendek `/s/nama-set`, mengunci folder `data/` |
| `data/` | (dibuat otomatis) password, daftar set, file sumber termasuk draft — **privat** |

## Cara deploy

1. Buka File Manager / FTP hosting, masuk ke folder root subdomain **icca.ruzman.my.id** (biasanya `public_html/icca` atau `icca.ruzman.my.id/`).
2. Upload **semua** isi folder ini, termasuk file tersembunyi `.htaccess`. Butuh PHP 7.4 atau lebih baru (8.x disarankan).
3. Pastikan folder bisa ditulis PHP (permission folder 755; kalau gagal simpan, coba 775).
4. **Langsung** buka `https://icca.ruzman.my.id/dashboard.php` dan buat password (min. 8 karakter). Siapa pun yang membuka pertama kali bisa membuat password, jadi jangan ditunda.
5. Soal Icca sudah aktif di:
   - `https://icca.ruzman.my.id/?s=bindo-sas-kelas3`
   - atau link pendek `https://icca.ruzman.my.id/s/bindo-sas-kelas3`

Kalau server memakai **Nginx** (bukan Apache), `.htaccess` tidak berlaku. Tambahkan di konfigurasi:

```nginx
location ^~ /data/ { deny all; }
location ~ ^/s/([a-z0-9-]+)/?$ { try_files /index.html =404; }
```

## Alur pakai

1. Dashboard → **Tambah Set Soal** → upload file `.json` (atau tempel teksnya).
2. Centang **Langsung terbitkan** → setelah tersimpan, muncul link `…/?s=<alamat>` beserta tombol Salin, Buka, dan Bagikan (WhatsApp).
3. Mau mengubah soal? **Edit** → ubah JSON → **Rapikan & cek** (menunjukkan baris yang salah) → **Simpan** (atau Ctrl/Cmd+S). Kesalahan isi (jawaban di luar pilihan, soal kosong, dll.) ditampilkan per nomor soal dan tidak akan tersimpan sampai diperbaiki.
4. **Sembunyikan** = link mati sementara (jadi draft). **Tampilkan di depan** = muncul di daftar `https://icca.ruzman.my.id/`. Set yang diterbitkan tapi tidak ditampilkan di depan tetap bisa dibuka lewat link.

## Format JSON

```json
{
  "title": "Latihan Bahasa Indonesia",
  "student": "Icca",
  "subtitle": "Semangat belajar, Icca!",
  "footer": "Kelas 3 SD · SAS Semester I",
  "whatsapp": "6289657721121",
  "sets": [
    {
      "name": "Set 1",
      "mc": [
        { "question": "Benda yang berbentuk bulat adalah ....",
          "options": ["Buku", "Bola", "Pensil", "Penggaris"],
          "answer": "B" },
        { "passage": "<b>Bacaan untuk nomor 2–4:</b><br>Rina senang membantu ibu ...",
          "passage_count": 3,
          "question": "Ide pokok bacaan di atas adalah ....",
          "options": ["...", "...", "...", "..."],
          "answer": "A" }
      ],
      "essay": [
        { "question": "Tuliskan tiga benda berbentuk bulat.",
          "passage": "(opsional)",
          "key": "Contoh: bola, kelereng, jeruk." }
      ]
    }
  ]
}
```

- `answer`: huruf `A`–`F` (atau indeks angka mulai 0). Pilihan 2–6.
- `passage` + `passage_count`: bacaan ditampilkan di soal itu dan beberapa soal berikutnya.
- `sub`: keterangan tambahan di bawah soal (opsional).
- `key`: kunci essay, hanya terlihat di Pojok Mommy.
- `whatsapp`: nomor tujuan hasil; kalau kosong dipakai `6289657721121`.
- Tag yang boleh di teks: `<b> <i> <u> <strong> <em> <br>`. Tag lain otomatis dimatikan.
- Nama field versi lama (`q`, `o`, `ans`, `before`, `span`, `text`) juga diterima.

## Catatan

- Jawaban murid tersimpan di browser HP/laptop masing-masing per set soal. Kalau isi soal diubah (jumlah/urutan), progres di perangkat murid dimulai ulang.
- Hasil dikirim lewat tombol **Kirim Hasil ke WhatsApp**: WhatsApp terbuka dengan pesan terisi (nilai, nomor yang salah, jawaban essay, penilaian Mommy, soal yang ditandai), lalu tinggal tekan Kirim.
- Zona waktu dashboard: ubah `TIMEZONE` di baris atas `dashboard.php` (default `Asia/Jakarta`).
