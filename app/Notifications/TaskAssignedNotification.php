<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskAssignedNotification extends Notification implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use Queueable;

    protected $task;

    public function __construct($task)
    {
        $this->task = $task;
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
        $dueDate = $this->task->due_date ? $this->task->due_date->format('M d, Y h:i A') : 'No due date';
        $creator = $this->task->creator;
        $senderName = $creator ? trim($creator->first_name . ' ' . $creator->last_name) : 'SuriSync System';
        $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', config('app.url'))), '/');

        return (new MailMessage)
                    ->subject('Task Assigned: ' . $this->task->title)
                    ->greeting('Hello ' . ($notifiable->first_name ?? 'Colleague') . ',')
                    ->line('You have been assigned a new task.')
                    ->line('**Title:** ' . $this->task->title)
                    ->line('**Description:** ' . ($this->task->description ?? 'No description provided'))
                    ->line('**Due Date:** ' . $dueDate)
                    ->line('**Priority:** ' . ucfirst((string) $this->task->priority))
                    ->action('View Task', $frontendUrl . '/dashboard/tasks')
                    ->line('Sender: ' . $senderName)
                    ->salutation("Best regards,\nSuriSync Workspace Operations");
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'task_id' => $this->task->id,
            'title' => $this->task->title,
            'message' => 'You were assigned a task: ' . $this->task->title,
        ];
    }
}
