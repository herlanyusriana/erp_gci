# Task 01: Database Schema, Seeder Checklist P2H, Permissions & Reset Guard

**Source:** `TRD.md` §2 & §5.2 & §7.4

**What to build:** Membuat migrasi 6 tabel forklift (`forklifts`, `forklift_operators`, `forklift_checklist_items`, `forklift_inspections`, `forklift_inspection_results`, `forklift_usage_logs`, `forklift_maintenance_logs`), partial unique index PostgreSQL untuk eksklusivitas sesi + soft-delete unik, seeder permission & role `forklift-operator`, seeder default butir checklist P2H (`id`/`en`/`ko`), serta integrasi ke `erp:reset-data`.

## Acceptance criteria

- [x] 7 tabel terbuat melalui migrasi `2026_12_05_*` sesuai tipe kolom & FK di TRD §2 (`forklifts`, `forklift_operators` tanpa NIK, `forklift_checklist_items`, `forklift_inspections`, `forklift_inspection_results`, `forklift_usage_logs`, `forklift_maintenance_logs`).
- [x] Partial unique index PostgreSQL aktif: `uq_forklift_active_session` & `uq_operator_active_session` (`WHERE status = 'active' AND deleted_at IS NULL`) + partial unique `code` / `sio_number` / `user_id`.
- [x] `RolesAndPermissionsSeeder` dan migrasi idempoten menambahkan role `forklift-operator` dan permissions `forklift.view`, `forklift.create`, `forklift.update`, `forklift.delete`, `forklift.operator_manage`, `forklift.operate`, `forklift.force_checkout`, `forklift.maintain`.
- [x] Role `forklift-operator` hanya mendapat `forklift.operate`; `management` hanya read-only `forklift.view`; `super-admin` mendapat semua; `engineering` mendapat `forklift.create/update/delete/maintain`; `warehouse`/`production` mendapat `forklift.force_checkout` + `forklift.operator_manage`; `it-admin` mendapat `forklift.operator_manage`.
- [x] `ForkliftChecklistSeeder` mengisi butir P2H awal untuk `all`, `electric`, `diesel`, `lpg` dalam 3 bahasa.
- [x] `ResetTransactionalData` memasukkan tabel master ke `MASTER`, tabel transaksi ke `TRANSACTIONAL`, dan memulihkan status unit `in_use`/`maintenance` ke `available` setelah reset.

## Verification

- [x] Migration succeeds cleanly (`php artisan migrate`).
- [x] Existing `ResetTransactionalDataTest` and `RolePermissionTest` remain green.

## Blocked by

None — can start immediately.

## Files likely touched

- `database/migrations/2026_12_05_000001_create_forklift_tables.php`
- `database/migrations/2026_12_05_000002_add_forklift_roles_and_permissions.php`
- `database/seeders/RolesAndPermissionsSeeder.php`
- `database/seeders/ForkliftChecklistSeeder.php`
- `database/seeders/DatabaseSeeder.php`
- `app/Console/Commands/ResetTransactionalData.php`

## Rollback

`php artisan migrate:rollback --step=2` & restore `RolesAndPermissionsSeeder` + `ResetTransactionalData`.
