<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OfficeOrder extends Model
{
    use HasFactory, HasUuids, LogsActivity;

    protected $fillable = [
        'memo_number',
        'subject',
        'description',
        'date_issued',
        'valid_from',
        'valid_until',
        'ot_start_date',
        'ot_end_date',
        'ot_schedule_mode',
        'ot_dates',
        'ot_start_time',
        'ot_end_time',
        'break_minutes',
        'is_holiday',
        'ot_holiday_dates',
        'estimated_cto_hours',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'date_issued' => 'date',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'ot_start_date' => 'date',
        'ot_end_date' => 'date',
        'ot_dates' => 'array',
        'break_minutes' => 'integer',
        'is_holiday' => \App\Casts\PgBooleanCast::class,
        'ot_holiday_dates' => 'array',
        'estimated_cto_hours' => 'decimal:2',
        'is_active' => \App\Casts\PgBooleanCast::class,
    ];

    public function users()
    {
        return $this->belongsToMany(User::class, 'office_order_user');
    }

    public function ctoEntries()
    {
        return $this->hasMany(CtoEntry::class);
    }

    public function allocations()
    {
        return $this->hasMany(CtoEntryAllocation::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
