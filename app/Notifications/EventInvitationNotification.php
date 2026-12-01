<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

class EventInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    protected $event;

    /**
     * Create a new notification instance.
     */
    public function __construct($event)
    {
        $this->event = $event;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database', 'broadcast'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $startDateStr = $this->event->start_date->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $endDateStr = $this->event->end_date->copy()->setTimezone('UTC')->format('Ymd\THis\Z');

        $gcalLink = 'https://calendar.google.com/calendar/render?action=TEMPLATE' .
            '&text=' . urlencode((string) ($this->event->title ?? '')) .
            '&dates=' . $startDateStr . '/' . $endDateStr .
            '&details=' . urlencode((string) ($this->event->description ?? ''));

        $creator = $this->event->creator;
        $coordinatorName = $creator ? trim($creator->first_name . ' ' . $creator->last_name) : 'SuriSync Administrator';

        return (new MailMessage)
            ->subject(($this->event->is_meeting ? 'MEETING' : 'EVENT') . ' INVITATION: ' . ($this->event->title ?? ''))
            ->line('**' . ($this->event->is_meeting ? 'MEETING' : 'EVENT') . ' INVITATION**')
            ->line('Dear ' . ($notifiable->first_name ?? 'Colleague') . ',')
            ->line('You are formally invited to attend the following ' . ($this->event->is_meeting ? 'meeting' : 'event') . ' organized by the City Information Technology Office.')
            ->line('**' . ($this->event->is_meeting ? 'Meeting' : 'Event') . ':** ' . ($this->event->title ?? ''))
            ->line(new HtmlString('**Description:**<br>' . nl2br(e((string) ($this->event->description ?? 'No description provided.')))))
            ->line('**Schedule:** ' . $this->event->formatted_schedule)
            ->line('**Coordinator:** ' . $coordinatorName)
            ->action('Add to Calendar', $gcalLink)
            ->line('Your attendance is highly requested.')
            ->salutation("Best regards,\nSuriSync Workspace Operations")
            ->attachData($this->buildIcsContent(), 'invite.ics', [
                'mime' => 'text/calendar; charset=UTF-8; method=REQUEST',
            ]);
    }

    protected function buildIcsContent(): string
    {
        return "BEGIN:VCALENDAR\r\n" .
            "VERSION:2.0\r\n" .
            "PRODID:-//SuriSync//EN\r\n" .
            "METHOD:REQUEST\r\n" .
            "BEGIN:VEVENT\r\n" .
            "UID:event-{$this->event->id}@surisync.gov\r\n" .
            "DTSTAMP:" . gmdate('Ymd\THis\Z') . "\r\n" .
            "DTSTART:" . $this->event->start_date->copy()->setTimezone('UTC')->format('Ymd\THis\Z') . "\r\n" .
            "DTEND:" . $this->event->end_date->copy()->setTimezone('UTC')->format('Ymd\THis\Z') . "\r\n" .
            "SUMMARY:" . $this->escapeIcsText((string) ($this->event->title ?? '')) . "\r\n" .
            "DESCRIPTION:" . $this->escapeIcsText((string) ($this->event->description ?? '')) . "\r\n" .
            "END:VEVENT\r\n" .
            "END:VCALENDAR";
    }

    private function escapeIcsText(string $text): string
    {
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(["\r\n", "\r", "\n"], '\\n', $text);

        return str_replace([',', ';'], ['\\,', '\\;'], $text);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event_id' => $this->event->id,
            'title' => $this->event->title,
            'message' => 'You have been invited to ' . $this->event->title,
        ];
    }
}
