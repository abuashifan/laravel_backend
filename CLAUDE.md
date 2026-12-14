# Instruksi Backend untuk Claude

Baca `AGENTS.md` di folder ini sebelum bekerja. Status project dan data pada
`AGENTS.md` berlaku juga untuk Claude: Finlite masih development, domain aplikasi
dipakai untuk testing, belum ada pengguna produksi, dan seluruh transaksi saat
ini adalah data uji. Jangan menambahkan syarat kompatibilitas izin lama karena
asumsi pengguna produksi saat mengerjakan rencana hak akses per pengguna.

## Menjalankan tes: lokal sempit, CI penuh hanya di `main`

Tes penuh dijalankan di GitHub Actions, bukan lokal. `php artisan test` penuh di
sandbox butuh ±9 menit; workflow `Tests` di CI berjalan paralel (±4-6 menit) dan
itulah syarat deploy Render ("After CI Checks Pass"). **CI hanya berjalan di
`main` (push/merge) dan lewat `workflow_dispatch`; pull request tidak memicu CI**,
supaya tes yang sama tidak berjalan dua kali.

- **Sebelum merge, jalankan tes lokal untuk area yang diubah:** suite modulnya,
  mis. `php artisan test tests/Feature/Sales tests/Feature/Purchase`, atau
  `--filter <nama>`. Jangan menjalankan suite penuh lokal.
- **Kegagalan CI di `main` menahan deploy, bukan membatalkannya:** kode yang gagal
  tes tidak di-deploy, tetapi `main` tetap berisi kode itu sampai diperbaiki.
  Pantau run setelah merge dan perbaiki segera (commit baru), jangan dibiarkan.
- **Mau tes penuh sebelum merge?** Jalankan manual di branch:
  `gh workflow run tests.yml -R abuashifan/laravel_backend --ref <branch>`, lalu cari
  run-nya dengan `gh run list -R abuashifan/laravel_backend -b <branch> -L 1 --json event,databaseId`
  (event `workflow_dispatch`). Pakai untuk perubahan besar atau berisiko (migrasi,
  jurnal, model inti).
- **Memantau run (`main` atau dispatch):**
  - `gh run list -R abuashifan/laravel_backend -b <branch> -L 3`
  - `gh run watch <run-id> -R abuashifan/laravel_backend --exit-status`
  - `gh run view <run-id> -R abuashifan/laravel_backend --log-failed` (bila gagal)
  - `gh api "repos/abuashifan/laravel_backend/actions/runs?branch=<branch>"`
- **PR dibuka saat siap ditinjau atau di-merge**, bukan untuk memicu CI. Branch yang
  PR-nya sudah di-merge dimulai ulang dari `main` terbaru sebelum pekerjaan berikutnya.
  PR draft tidak memicu deploy (Render hanya deploy dari `main`).
- **Jangan pakai `gh pr ...`** (list, checks, create, merge): perintah itu memakai
  GraphQL dan ditolak di sesi Claude Code (HTTP 403). Untuk PR dan statusnya pakai
  `gh api` REST (`repos/{owner}/{repo}/pulls/...`) atau tool GitHub MCP bila tersedia.
- **Jangan menyatakan tes hijau** sebelum run untuk commit TERBARU (cocokkan
  `head_sha`) berstatus `completed` dan `success`. Run lama dari commit
  sebelumnya tidak berlaku. Tes lokal yang sempit boleh dilaporkan apa adanya
  ("tes Sales dan Purchase hijau lokal"), bukan sebagai "CI hijau". Kalau gagal,
  baca `--log-failed`, perbaiki, push ulang. Kalau `gh` gagal otentikasi, pakai
  tool GitHub MCP atau laporkan; jangan diam-diam kembali menjalankan suite penuh lokal.
- **Yang tetap lokal:** suite `TenantPgsql` (termasuk uji beban `PosLoadTest`)
  butuh Postgres dan `TENANT_TEST_PGSQL_URL`, tidak dijalankan di job utama.
  Jalankan lokal bila perubahan menyentuh jalur itu. Aturan ini hanya untuk
  backend ini; `finlite_pos` (E2E butuh PHP dan repo backend, tanpa CI) dan
  `react_frontend` (build ±2 detik) tetap diuji lokal.

## Sebelum rilis production: cadangan wajib

Jangan menyatakan Finlite siap rilis production sebelum cadangan database Neon
beres. Per 14 November 2026 belum: retensi pemulihan hanya 6 jam, tanpa snapshot
terjadwal, branch `production` belum dilindungi, dan pemulihan belum pernah diuji.
Daftar periksa lengkap ada di `Finlite_knowladge`:
`plans/ekosistem-aplikasi-pendukung/08-finlite-pos-rencana-fase.md`
(bagian "Daftar periksa sebelum rilis production"). Ingatkan pemilik setiap kali
pembicaraan menyentuh rilis, deploy production, atau mengundang toko sungguhan.
