<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreCtoRequest;
use App\Http\Requests\UpdateCtoStatusRequest;
use App\Models\CtoEntry;
use App\Models\CtoEntryAllocation;
use App\Models\OfficeOrder;
use App\Models\User;
use App\Services\CtoCalculationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CtoController extends BaseApiController
{
    public function __construct(protected CtoCalculationService $ctoService)
    {
    }

    private function pgBoolTrue(): string|bool
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'true' : true;
    }

    public function index(Request $request)
    {
        $query = CtoEntry::with(['user', 'approver', 'officeOrder', 'allocations.officeOrder'])
            ->orderBy('created_at', 'desc');

        if ($request->user()->isAdmin() || $request->user()->isManager()) {
            $userId = $request->query('user_id');
            if ($userId && $userId !== 'all') {
                if (! Str::isUuid((string) $userId)) {
                    return $this->errorResponse('Invalid user_id format.', 422);
                }
                $query->where('user_id', $userId);
            }
        } else {
            $query->where('user_id', $request->user()->id);
        }

        $entries = $query->get();
        return $this->successResponse($entries, 'CTO entries retrieved successfully');
    }

    public function balance(Request $request)
    {
        if ($request->user()->isAdmin() || $request->user()->isManager()) {
            $targetUserId = $request->query('user_id');
            if (! $targetUserId || $targetUserId === 'all') {
                $targetUserId = null;
            } elseif (! Str::isUuid((string) $targetUserId)) {
                return $this->errorResponse('Invalid user_id format.', 422);
            }
        } else {
            $targetUserId = $request->user()->id;
        }

        $query = CtoEntry::query();
        if ($targetUserId) {
            $query->where('user_id', $targetUserId);
        }

        $earned = (float) (clone $query)->where('type', 'earned')->where('status', 'approved')->sum('hours');
        $used = (float) (clone $query)->where('type', 'used')->where('status', 'approved')->sum('hours');
        $pending_earned = (float) (clone $query)->where('type', 'earned')->where('status', 'pending')->sum('hours');
        $pending_used = (float) (clone $query)->where('type', 'used')->where('status', 'pending')->sum('hours');

        $byOrder = [];
        if ($targetUserId) {
            $orders = OfficeOrder::where('is_active', $this->pgBoolTrue())
                ->whereHas('users', fn ($q) => $q->where('users.id', $targetUserId))
                ->orderBy('valid_until', 'asc')
                ->get();

            $orderBalances = $this->ctoService->getBalancesByOrderForUser($targetUserId, $orders);
            foreach ($orders as $order) {
                $bal = $orderBalances[$order->id] ?? [];
                $byOrder[] = [
                    'office_order_id' => $order->id,
                    'memo_number' => $order->memo_number,
                    'subject' => $order->subject,
                    'valid_from' => $order->valid_from?->format('Y-m-d'),
                    'valid_until' => $order->valid_until?->format('Y-m-d'),
                    'estimated_cto_hours' => $order->estimated_cto_hours !== null ? (float) $order->estimated_cto_hours : null,
                    ...$bal,
                ];
            }
        }

        return $this->successResponse([
            'total_earned' => $earned,
            'total_used' => $used,
            'available_balance' => $earned - $used,
            'pending_earned' => $pending_earned,
            'pending_used' => $pending_used,
            'by_order' => $byOrder,
        ], 'CTO balance retrieved successfully');
    }

    public function overview(Request $request)
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isManager()) {
            return $this->errorResponse('Unauthorized', 403);
        }

        $earnedData = CtoEntry::where('type', 'earned')
            ->where('status', 'approved')
            ->selectRaw('user_id, SUM(hours) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $usedData = CtoEntry::where('type', 'used')
            ->where('status', 'approved')
            ->selectRaw('user_id, SUM(hours) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $users = User::orderBy('first_name')->get();
        $overview = [];

        foreach ($users as $u) {
            $e = (float) ($earnedData[$u->id] ?? 0);
            $us = (float) ($usedData[$u->id] ?? 0);
            $overview[] = [
                'id' => $u->id,
                'name' => $u->first_name . ' ' . $u->last_name,
                'available_balance' => $e - $us,
            ];
        }

        return $this->successResponse($overview, 'Company CTO overview retrieved');
    }

    public function store(StoreCtoRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        if ($data['type'] === 'earned') {
            $officeOrder = OfficeOrder::find($data['office_order_id']);

            if (! $officeOrder || ! $officeOrder->is_active) {
                return $this->errorResponse('Selected Office Order is invalid or inactive', 400);
            }

            if (! $officeOrder->users()->where('users.id', $user->id)->exists()) {
                return $this->errorResponse('You are not authorized under this Office Order', 403);
            }

            $date = Carbon::parse($data['date']);
            $dateStr = $date->format('Y-m-d');

            // Enforce explicit OT dates when present; else OT date range; else valid_from..valid_until
            if (is_array($officeOrder->ot_dates) && count($officeOrder->ot_dates) > 0) {
                if (! in_array($dateStr, $officeOrder->ot_dates, true)) {
                    return $this->errorResponse('The overtime date is not included in the authorized Office Order OT schedule.', 400);
                }
            } elseif ($officeOrder->ot_start_date && $officeOrder->ot_end_date) {
                if (
                    $date->lt($officeOrder->ot_start_date->copy()->startOfDay()) ||
                    $date->gt($officeOrder->ot_end_date->copy()->endOfDay())
                ) {
                    return $this->errorResponse('The overtime date must fall within the Office Order OT schedule.', 400);
                }
            } elseif (
                $date->lt($officeOrder->valid_from->copy()->startOfDay()) ||
                $date->gt($officeOrder->valid_until->copy()->endOfDay())
            ) {
                return $this->errorResponse('The date selected does not fall within the valid period of the Office Order', 400);
            }

            try {
                $entry = DB::transaction(function () use ($user, $data, $officeOrder) {
                    $this->ctoService->lockUser($user->id);

                    if ($officeOrder->estimated_cto_hours !== null) {
                        $existingLogged = (float) CtoEntry::where('user_id', $user->id)
                            ->where('office_order_id', $officeOrder->id)
                            ->where('type', 'earned')
                            ->whereIn('status', ['approved', 'pending'])
                            ->sum('hours');

                        if (($existingLogged + (float) $data['hours']) > ((float) $officeOrder->estimated_cto_hours + 0.01)) {
                            $remainingCap = max(0.0, round((float) $officeOrder->estimated_cto_hours - $existingLogged, 2));
                            throw new \RuntimeException("Overtime hours exceed the authorized Office Order limit ({$officeOrder->estimated_cto_hours} hrs total; {$remainingCap} hrs remaining).");
                        }
                    }

                    $entry = new CtoEntry([
                        'office_order_id' => $officeOrder->id,
                        'type' => 'earned',
                        'date' => $data['date'],
                        'hours' => $data['hours'],
                        'reason' => $data['reason'],
                    ]);
                    $entry->user_id = $user->id;
                    $entry->status = 'pending';
                    $entry->save();

                    return $entry->load(['officeOrder']);
                });

                return $this->successResponse($entry, 'CTO overtime log submitted successfully', 201);
            } catch (\RuntimeException $e) {
                return $this->errorResponse($e->getMessage(), 422);
            }
        }

        // type === 'used' (supports single order, explicit multi-order allocations, or FEFO auto_allocate)
        try {
            $entry = DB::transaction(function () use ($user, $data) {
                $allocations = $this->ctoService->assertAndBuildAllocations(
                    $user->id,
                    $data['date'],
                    (float) $data['hours'],
                    [
                        'office_order_id' => $data['office_order_id'] ?? null,
                        'allocations' => $data['allocations'] ?? null,
                        'auto_allocate' => (bool) ($data['auto_allocate'] ?? false),
                    ]
                );

                $primaryOrderId = count($allocations) === 1 ? $allocations[0]['office_order_id'] : null;

                $entry = new CtoEntry([
                    'office_order_id' => $primaryOrderId,
                    'type' => 'used',
                    'date' => $data['date'],
                    'hours' => $data['hours'],
                    'reason' => $data['reason'],
                ]);
                $entry->user_id = $user->id;
                $entry->status = 'pending';
                $entry->save();

                foreach ($allocations as $alloc) {
                    CtoEntryAllocation::create([
                        'cto_entry_id' => $entry->id,
                        'office_order_id' => $alloc['office_order_id'],
                        'hours' => $alloc['hours'],
                    ]);
                }

                return $entry->load(['officeOrder', 'allocations.officeOrder']);
            });

            return $this->successResponse($entry, 'CTO request submitted successfully', 201);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function updateStatus(UpdateCtoStatusRequest $request, string $id)
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isManager()) {
            return $this->errorResponse('Unauthorized', 403);
        }

        $data = $request->validated();

        try {
            $entry = DB::transaction(function () use ($id, $data, $request) {
                $entry = CtoEntry::with('allocations')->where('id', $id)->lockForUpdate()->firstOrFail();

                if ($data['status'] === 'approved' && $entry->type === 'used' && $entry->status !== 'approved') {
                    $this->ctoService->assertApprovedBalanceForEntry($entry);
                }

                $entry->status = $data['status'];
                if (array_key_exists('notes', $data) && $data['notes'] !== null) {
                    $entry->notes = $data['notes'];
                }
                $entry->approved_by = $request->user()->id;
                $entry->save();

                return $entry->load(['officeOrder', 'allocations.officeOrder']);
            });

            return $this->successResponse($entry, 'CTO request status updated successfully');
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function bulkUpdateStatus(Request $request)
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isManager()) {
            return $this->errorResponse('Unauthorized', 403);
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'exists:cto_entries,id',
            'status' => 'required|in:approved,rejected',
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            DB::transaction(function () use ($validated, $request) {
                $entries = CtoEntry::with('allocations')
                    ->whereIn('id', $validated['ids'])
                    ->orderBy('created_at')
                    ->lockForUpdate()
                    ->get();

                if ($validated['status'] === 'approved') {
                    $runningOrderBalances = [];
                    foreach ($entries as $entry) {
                        if ($entry->type !== 'used' || $entry->status === 'approved') {
                            continue;
                        }

                        if ($entry->allocations->isNotEmpty()) {
                            $orderIds = $entry->allocations->pluck('office_order_id')->unique()->all();
                            $orders = OfficeOrder::whereIn('id', $orderIds)->get();
                            $freshBalances = $this->ctoService->getBalancesByOrderForUser($entry->user_id, $orders, true);

                            foreach ($entry->allocations as $alloc) {
                                $key = $entry->user_id . ':' . $alloc->office_order_id;
                                if (! isset($runningOrderBalances[$key])) {
                                    $runningOrderBalances[$key] = $freshBalances[$alloc->office_order_id]['approved_balance'] ?? 0.0;
                                }
                                if ($runningOrderBalances[$key] + 0.001 < (float) $alloc->hours) {
                                    throw new \RuntimeException('One or more users have insufficient approved CTO balance for bulk approval.');
                                }
                                $runningOrderBalances[$key] -= (float) $alloc->hours;
                            }
                        } else {
                            $this->ctoService->assertApprovedBalanceForEntry($entry);
                        }
                    }
                }

                foreach ($entries as $entry) {
                    $entry->status = $validated['status'];
                    if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
                        $entry->notes = $validated['notes'];
                    }
                    $entry->approved_by = $request->user()->id;
                    $entry->save();
                }
            });

            return $this->successResponse(null, 'CTO requests updated successfully');
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }
}
