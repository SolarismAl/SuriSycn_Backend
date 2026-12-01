<?php

namespace App\Jobs;

use App\Models\Task;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class TaskDueDateWarningJob implements ShouldQueue
{
    use Queueable;

    protected string $taskId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $taskId)
    {
        $this->taskId = $taskId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $task = Task::with(['assignee', 'creator'])->find($this->taskId);
        if ($task && $task->assignee && $task->status !== 'completed') {
            $task->assignee->notify(new TaskAssignedNotification($task));
        }
    }
}
