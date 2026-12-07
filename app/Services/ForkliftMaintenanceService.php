<?php

namespace App\Services;

use App\Exceptions\ForkliftRuleException;
use App\Models\Forklift;
use App\Models\ForkliftMaintenanceLog;
use App\Models\User;
use App\Support\DocumentNumber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class ForkliftMaintenanceService
{
    public function __construct(
        private readonly ForkliftSessionService $sessionService,
    ) {}

    /**
     * @param  array{
     *     severity: string,
     *     description: string,
     *     hour_meter_at_report?: float|int|string|null,
     *     photos?: list<UploadedFile>
     * }  $payload
     */
    public function openTicket(User $user, Forklift $forklift, array $payload): ForkliftMaintenanceLog
    {
        return DB::transaction(function () use ($user, $forklift, $payload): ForkliftMaintenanceLog {
            /** @var Forklift $lockedForklift */
            $lockedForklift = Forklift::query()->whereKey($forklift->id)->lockForUpdate()->firstOrFail();

            $severity = (string) $payload['severity'];
            if ($severity === ForkliftMaintenanceLog::SEVERITY_CRITICAL && $lockedForklift->status === Forklift::STATUS_IN_USE) {
                throw new ForkliftRuleException(
                    'FORKLIFT_IN_USE',
                    __('Unit sedang dipakai operator. Lakukan Force Check-out terlebih dahulu sebelum mengunci ke Maintenance.'),
                    422,
                );
            }

            if ($severity === ForkliftMaintenanceLog::SEVERITY_CRITICAL && $lockedForklift->status === Forklift::STATUS_CHARGING) {
                throw new ForkliftRuleException(
                    'FORKLIFT_CHARGING',
                    __('Unit sedang dalam pengisian daya aki. Selesaikan pengisian daya terlebih dahulu sebelum mengunci ke Maintenance.'),
                    422,
                );
            }

            $photoPaths = [];
            foreach ($payload['photos'] ?? [] as $photo) {
                if ($photo instanceof UploadedFile) {
                    $photoPaths[] = $this->sessionService->storePrivatePhoto($photo, 'forklift/maintenance');
                }
            }

            $hm = isset($payload['hour_meter_at_report']) && $payload['hour_meter_at_report'] !== '' && is_numeric($payload['hour_meter_at_report'])
                ? round((float) $payload['hour_meter_at_report'], 1)
                : (float) $lockedForklift->current_hour_meter;

            $ticket = DocumentNumber::retry(fn () => ForkliftMaintenanceLog::create([
                'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
                'forklift_id' => $lockedForklift->id,
                'reported_by_operator_id' => $user->forkliftOperator?->id,
                'reported_by_user_id' => $user->id,
                'source' => ForkliftMaintenanceLog::SOURCE_MANUAL_WEB,
                'severity' => $severity,
                'status' => ForkliftMaintenanceLog::STATUS_OPEN,
                'description' => trim((string) $payload['description']),
                'photo_paths' => $photoPaths,
                'hour_meter_at_report' => $hm,
                'reported_at' => now(),
            ]), 'ticket_no');

            if ($severity === ForkliftMaintenanceLog::SEVERITY_CRITICAL && $lockedForklift->status !== Forklift::STATUS_INACTIVE) {
                $lockedForklift->update([
                    'status' => Forklift::STATUS_MAINTENANCE,
                    'updated_by' => $user->id,
                ]);
            }

            return $ticket->fresh(['forklift', 'reportedByUser']);
        });
    }

    public function startRepair(User $user, ForkliftMaintenanceLog $ticket): ForkliftMaintenanceLog
    {
        return DB::transaction(function () use ($user, $ticket): ForkliftMaintenanceLog {
            /** @var ForkliftMaintenanceLog $lockedTicket */
            $lockedTicket = ForkliftMaintenanceLog::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($lockedTicket->status !== ForkliftMaintenanceLog::STATUS_OPEN) {
                throw new ForkliftRuleException('TICKET_INVALID_STATE', __('Hanya tiket berstatus open yang dapat dimulai perbaikannya.'), 422);
            }

            $lockedTicket->update([
                'status' => ForkliftMaintenanceLog::STATUS_IN_PROGRESS,
            ]);

            if ($lockedTicket->severity === ForkliftMaintenanceLog::SEVERITY_CRITICAL) {
                /** @var Forklift|null $forklift */
                $forklift = Forklift::query()->whereKey($lockedTicket->forklift_id)->lockForUpdate()->first();
                if ($forklift !== null && $forklift->status === Forklift::STATUS_AVAILABLE) {
                    $forklift->update([
                        'status' => Forklift::STATUS_MAINTENANCE,
                        'updated_by' => $user->id,
                    ]);
                }
            }

            return $lockedTicket->fresh(['forklift', 'reportedByUser']);
        });
    }

    /**
     * @param  array{
     *     resolution_notes: string,
     *     resolution_photo?: UploadedFile|null,
     *     release_forklift?: bool
     * }  $payload
     */
    public function resolveTicket(User $user, ForkliftMaintenanceLog $ticket, array $payload): ForkliftMaintenanceLog
    {
        return DB::transaction(function () use ($user, $ticket, $payload): ForkliftMaintenanceLog {
            /** @var ForkliftMaintenanceLog $lockedTicket */
            $lockedTicket = ForkliftMaintenanceLog::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($lockedTicket->status === ForkliftMaintenanceLog::STATUS_RESOLVED) {
                throw new ForkliftRuleException('TICKET_ALREADY_RESOLVED', __('Tiket kerusakan ini sudah diselesaikan.'), 422);
            }

            /** @var Forklift $forklift */
            $forklift = Forklift::query()->whereKey($lockedTicket->forklift_id)->lockForUpdate()->firstOrFail();

            $resolutionPhotoPath = ($payload['resolution_photo'] ?? null) instanceof UploadedFile
                ? $this->sessionService->storePrivatePhoto($payload['resolution_photo'], 'forklift/maintenance')
                : null;

            $lockedTicket->update([
                'status' => ForkliftMaintenanceLog::STATUS_RESOLVED,
                'resolved_by' => $user->id,
                'resolved_at' => now(),
                'resolution_notes' => trim((string) $payload['resolution_notes']),
                'resolution_photo_path' => $resolutionPhotoPath,
            ]);

            if (($payload['release_forklift'] ?? false) === true && $forklift->status === Forklift::STATUS_MAINTENANCE) {
                $this->releaseLockedForkliftIfClear($user, $forklift);
            }

            return $lockedTicket->fresh(['forklift', 'reportedByUser', 'resolvedBy']);
        });
    }

    public function releaseForkliftToAvailable(User $user, Forklift $forklift): Forklift
    {
        return DB::transaction(function () use ($user, $forklift): Forklift {
            /** @var Forklift $lockedForklift */
            $lockedForklift = Forklift::query()->whereKey($forklift->id)->lockForUpdate()->firstOrFail();

            if ($lockedForklift->status !== Forklift::STATUS_MAINTENANCE) {
                throw new ForkliftRuleException('FORKLIFT_NOT_IN_MAINTENANCE', __('Unit tidak berada dalam status maintenance.'), 422);
            }

            $this->releaseLockedForkliftIfClear($user, $lockedForklift);

            return $lockedForklift->fresh();
        });
    }

    private function releaseLockedForkliftIfClear(User $user, Forklift $lockedForklift): void
    {
        $hasCriticalOpen = ForkliftMaintenanceLog::query()
            ->where('forklift_id', $lockedForklift->id)
            ->where('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL)
            ->whereIn('status', [ForkliftMaintenanceLog::STATUS_OPEN, ForkliftMaintenanceLog::STATUS_IN_PROGRESS])
            ->exists();

        if ($hasCriticalOpen) {
            throw new ForkliftRuleException(
                'CRITICAL_MAINTENANCE_OPEN',
                __('Unit belum dapat diaktifkan karena masih ada tiket kerusakan kritis yang belum diselesaikan.'),
                422,
            );
        }

        if ($lockedForklift->activeUsageLog()->exists()) {
            throw new ForkliftRuleException('FORKLIFT_IN_USE', __('Unit sedang memiliki sesi pemakaian aktif.'), 422);
        }

        $lockedForklift->update([
            'status' => Forklift::STATUS_AVAILABLE,
            'updated_by' => $user->id,
        ]);
    }
}
