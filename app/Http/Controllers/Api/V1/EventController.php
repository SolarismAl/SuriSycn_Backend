<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\BaseApiController;
use App\Http\Requests\StoreEventRequest;
use App\Http\Requests\UpdateEventRequest;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Repositories\Contracts\EventRepositoryInterface;
use App\Services\EventService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EventController extends BaseApiController
{
    protected EventService $eventService;
    protected EventRepositoryInterface $eventRepository;

    public function __construct(EventService $eventService, EventRepositoryInterface $eventRepository)
    {
        $this->eventService = $eventService;
        $this->eventRepository = $eventRepository;
    }

    public function index(Request $request)
    {
        $events = $this->eventRepository->all();
        return $this->successResponse(EventResource::collection($events), 'Events retrieved successfully');
    }

    public function store(StoreEventRequest $request)
    {
        Gate::authorize('create', Event::class);

        $data = $request->validated();
        $data['created_by'] = $request->user()->id;

        try {
            $event = $this->eventService->createEvent($data, $data['tagged_users'] ?? []);
            return $this->successResponse(new EventResource($event), 'Event created successfully', 201);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'Schedule conflict')) {
                return $this->errorResponse($e->getMessage(), 409);
            }
            throw $e;
        }
    }

    public function show(string $id)
    {
        $event = $this->eventRepository->findOrFail($id)->load('taggedUsers');
        Gate::authorize('view', $event);

        return $this->successResponse(new EventResource($event), 'Event retrieved successfully');
    }

    public function update(UpdateEventRequest $request, string $id)
    {
        $existingEvent = $this->eventRepository->findOrFail($id);
        Gate::authorize('update', $existingEvent);

        $data = $request->validated();
        $taggedUsers = array_key_exists('tagged_users', $data) ? $data['tagged_users'] : null;
        unset($data['tagged_users']);

        try {
            $event = $this->eventService->updateEvent($id, $data, $taggedUsers);
            return $this->successResponse(new EventResource($event), 'Event updated successfully');
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'Schedule conflict')) {
                return $this->errorResponse($e->getMessage(), 409);
            }
            throw $e;
        }
    }

    public function destroy(string $id)
    {
        $event = $this->eventRepository->findOrFail($id);
        Gate::authorize('delete', $event);

        $this->eventRepository->delete($id);
        return $this->successResponse(null, 'Event deleted successfully');
    }

    public function rsvp(Request $request, string $id)
    {
        $request->validate([
            'status' => 'required|in:going,declined,pending'
        ]);

        $event = $this->eventRepository->findOrFail($id);
        
        // Ensure user is tagged
        $userTag = $event->taggedUsers()->where('user_id', $request->user()->id)->first();
        if (!$userTag) {
            return $this->errorResponse('You are not invited to this event.', 403);
        }

        $event->taggedUsers()->updateExistingPivot($request->user()->id, ['status' => $request->status]);

        return $this->successResponse(null, 'RSVP updated successfully');
    }

    public function export(string $id)
    {
        $event = $this->eventRepository->findOrFail($id);
        Gate::authorize('view', $event);

        $start = $event->start_date->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $end = $event->end_date->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $now = now()->setTimezone('UTC')->format('Ymd\THis\Z');

        $uid = $event->id . '@surisync.gov';

        $ics = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//SuriSync//EN',
            'CALSCALE:GREGORIAN',
            'BEGIN:VEVENT',
            "DTSTART:$start",
            "DTEND:$end",
            "DTSTAMP:$now",
            "UID:$uid",
            'SUMMARY:' . $this->escapeIcsText($event->title ?? ''),
            'DESCRIPTION:' . $this->escapeIcsText($event->description ?? ''),
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        $content = implode("\r\n", $ics);

        return response($content)
            ->header('Content-Type', 'text/calendar; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="event_' . $event->id . '.ics"');
    }

    private function escapeIcsText(string $text): string
    {
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(["\r\n", "\r", "\n"], '\\n', $text);
        $text = str_replace([',', ';'], ['\\,', '\\;'], $text);

        return $text;
    }
}
