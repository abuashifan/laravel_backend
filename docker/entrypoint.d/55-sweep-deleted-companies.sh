#!/bin/sh
# Buang permanen perusahaan yang sudah dihapus dan lewat masa pemulihannya (30 hari, config/companies.php).
# Server ini tidak punya penjadwal harian, jadi dijalankan setiap container start, sebelum migrasi tenant.
# Kegagalan tidak boleh menghentikan container.
echo "Membersihkan perusahaan yang lewat masa pemulihan..."
php /var/www/html/artisan companies:sweep-deleted --no-interaction || echo "Pembersihan perusahaan gagal (lihat log di atas)."
exit 0
