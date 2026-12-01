<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\OfficeOrder;
use App\Services\CtoCalculationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OfficeOrderController extends BaseApiController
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
        $user = $request->user();
        $query = OfficeOrder::with('users:id,first_name,last_name,role')->orderBy('date_issued', 'desc');

        if (! $user->isAdmin() && ! $user->isManager()) {
            $query->where('is_active', $this->pgBoolTrue())
                ->whereHas('users', function ($q) use ($user) {
                    $q->where('office_order_user.user_id', $user->id);
                });
        }

        $orders = $query->get();

        // Attach balance breakdown for the requesting user (or a filtered user_id for admins/managers)
        $targetUserId = $user->id;
        if (($user->isAdmin() || $user->isManager()) && $request->filled('user_id') && $request->query('user_id') !== 'all') {
            $targetUserId = (string) $request->query('user_id');
        }

        $balances = $this->ctoService->getBalancesByOrderForUser($targetUserId, $orders);

        $enriched = $orders->map(function (OfficeOrder $order) use ($balances) {
            $data = $order->toArray();
            $data['user_balance'] = $balances[$order->id] ?? [
                'earned_hours' => 0.0,
                'used_hours' => 0.0,
                'pending_used_hours' => 0.0,
                'pending_earned_hours' => 0.0,
                'approved_balance' => 0.0,
                'available_hours' => 0.0,
            ];
            return $data;
        });

        return $this->successResponse($enriched, 'Office orders retrieved successfully');
    }

    public function show(Request $request, string $id)
    {
        $order = OfficeOrder::with('users:id,first_name,last_name,role')->findOrFail($id);
        $user = $request->user();

        if (! $user->isAdmin() && ! $user->isManager()) {
            $isAssigned = $order->is_active && $order->users->contains('id', $user->id);
            if (! $isAssigned) {
                return $this->errorResponse('Unauthorized', 403);
            }
        }

        $balances = $this->ctoService->getBalancesByOrderForUser($user->id, collect([$order]));
        $data = $order->toArray();
        $data['user_balance'] = $balances[$order->id] ?? null;

        return $this->successResponse($data, 'Office order retrieved successfully');
    }

    private function resolveEstimatedHours(array $data): ?float
    {
        $otStartDate = $data['ot_start_date'] ?? null;
        $otEndDate = $data['ot_end_date'] ?? $otStartDate;
        $otStartTime = $data['ot_start_time'] ?? null;
        $otEndTime = $data['ot_end_time'] ?? null;

        if (! $otStartDate || ! $otEndDate || ! $otStartTime || ! $otEndTime) {
            return null;
        }

        $dailyHours = $this->ctoService->calculateDailyHours(
            $otStartTime,
            $otEndTime,
            (int) ($data['break_minutes'] ?? 0)
        );

        if ($dailyHours === null || $dailyHours <= 0) {
            return null;
        }

        return $this->ctoService->calculateAccumulatedCtoHours(
            (string) $otStartDate,
            (string) $otEndDate,
            $dailyHours,
            (bool) ($data['is_holiday'] ?? false)
        );
    }

    public function store(Request $request)
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isManager()) {
            return $this->errorResponse('Unauthorized', 403);
        }

        $validated = $request->validate([
            'memo_number' => 'nullable|string|max:255',
            'subject' => 'required|string',
            'description' => 'nullable|string',
            'date_issued' => 'required|date',
            'valid_from' => 'required|date',
            'valid_until' => 'required|date|after_or_equal:valid_from',
            'ot_start_date' => 'nullable|date',
            'ot_end_date' => 'nullable|date|after_or_equal:ot_start_date',
            'ot_start_time' => 'nullable|date_format:H:i',
            'ot_end_time' => 'nullable|date_format:H:i|after:ot_start_time',
            'break_minutes' => 'nullable|integer|min:0|max:240',
            'is_holiday' => 'nullable|boolean',
            'is_active' => 'boolean',
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        if (! empty($validated['ot_start_date']) && empty($validated['ot_end_date'])) {
            $validated['ot_end_date'] = $validated['ot_start_date'];
        }

        $estimatedHours = $this->resolveEstimatedHours($validated);

        $order = DB::transaction(function () use ($validated, $estimatedHours, $request) {
            $order = OfficeOrder::create([
                'memo_number' => $validated['memo_number'] ?? null,
                'subject' => $validated['subject'],
                'description' => $validated['description'] ?? null,
                'date_issued' => $validated['date_issued'],
                'valid_from' => $validated['valid_from'],
                'valid_until' => $validated['valid_until'],
                'ot_start_date' => $validated['ot_start_date'] ?? null,
                'ot_end_date' => $validated['ot_end_date'] ?? null,
                'ot_start_time' => $validated['ot_start_time'] ?? null,
                'ot_end_time' => $validated['ot_end_time'] ?? null,
                'break_minutes' => (int) ($validated['break_minutes'] ?? 0),
                'is_holiday' => (bool) ($validated['is_holiday'] ?? false),
                'estimated_cto_hours' => $estimatedHours,
                'is_active' => $validated['is_active'] ?? true,
                'created_by' => $request->user()->id,
            ]);

            $order->users()->sync($validated['user_ids']);

            return $order;
        });

        return $this->successResponse($order->load('users:id,first_name,last_name,role'), 'Office order created successfully', 201);
    }

    public function update(Request $request, string $id)
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isManager()) {
            return $this->errorResponse('Unauthorized', 403);
        }

        $order = OfficeOrder::findOrFail($id);

        $validated = $request->validate([
            'memo_number' => 'nullable|string|max:255',
            'subject' => 'sometimes|string',
            'description' => 'nullable|string',
            'date_issued' => 'sometimes|date',
            'valid_from' => 'sometimes|date',
            'valid_until' => 'sometimes|date',
            'ot_start_date' => 'nullable|date',
            'ot_end_date' => 'nullable|date',
            'ot_start_time' => 'nullable|date_format:H:i',
            'ot_end_time' => 'nullable|date_format:H:i',
            'break_minutes' => 'nullable|integer|min:0|max:240',
            'is_holiday' => 'nullable|boolean',
            'is_active' => 'boolean',
            'user_ids' => 'sometimes|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $effectiveFrom = Carbon::parse($validated['valid_from'] ?? $order->valid_from);
        $effectiveUntil = Carbon::parse($validated['valid_until'] ?? $order->valid_until);
        if ($effectiveUntil->lt($effectiveFrom)) {
            return $this->errorResponse('The valid until date must be after or equal to the valid from date.', 422);
        }

        $mergedSchedule = [
            'ot_start_date' => array_key_exists('ot_start_date', $validated) ? $validated['ot_start_date'] : $order->ot_start_date?->format('Y-m-d'),
            'ot_end_date' => array_key_exists('ot_end_date', $validated) ? $validated['ot_end_date'] : $order->ot_end_date?->format('Y-m-d'),
            'ot_start_time' => array_key_exists('ot_start_time', $validated) ? $validated['ot_start_time'] : $order->ot_start_time,
            'ot_end_time' => array_key_exists('ot_end_time', $validated) ? $validated['ot_end_time'] : $order->ot_end_time,
            'break_minutes' => $validated['break_minutes'] ?? $order->break_minutes,
            'is_holiday' => array_key_exists('is_holiday', $validated) ? (bool) $validated['is_holiday'] : (bool) $order->is_holiday,
        ];

        if ($mergedSchedule['ot_start_date'] && $mergedSchedule['ot_end_date']) {
            if (Carbon::parse($mergedSchedule['ot_end_date'])->lt(Carbon::parse($mergedSchedule['ot_start_date']))) {
                return $this->errorResponse('The OT end date must be after or equal to the OT start date.', 422);
            }
        }
        if ($mergedSchedule['ot_start_time'] && $mergedSchedule['ot_end_time']) {
            if ($this->ctoService->calculateDailyHours($mergedSchedule['ot_start_time'], $mergedSchedule['ot_end_time'], 0) === null) {
                return $this->errorResponse('The OT end time must be after the OT start time.', 422);
            }
        }

        $validated['estimated_cto_hours'] = $this->resolveEstimatedHours($mergedSchedule);

        $userIds = $validated['user_ids'] ?? null;
        unset($validated['user_ids']);

        DB::transaction(function () use ($order, $validated, $userIds) {
            if (! empty($validated)) {
                $order->update($validated);
            }

            if ($userIds !== null) {
                $order->users()->sync($userIds);
            }
        });

        return $this->successResponse($order->fresh('users:id,first_name,last_name,role'), 'Office order updated successfully');
    }

    public function destroy(Request $request, string $id)
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isManager()) {
            return $this->errorResponse('Unauthorized', 403);
        }

        $order = OfficeOrder::findOrFail($id);
        $order->delete();

        return $this->successResponse(null, 'Office order deleted successfully');
    }
}
