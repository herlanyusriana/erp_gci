# Task 03: Domain Services (Session, Maintenance, Analytics) & Private Photo Storage

**Source:** `PRD.md` §5 & §6, `TRD.md` §4 & §5.1 & §7, `AFD.md` §4

**What to build:** Mengimplementasikan 3 Domain Services di `app/Services/` agar tidak ada logika transaksional di controller:
1. `ForkliftSessionService`: parse kode QR JSON/plain, `resolveForOperator()` (urut: operator aktif -> SIO valid -> kapasitas tonase -> tidak ada sesi aktif operator -> forklift `available` + konteks `in_use`/`maintenance`), `inspectAndCheckIn()` (atomik `DB::transaction` + `lockForUpdate()` + idempotency + simpan foto P2H & HM ke disk `local` privat + buat tiket `critical`/`minor` + kunci unit bila `critical` + hitung `shift`, `work_date`, `shift_end_at` dari `ProductionPeriods`), `checkOut()`, `reportBreakdown()`, dan `forceCheckOut()`.
2. `ForkliftMaintenanceService`: `openTicket()`, `startRepair()`, `resolveTicket()`, `releaseForkliftToAvailable()` (blokir selama masih ada tiket `critical` belum `resolved`).
3. `ForkliftAnalyticsService`: ringkasan kartu live armada, daftar SIO `H-30 / H-7 / Expired`, serta filter query History & P2H.

## Acceptance criteria

- [x] Seluruh validasi keras K3 & HM berjalan di server (`sio_expired_date >= plant_today`, `capacity_ton <= max_capacity_ton`, `hour_meter_start >= current_hour_meter`, `hour_meter_end >= hour_meter_start`).
- [x] Idempotency key mencegah duplikasi pada double submit `check-in`, `check-out`, dan `breakdown`.
- [x] `ProductionPeriods` terintegrasi penuh menghitung `shift`, `work_date`, dan `shift_end_at` (termasuk Jumat Shift 3 & lintas tengah malam).
- [x] Foto bukti disimpan pada disk privat `local` (`forklift/inspections/...`, `forklift/usage/...`, `forklift/maintenance/...`) dengan validasi MIME & ukuran <= 2048 KB.

## Verification

- [x] `vendor/bin/pint --test` hijau.
- [ ] Logika service teruji penuh lewat Task 05 (Pest tests).

## Blocked by

Task 02.

## Files likely touched

- `app/Services/ForkliftSessionService.php`
- `app/Services/ForkliftMaintenanceService.php`
- `app/Services/ForkliftAnalyticsService.php`

## Rollback

Hapus ketiga service files di `app/Services/`.
