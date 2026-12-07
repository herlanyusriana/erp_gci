# Task 02: Eloquent Models, Document Numbering & Policies

**Source:** `TRD.md` §2 & §5.2, `AGENTS.md`

**What to build:** Membuat 7 model Eloquent lengkap dengan relasi, casts, `SoftDeletes`, generator nomor dokumen (`FU-YYMM-0001` & `FM-YYMM-0001` memakai `withTrashed()`), serta 4 Policy (`ForkliftPolicy`, `ForkliftChecklistItemPolicy`, `ForkliftOperatorPolicy`, `ForkliftUsageLogPolicy`, `ForkliftMaintenanceLogPolicy`).

## Acceptance criteria

- [x] Model `Forklift`, `ForkliftOperator`, `ForkliftChecklistItem`, `ForkliftInspection`, `ForkliftInspectionResult`, `ForkliftUsageLog`, `ForkliftMaintenanceLog` memiliki relasi lengkap, casts decimal/date/boolean/jsonb yang tepat, serta helper domain status/SIO.
- [x] `ForkliftUsageLog::generateUsageNo()` dan `ForkliftMaintenanceLog::generateTicketNo()` memakai `withTrashed()` agar nomor aman setelah soft delete dan siap dibungkus `DocumentNumber::retry`.
- [x] `User` model memiliki relasi `hasOne(ForkliftOperator::class)`.
- [x] Setiap Policy menerapkan otorisasi presisi sesuai matriks peran di Task 01 (`Gate::authorize`).

## Verification

- [x] `vendor/bin/pint --test` passes cleanly.
- [ ] Unit/Feature authorization checks cover all roles.

## Blocked by

Task 01.

## Files likely touched

- `app/Models/Forklift.php`
- `app/Models/ForkliftOperator.php`
- `app/Models/ForkliftChecklistItem.php`
- `app/Models/ForkliftInspection.php`
- `app/Models/ForkliftInspectionResult.php`
- `app/Models/ForkliftUsageLog.php`
- `app/Models/ForkliftMaintenanceLog.php`
- `app/Models/User.php`
- `app/Policies/ForkliftPolicy.php`
- `app/Policies/ForkliftOperatorPolicy.php`
- `app/Policies/ForkliftChecklistItemPolicy.php`
- `app/Policies/ForkliftUsageLogPolicy.php`
- `app/Policies/ForkliftMaintenanceLogPolicy.php`

## Rollback

Hapus file model & policy terkait dan kembalikan relasi di `User.php`.
