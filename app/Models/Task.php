<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Traits\LogsActivity;

class Task extends Model
{
    /** @use HasFactory<\Database\Factories\TaskFactory> */
    use HasFactory, HasUuids, LogsActivity;

    protected $fillable = [
        'task_number',
        'title',
        'description',
        'priority',
        'progress',
        'due_date',
        'assigned_to',
        'created_by',
        'status',
    ];

    protected $casts = [
        'due_date' => 'datetime',
        'progress' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($task) {
            if (empty($task->task_number)) {
                $maxNumber = static::whereNotNull('task_number')
                    ->pluck('task_number')
                    ->reduce(function (int $carry, string $taskNumber): int {
                        if (preg_match('/TSK-(\d+)/', $taskNumber, $matches)) {
                            return max($carry, (int) $matches[1]);
                        }
                        return $carry;
                    }, 0);

                $task->task_number = 'TSK-' . str_pad((string) ($maxNumber + 1), 4, '0', STR_PAD_LEFT);
            }
        });
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
