# Module Updater

Self-update app Digitalku dari GitHub Releases yang ditandatangani. Spec: `docs/spec/09-operasional.md` §5.

- Cek rilis harian (scheduler 05:30) + tombol **Cek sekarang** di Tools → Pembaruan. Versi baru → notifikasi ke Super Admin + badge menu.
- Update manual (tombol / CLI), 2 tahap:
  1. pra-cek (PHP, ekstensi, ruang disk, izin tulis, kunci publik) → maintenance → backup → unduh → cocokkan sha256 + tanda tangan Ed25519 → ekstrak → ganti file
  2. di request/proses baru (kode baru): migrasi → sinkronisasi permission & modul → bersihkan cache → maintenance mati
- Gagal di tahap 2 → file lama dikembalikan, database dipulihkan dari backup (jika ada `BackupDriver`).
- Dipertahankan: `.env`, `storage/`, `public/storage`, `public/uploads` (`dk-updater.preserve`).
- Server tidak bisa menulis file aplikasi → halaman menampilkan panduan update manual.
- Izin `updater.update.view` / `updater.update.run`: default hanya Super Admin.

## CLI

```bash
php artisan dk:update:check
php artisan dk:update [--yes] [--without-db-backup]
php artisan dk:update:finish      # lanjutkan update yang berhenti setelah file diganti
```

## Rilis bertanda tangan

```bash
php tools/build/sign.php keygen                         # sekali; simpan secret key baik-baik
DK_SIGNING_KEY=<secret> tools/build/release.sh app-siakad-kampus 1.0.0
```

Unggah ke GitHub Release `v1.0.0`: `<app>-v1.0.0.zip`, `.zip.sha256`, `.zip.sig`, `<app>-v1.0.0.json`.
Kunci publik dipasang di `config/dk-updater.php` milik app (`public_key`) atau `DK_UPDATE_PUBLIC_KEY`.

## Backup

`Contracts\BackupDriver` (`backup()`, `restoreDatabase()`) diisi oleh module-backup. Tanpa itu, update hanya bisa
berjalan setelah admin mengonfirmasi lanjut tanpa backup database.

## Lisensi
AGPL-3.0-only + syarat atribusi Pasal 7(b). Lihat `LICENSE`.
