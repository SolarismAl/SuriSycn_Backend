<?php

namespace App\Jobs;

use App\Models\Event;
use App\Notifications\EventInvitationNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

class EventReminderJob implements ShouldQueue
{
    use Queueable;

    protected string $eventId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $eventId)
    {
        $this->eventId = $eventId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $event = Event::with(['taggedUsers', 'creator'])->find($this->eventId);
        if (! $event) {
            return;
        }

        $recipients = $event->taggedUsers->collect();
        if ($event->creator && ! $recipients->contains('id', $event->creator->id)) {
            $recipients->push($event->creator);
        }

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new EventInvitationNotification($event));
        }
    }
}
