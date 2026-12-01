<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CtoEntryAllocation extends Model
{
    use HasUuids;

    protected $fillable = [
        'cto_entry_id',
        'office_order_id',
        'hours',
    ];

    protected $casts = [
        'hours' => 'decimal:2',
    ];

    public function ctoEntry()
    {
        return $this->belongsTo(CtoEntry::class);
    }

    public function officeOrder()
    {
        return $this->belongsTo(OfficeOrder::class);
    }
}
