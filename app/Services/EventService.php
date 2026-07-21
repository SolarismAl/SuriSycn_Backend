<?php

namespace App\Services;

use App\Repositories\Contracts\EventRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Exception;

class EventService extends BaseService
{
    protected EventRepositoryInterface $eventRepository;

    public function __construct(EventRepositoryInterface $eventRepository)
    {
        $this->eventRepository = $eventRepository;
    }

    public function createEvent(array $data, ?array $taggedUserIds = [])
    {
        // Conflict detection for meetings
        if (($data['is_meeting'] ?? false) && !empty($taggedUserIds)) {
            // Check if any tagged user already has a meeting at this time
            $conflictingUsers = \App\Models\User::whereIn('id', $taggedUserIds)
                ->whereHas('taggedEvents', function ($query) use ($data) {
                    $query->where('is_meeting', true)
                          ->where(function ($q) use ($data) {
                              $q->whereBetween('start_date', [$data['start_date'], $data['end_date']])
                                ->orWhereBetween('end_date', [$data['start_date'], $data['end_date']])
                                ->orWhere(function ($q2) use ($data) {
                                    $q2->where('start_date', '<=', $data['start_date'])
                                       ->where('end_date', '>=', $data['end_date']);
                                });
                          });
                })->pluck('first_name')->toArray();

            if (!empty($conflictingUsers)) {
                $names = implode(', ', $conflictingUsers);
                throw new \Exception("Schedule conflict: $names already have a meeting scheduled during this time.");
            }
        }

        DB::beginTransaction();
        try {
            $event = $this->eventRepository->create($data);

            if (!empty($taggedUserIds)) {
                $syncData = [];
                foreach ($taggedUserIds as $userId) {
                    $syncData[$userId] = ['id' => \Illuminate\Support\Str::uuid()->toString()];
                }
                $event->taggedUsers()->sync($syncData);

                // Notify users
                $users = \App\Models\User::whereIn('id', $taggedUserIds)->get();
                \Illuminate\Support\Facades\Notification::send($users, new \App\Notifications\EventInvitationNotification($event));
            }

            // Notify external participants
            if (isset($data['external_participants']) && is_array($data['external_participants']) && !empty($data['external_participants'])) {
                foreach ($data['external_participants'] as $email) {
                    \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\ExternalEventInvitationMail($event));
                }
            }

            DB::commit();
            return $event->load('taggedUsers');
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function updateEvent(string $id, array $data, ?array $taggedUserIds = null)
    {
        // Conflict detection for meetings
        if (($data['is_meeting'] ?? false) && !empty($taggedUserIds)) {
            // Check if any tagged user already has a meeting at this time
            $conflictingUsers = \App\Models\User::whereIn('id', $taggedUserIds)
                ->whereHas('taggedEvents', function ($query) use ($data, $id) {
                    $query->where('events.id', '!=', $id)
                          ->where('is_meeting', true)
                          ->where(function ($q) use ($data) {
                              $q->whereBetween('start_date', [$data['start_date'], $data['end_date']])
                                ->orWhereBetween('end_date', [$data['start_date'], $data['end_date']])
                                ->orWhere(function ($q2) use ($data) {
                                    $q2->where('start_date', '<=', $data['start_date'])
                                       ->where('end_date', '>=', $data['end_date']);
                                });
                          });
                })->pluck('first_name')->toArray();

            if (!empty($conflictingUsers)) {
                $names = implode(', ', $conflictingUsers);
                throw new \Exception("Schedule conflict: $names already have a meeting scheduled during this time.");
            }
        }

        DB::beginTransaction();
        try {
            $this->eventRepository->update($data, $id);
            $event = $this->eventRepository->findOrFail($id);

            if ($taggedUserIds !== null) {
                $existingUserIds = $event->taggedUsers()->pluck('users.id')->toArray();
                $toAdd = array_diff($taggedUserIds, $existingUserIds);
                $toRemove = array_diff($existingUserIds, $taggedUserIds);

                if (!empty($toRemove)) {
                    $event->taggedUsers()->detach($toRemove);
                }

                if (!empty($toAdd)) {
                    $syncData = [];
                    foreach ($toAdd as $userId) {
                        $syncData[$userId] = ['id' => \Illuminate\Support\Str::uuid()->toString()];
                    }
                    $event->taggedUsers()->attach($syncData);

                    // Notify only newly added users
                    $newUsers = \App\Models\User::whereIn('id', $toAdd)->get();
                    \Illuminate\Support\Facades\Notification::send($newUsers, new \App\Notifications\EventInvitationNotification($event));
                }
            }

            // Notify external participants
            if (isset($data['external_participants']) && is_array($data['external_participants']) && !empty($data['external_participants'])) {
                foreach ($data['external_participants'] as $email) {
                    \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\ExternalEventInvitationMail($event));
                }
            }

            DB::commit();
            return $event->load('taggedUsers');
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
}
