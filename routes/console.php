<?php

use App\Jobs\EventReminderJob;
use App\Jobs\TaskDueDateWarningJob;
use App\Models\Event;
use App\Models\Task;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    $upcomingEvents = Event::whereBetween('start_date', [now()->addMinutes(55), now()->addMinutes(65)])->get();
    foreach ($upcomingEvents as $event) {
        EventReminderJob::dispatch($event->id);
    }
})->everyTenMinutes()->name('dispatch-event-reminders');

Schedule::call(function () {
    $dueTasks = Task::whereNotNull('assigned_to')
        ->where('status', '!=', 'completed')
        ->whereBetween('due_date', [now(), now()->addDay()])
        ->get();

    foreach ($dueTasks as $task) {
        TaskDueDateWarningJob::dispatch($task->id);
    }
})->dailyAt('08:00')->name('dispatch-task-due-warnings');
