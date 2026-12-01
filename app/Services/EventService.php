<?php

namespace App\Services;

use App\Mail\ExternalEventInvitationMail;
use App\Models\User;
use App\Notifications\EventInvitationNotification;
use App\Repositories\Contracts\EventRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class EventService extends BaseService
{
    protected EventRepositoryInterface $eventRepository;

    public function __construct(EventRepositoryInterface $eventRepository)
    {
        $this->eventRepository = $eventRepository;
    }

    private function pgBoolTrue(): string|bool
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'true' : true;
    }

    private function assertNoMeetingConflicts(array $taggedUserIds, string $startDate, string $endDate, ?string $excludeEventId = null): void
    {
        if (empty($taggedUserIds)) {
            return;
        }

        $conflictingUsers = User::whereIn('id', $taggedUserIds)
            ->whereHas('taggedEvents', function ($query) use ($startDate, $endDate, $excludeEventId) {
                if ($excludeEventId) {
                    $query->where('events.id', '!=', $excludeEventId);
                }
                $query->where('is_meeting', $this->pgBoolTrue())
                    ->where('start_date', '<', $endDate)
                    ->where('end_date', '>', $startDate);
            })->pluck('first_name')->toArray();

        if (! empty($conflictingUsers)) {
            $names = implode(', ', $conflictingUsers);
            throw new \RuntimeException("Schedule conflict: $names already have a meeting scheduled during this time.");
        }
    }

    public function createEvent(array $data, ?array $taggedUserIds = [])
    {
        $taggedUserIds = $taggedUserIds ?? [];

        if (! empty($data['is_meeting']) && ! empty($taggedUserIds)) {
            $this->assertNoMeetingConflicts($taggedUserIds, (string) $data['start_date'], (string) $data['end_date']);
        }

        $event = DB::transaction(function () use ($data, $taggedUserIds) {
            $event = $this->eventRepository->create($data);

            if (! empty($taggedUserIds)) {
                $syncData = [];
                foreach ($taggedUserIds as $userId) {
                    $syncData[$userId] = ['id' => Str::uuid()->toString()];
                }
                $event->taggedUsers()->sync($syncData);
            }

            return $event->load(['taggedUsers', 'creator']);
        });

        // Dispatch notifications and external mail after DB commit so mail errors do not roll back the event
        if (! empty($taggedUserIds)) {
            $users = User::whereIn('id', $taggedUserIds)->get();
            try {
                Notification::send($users, new EventInvitationNotification($event));
            } catch (\Throwable $e) {
                Log::warning('Failed to send event invitation notification', ['event_id' => $event->id, 'error' => $e->getMessage()]);
            }
        }

        if (! empty($data['external_participants']) && is_array($data['external_participants'])) {
            foreach ($data['external_participants'] as $email) {
                try {
                    Mail::to($email)->queue(new ExternalEventInvitationMail($event));
                } catch (\Throwable $e) {
                    Log::warning('Failed to send external event invitation', ['event_id' => $event->id, 'email' => $email, 'error' => $e->getMessage()]);
                }
            }
        }

        return $event;
    }

    public function updateEvent(string $id, array $data, ?array $taggedUserIds = null)
    {
        $existingEvent = $this->eventRepository->findOrFail($id);

        $effectiveIsMeeting = array_key_exists('is_meeting', $data) ? (bool) $data['is_meeting'] : (bool) $existingEvent->is_meeting;
        $effectiveStartDate = (string) ($data['start_date'] ?? $existingEvent->start_date);
        $effectiveEndDate = (string) ($data['end_date'] ?? $existingEvent->end_date);
        $effectiveTaggedUsers = $taggedUserIds ?? $existingEvent->taggedUsers()->pluck('users.id')->toArray();

        if ($effectiveIsMeeting && ! empty($effectiveTaggedUsers)) {
            $this->assertNoMeetingConflicts($effectiveTaggedUsers, $effectiveStartDate, $effectiveEndDate, $id);
        }

        $toAdd = [];
        $event = DB::transaction(function () use ($id, $data, $taggedUserIds, &$toAdd) {
            $this->eventRepository->update($data, $id);
            $event = $this->eventRepository->findOrFail($id);

            if ($taggedUserIds !== null) {
                $existingUserIds = $event->taggedUsers()->pluck('users.id')->toArray();
                $toAdd = array_values(array_diff($taggedUserIds, $existingUserIds));
                $toRemove = array_values(array_diff($existingUserIds, $taggedUserIds));

                if (! empty($toRemove)) {
                    $event->taggedUsers()->detach($toRemove);
                }

                if (! empty($toAdd)) {
                    $syncData = [];
                    foreach ($toAdd as $userId) {
                        $syncData[$userId] = ['id' => Str::uuid()->toString()];
                    }
                    $event->taggedUsers()->attach($syncData);
                }
            }

            return $event->load(['taggedUsers', 'creator']);
        });

        if (! empty($toAdd)) {
            $newUsers = User::whereIn('id', $toAdd)->get();
            try {
                Notification::send($newUsers, new EventInvitationNotification($event));
            } catch (\Throwable $e) {
                Log::warning('Failed to send event invitation notification on update', ['event_id' => $event->id, 'error' => $e->getMessage()]);
            }
        }

        if (! empty($data['external_participants']) && is_array($data['external_participants'])) {
            foreach ($data['external_participants'] as $email) {
                try {
                    Mail::to($email)->queue(new ExternalEventInvitationMail($event));
                } catch (\Throwable $e) {
                    Log::warning('Failed to send external event invitation on update', ['event_id' => $event->id, 'email' => $email, 'error' => $e->getMessage()]);
                }
            }
        }

        return $event;
    }
}
