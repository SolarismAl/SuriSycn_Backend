<?php

namespace App\Services;

use App\Models\CtoEntry;
use App\Models\CtoEntryAllocation;
use App\Models\OfficeOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CtoCalculationService
{
    private function pgBoolTrue(): string|bool
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'true' : true;
    }

    /**
     * Acquire a row-level transaction lock on the user record so PostgreSQL/SQLite
     * safely serialize concurrent balance updates without invalid FOR UPDATE on aggregates.
     */
    public function lockUser(string $userId): void
    {
        User::where('id', $userId)->lockForUpdate()->first();
    }

    /**
     * Calculate net daily work hours from HH:MM start/end times minus break minutes.
     */
    public function calculateDailyHours(?string $startTime, ?string $endTime, int $breakMinutes = 0): ?float
    {
        if (! $startTime || ! $endTime) {
            return null;
        }

        $start = Carbon::createFromFormat('H:i', substr($startTime, 0, 5));
        $end = Carbon::createFromFormat('H:i', substr($endTime, 0, 5));

        if ($end->lte($start)) {
            return null;
        }

        $netMinutes = max(0, $start->diffInMinutes($end) - max(0, $breakMinutes));

        return round($netMinutes / 60, 2);
    }

    /**
     * Deduplicate and sort YYYY-MM-DD schedule dates cleanly.
     *
     * @param  array<int, string>|null  $dates
     * @return array<int, string>
     */
    public function normalizeOtDates(?array $dates): array
    {
        if (empty($dates)) {
            return [];
        }

        $normalized = [];
        foreach ($dates as $date) {
            if (! is_string($date) || trim($date) === '') {
                continue;
            }
            $normalized[] = Carbon::parse($date)->format('Y-m-d');
        }

        $unique = array_values(array_unique($normalized));
        sort($unique);

        return array_slice($unique, 0, 120);
    }

    /**
     * Calculate accumulated CTO hours across an OT date range or explicit list of dates
     * (1.5x weekends/holidays, 1.0x weekdays).
     */
    public function calculateAccumulatedCtoHours(
        ?string $startDate,
        ?string $endDate,
        float $dailyHours,
        bool $isHoliday = false,
        ?array $otDates = null,
        ?array $holidayDates = null
    ): float {
        if ($dailyHours <= 0) {
            return 0.0;
        }

        $holidayLookup = array_flip($this->normalizeOtDates($holidayDates));
        $normalizedDates = $this->normalizeOtDates($otDates);

        if (! empty($normalizedDates)) {
            $total = 0.0;
            foreach ($normalizedDates as $dateStr) {
                $curr = Carbon::parse($dateStr)->startOfDay();
                $isSpecial = $curr->isWeekend() || $isHoliday || isset($holidayLookup[$dateStr]);
                $multiplier = $isSpecial ? 1.5 : 1.0;
                $total += $dailyHours * $multiplier;
            }

            return round($total, 2);
        }

        if (! $startDate || ! $endDate) {
            return 0.0;
        }

        $curr = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($curr->gt($end)) {
            return 0.0;
        }

        $total = 0.0;
        $days = 0;

        while ($curr->lte($end) && $days < 90) {
            $dateStr = $curr->format('Y-m-d');
            $isSpecial = $curr->isWeekend() || $isHoliday || isset($holidayLookup[$dateStr]);
            $multiplier = $isSpecial ? 1.5 : 1.0;
            $total += $dailyHours * $multiplier;
            $curr->addDay();
            $days++;
        }

        return round($total, 2);
    }

    /**
     * Compute per-order balances for a user across a collection of OfficeOrder models.
     *
     * @return array<string, array<string, float>>
     */
    public function getBalancesByOrderForUser(string $userId, Collection $orders, bool $lock = false): array
    {
        $orderIds = $orders->pluck('id')->all();
        if (empty($orderIds)) {
            return [];
        }

        if ($lock) {
            $this->lockUser($userId);
        }

        $earnedByOrder = CtoEntry::where('user_id', $userId)
            ->whereIn('office_order_id', $orderIds)
            ->where('type', 'earned')
            ->where('status', 'approved')
            ->selectRaw('office_order_id, SUM(hours) as total')
            ->groupBy('office_order_id')
            ->pluck('total', 'office_order_id');

        $pendingEarnedByOrder = CtoEntry::where('user_id', $userId)
            ->whereIn('office_order_id', $orderIds)
            ->where('type', 'earned')
            ->where('status', 'pending')
            ->selectRaw('office_order_id, SUM(hours) as total')
            ->groupBy('office_order_id')
            ->pluck('total', 'office_order_id');

        // Used hours recorded via cto_entry_allocations
        $allocUsedRows = CtoEntryAllocation::query()
            ->join('cto_entries', 'cto_entry_allocations.cto_entry_id', '=', 'cto_entries.id')
            ->where('cto_entries.user_id', $userId)
            ->where('cto_entries.type', 'used')
            ->whereIn('cto_entry_allocations.office_order_id', $orderIds)
            ->whereIn('cto_entries.status', ['approved', 'pending'])
            ->selectRaw('cto_entry_allocations.office_order_id, cto_entries.status, SUM(cto_entry_allocations.hours) as total')
            ->groupBy('cto_entry_allocations.office_order_id', 'cto_entries.status')
            ->get();

        // Legacy used hours recorded directly on cto_entries without allocation rows
        $legacyUsedRows = CtoEntry::where('user_id', $userId)
            ->where('type', 'used')
            ->whereIn('office_order_id', $orderIds)
            ->whereIn('status', ['approved', 'pending'])
            ->whereDoesntHave('allocations')
            ->selectRaw('office_order_id, status, SUM(hours) as total')
            ->groupBy('office_order_id', 'status')
            ->get();

        $approvedUsed = [];
        $pendingUsed = [];

        foreach ($allocUsedRows->concat($legacyUsedRows) as $row) {
            $oid = $row->office_order_id;
            if ($row->status === 'approved') {
                $approvedUsed[$oid] = ($approvedUsed[$oid] ?? 0.0) + (float) $row->total;
            } elseif ($row->status === 'pending') {
                $pendingUsed[$oid] = ($pendingUsed[$oid] ?? 0.0) + (float) $row->total;
            }
        }

        $result = [];
        foreach ($orderIds as $oid) {
            $earned = round((float) ($earnedByOrder[$oid] ?? 0), 2);
            $used = round((float) ($approvedUsed[$oid] ?? 0), 2);
            $pendingUsedVal = round((float) ($pendingUsed[$oid] ?? 0), 2);
            $pendingEarnedVal = round((float) ($pendingEarnedByOrder[$oid] ?? 0), 2);

            $result[$oid] = [
                'earned_hours' => $earned,
                'used_hours' => $used,
                'pending_used_hours' => $pendingUsedVal,
                'pending_earned_hours' => $pendingEarnedVal,
                'approved_balance' => round($earned - $used, 2),
                'available_hours' => max(0.0, round($earned - $used - $pendingUsedVal, 2)),
            ];
        }

        return $result;
    }

    /**
     * Validate and build per-order allocation pairs for a 'used' CTO request.
     *
     * @param  array{office_order_id?: ?string, allocations?: array<int, array{office_order_id: string, hours: float|int|string}>, auto_allocate?: bool}  $options
     * @return array<int, array{office_order_id: string, hours: float}>
     */
    public function assertAndBuildAllocations(string $userId, string $date, float $requestedHours, array $options): array
    {
        $parsedDate = Carbon::parse($date);

        $eligibleOrders = OfficeOrder::where('is_active', $this->pgBoolTrue())
            ->whereHas('users', fn ($q) => $q->where('users.id', $userId))
            ->orderBy('valid_until', 'asc')
            ->get()
            ->filter(function (OfficeOrder $order) use ($parsedDate) {
                return ! $parsedDate->lt($order->valid_from->copy()->startOfDay())
                    && ! $parsedDate->gt($order->valid_until->copy()->endOfDay());
            })
            ->values();

        $balances = $this->getBalancesByOrderForUser($userId, $eligibleOrders, true);

        // Mode 1: Explicit multi-order allocations
        if (! empty($options['allocations'])) {
            $grouped = [];
            foreach ($options['allocations'] as $item) {
                $oid = $item['office_order_id'];
                $hrs = round((float) $item['hours'], 2);
                if ($hrs <= 0) {
                    continue;
                }
                $grouped[$oid] = round(($grouped[$oid] ?? 0.0) + $hrs, 2);
            }

            $sumAllocated = round(array_sum($grouped), 2);
            if (abs($sumAllocated - round($requestedHours, 2)) > 0.01) {
                throw new \RuntimeException('Allocated Office Order hours must equal the requested Time Off hours.');
            }

            $allocations = [];
            foreach ($grouped as $oid => $hrs) {
                $order = $eligibleOrders->firstWhere('id', $oid);
                if (! $order) {
                    throw new \RuntimeException('One of the selected Office Orders is invalid, inactive, expired for the selected date, or not assigned to you.');
                }

                $available = $balances[$oid]['available_hours'] ?? 0.0;
                if ($available + 0.001 < $hrs) {
                    $label = $order->memo_number ?: $order->subject;
                    throw new \RuntimeException("Insufficient CTO balance on {$label} (available: {$available} hrs, requested: {$hrs} hrs).");
                }

                $allocations[] = [
                    'office_order_id' => $oid,
                    'hours' => $hrs,
                ];
            }

            return $allocations;
        }

        // Mode 2: Auto-allocate (FEFO: earliest valid_until first)
        if (! empty($options['auto_allocate']) || empty($options['office_order_id'])) {
            $remaining = round($requestedHours, 2);
            $allocations = [];
            $totalAvailable = 0.0;
            $totalPendingEarned = 0.0;

            foreach ($eligibleOrders as $order) {
                $bal = $balances[$order->id] ?? ['available_hours' => 0.0, 'pending_earned_hours' => 0.0];
                $available = $bal['available_hours'];
                $totalAvailable += $available;
                $totalPendingEarned += $bal['pending_earned_hours'];

                if ($available <= 0 || $remaining <= 0) {
                    continue;
                }

                $take = min($available, $remaining);
                $allocations[] = [
                    'office_order_id' => $order->id,
                    'hours' => round($take, 2),
                ];
                $remaining = round($remaining - $take, 2);
            }

            if ($remaining > 0.01) {
                $msg = "Insufficient approved CTO balance across your valid Office Orders (available: " . round($totalAvailable, 2) . " hrs, requested: {$requestedHours} hrs).";
                if ($totalPendingEarned > 0) {
                    $msg .= " You have " . round($totalPendingEarned, 2) . " hrs of pending overtime awaiting approval.";
                }
                throw new \RuntimeException($msg);
            }

            return $allocations;
        }

        // Mode 3: Single Office Order specified
        $oid = $options['office_order_id'];
        $order = OfficeOrder::find($oid);
        if (! $order || ! $order->is_active) {
            throw new \RuntimeException('Selected Office Order is invalid or inactive.');
        }
        if (! $order->users()->where('users.id', $userId)->exists()) {
            throw new \RuntimeException('You are not authorized under this Office Order.');
        }
        if (
            $parsedDate->lt($order->valid_from->copy()->startOfDay()) ||
            $parsedDate->gt($order->valid_until->copy()->endOfDay())
        ) {
            throw new \RuntimeException('The date selected does not fall within the valid period of the Office Order.');
        }

        $available = $balances[$oid]['available_hours'] ?? 0.0;
        if ($available + 0.001 < $requestedHours) {
            $pendingEarned = $balances[$oid]['pending_earned_hours'] ?? 0.0;
            $msg = "Insufficient CTO balance for the selected Office Order (available: {$available} hrs, requested: {$requestedHours} hrs).";
            if ($pendingEarned > 0) {
                $msg .= " This order also has {$pendingEarned} hrs of pending overtime awaiting approval.";
            }
            throw new \RuntimeException($msg);
        }

        return [
            [
                'office_order_id' => $oid,
                'hours' => round($requestedHours, 2),
            ],
        ];
    }

    /**
     * Assert all allocations (or legacy single order) for a pending 'used' entry still have approved balance.
     */
    public function assertApprovedBalanceForEntry(CtoEntry $entry): void
    {
        if ($entry->type !== 'used' || $entry->status === 'approved') {
            return;
        }

        $entry->loadMissing('allocations');
        $requiredByOrder = [];

        if ($entry->allocations->isNotEmpty()) {
            foreach ($entry->allocations as $alloc) {
                $requiredByOrder[$alloc->office_order_id] = ($requiredByOrder[$alloc->office_order_id] ?? 0.0) + (float) $alloc->hours;
            }
        } elseif ($entry->office_order_id) {
            $requiredByOrder[$entry->office_order_id] = (float) $entry->hours;
        } else {
            // Fallback global balance check if an entry had neither allocations nor office_order_id
            $this->lockUser($entry->user_id);

            $earned = (float) CtoEntry::where('user_id', $entry->user_id)
                ->where('type', 'earned')
                ->where('status', 'approved')
                ->sum('hours');
            $used = (float) CtoEntry::where('user_id', $entry->user_id)
                ->where('type', 'used')
                ->where('status', 'approved')
                ->sum('hours');

            if (($earned - $used) + 0.001 < (float) $entry->hours) {
                throw new \RuntimeException('User does not have enough approved CTO balance to approve this request.');
            }
            return;
        }

        $orders = OfficeOrder::whereIn('id', array_keys($requiredByOrder))->get();
        $balances = $this->getBalancesByOrderForUser($entry->user_id, $orders, true);

        foreach ($requiredByOrder as $oid => $needed) {
            $approvedBalance = $balances[$oid]['approved_balance'] ?? 0.0;
            if ($approvedBalance + 0.001 < $needed) {
                $order = $orders->firstWhere('id', $oid);
                $label = $order?->memo_number ?: ($order?->subject ?? 'Office Order');
                throw new \RuntimeException("Insufficient approved CTO balance on {$label} to approve this request.");
            }
        }
    }
}
