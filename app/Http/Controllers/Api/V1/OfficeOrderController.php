<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\OfficeOrder;
use App\Services\CtoCalculationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
            $requestedUserId = (string) $request->query('user_id');
            if (! Str::isUuid($requestedUserId)) {
                return $this->errorResponse('Invalid user_id format.', 422);
            }
            $targetUserId = $requestedUserId;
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
        $otDates = $this->ctoService->normalizeOtDates($data['ot_dates'] ?? null);
        $otHolidayDates = $this->ctoService->normalizeOtDates($data['ot_holiday_dates'] ?? null);
        $otStartTime = $data['ot_start_time'] ?? null;
        $otEndTime = $data['ot_end_time'] ?? null;

        if ((empty($otDates) && (! $otStartDate || ! $otEndDate)) || ! $otStartTime || ! $otEndTime) {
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
            $otStartDate ? (string) $otStartDate : null,
            $otEndDate ? (string) $otEndDate : null,
            $dailyHours,
            (bool) ($data['is_holiday'] ?? false),
            ! empty($otDates) ? $otDates : null,
            ! empty($otHolidayDates) ? $otHolidayDates : null
        );
    }

    private function normalizeOtSchedulePayload(array $schedule): array
    {
        $mode = $schedule['ot_schedule_mode'] ?? 'consecutive';
        $holidayDates = $this->ctoService->normalizeOtDates($schedule['ot_holiday_dates'] ?? null);
        $schedule['ot_holiday_dates'] = ! empty($holidayDates) ? $holidayDates : null;
        $schedule['ot_schedule_mode'] = $mode;

        if ($mode !== 'consecutive') {
            $otDates = $this->ctoService->normalizeOtDates($schedule['ot_dates'] ?? null);
            if (empty($otDates)) {
                throw ValidationException::withMessages([
                    'ot_dates' => ['Please select at least one overtime date for this schedule mode.'],
                ]);
            }
            $schedule['ot_dates'] = $otDates;
            $schedule['ot_start_date'] = $otDates[0];
            $schedule['ot_end_date'] = $otDates[count($otDates) - 1];
        } else {
            $schedule['ot_dates'] = null;
            if (! empty($schedule['ot_start_date']) && empty($schedule['ot_end_date'])) {
                $schedule['ot_end_date'] = $schedule['ot_start_date'];
            }
        }

        return $schedule;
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
            'ot_schedule_mode' => 'nullable|string|in:consecutive,custom_dates,weekly_pattern',
            'ot_dates' => 'nullable|array|max:120',
            'ot_dates.*' => 'date_format:Y-m-d',
            'ot_start_time' => 'nullable|date_format:H:i',
            'ot_end_time' => 'nullable|date_format:H:i|after:ot_start_time',
            'break_minutes' => 'nullable|integer|min:0|max:240',
            'is_holiday' => 'nullable|boolean',
            'ot_holiday_dates' => 'nullable|array|max:120',
            'ot_holiday_dates.*' => 'date_format:Y-m-d',
            'is_active' => 'boolean',
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $normalized = $this->normalizeOtSchedulePayload($validated);
        $estimatedHours = $this->resolveEstimatedHours($normalized);

        $order = DB::transaction(function () use ($normalized, $estimatedHours, $request) {
            $order = OfficeOrder::create([
                'memo_number' => $normalized['memo_number'] ?? null,
                'subject' => $normalized['subject'],
                'description' => $normalized['description'] ?? null,
                'date_issued' => $normalized['date_issued'],
                'valid_from' => $normalized['valid_from'],
                'valid_until' => $normalized['valid_until'],
                'ot_start_date' => $normalized['ot_start_date'] ?? null,
                'ot_end_date' => $normalized['ot_end_date'] ?? null,
                'ot_schedule_mode' => $normalized['ot_schedule_mode'],
                'ot_dates' => $normalized['ot_dates'],
                'ot_start_time' => $normalized['ot_start_time'] ?? null,
                'ot_end_time' => $normalized['ot_end_time'] ?? null,
                'break_minutes' => (int) ($normalized['break_minutes'] ?? 0),
                'is_holiday' => (bool) ($normalized['is_holiday'] ?? false),
                'ot_holiday_dates' => $normalized['ot_holiday_dates'],
                'estimated_cto_hours' => $estimatedHours,
                'is_active' => $normalized['is_active'] ?? true,
                'created_by' => $request->user()->id,
            ]);

            $order->users()->sync($normalized['user_ids']);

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
            'ot_schedule_mode' => 'nullable|string|in:consecutive,custom_dates,weekly_pattern',
            'ot_dates' => 'nullable|array|max:120',
            'ot_dates.*' => 'date_format:Y-m-d',
            'ot_start_time' => 'nullable|date_format:H:i',
            'ot_end_time' => 'nullable|date_format:H:i',
            'break_minutes' => 'nullable|integer|min:0|max:240',
            'is_holiday' => 'nullable|boolean',
            'ot_holiday_dates' => 'nullable|array|max:120',
            'ot_holiday_dates.*' => 'date_format:Y-m-d',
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
            'ot_schedule_mode' => array_key_exists('ot_schedule_mode', $validated) ? ($validated['ot_schedule_mode'] ?? 'consecutive') : ($order->ot_schedule_mode ?? 'consecutive'),
            'ot_dates' => array_key_exists('ot_dates', $validated) ? $validated['ot_dates'] : $order->ot_dates,
            'ot_start_time' => array_key_exists('ot_start_time', $validated) ? $validated['ot_start_time'] : $order->ot_start_time,
            'ot_end_time' => array_key_exists('ot_end_time', $validated) ? $validated['ot_end_time'] : $order->ot_end_time,
            'break_minutes' => $validated['break_minutes'] ?? $order->break_minutes,
            'is_holiday' => array_key_exists('is_holiday', $validated) ? (bool) $validated['is_holiday'] : (bool) $order->is_holiday,
            'ot_holiday_dates' => array_key_exists('ot_holiday_dates', $validated) ? $validated['ot_holiday_dates'] : $order->ot_holiday_dates,
        ];

        $normalizedSchedule = $this->normalizeOtSchedulePayload($mergedSchedule);

        if ($normalizedSchedule['ot_start_date'] && $normalizedSchedule['ot_end_date']) {
            if (Carbon::parse($normalizedSchedule['ot_end_date'])->lt(Carbon::parse($normalizedSchedule['ot_start_date']))) {
                return $this->errorResponse('The OT end date must be after or equal to the OT start date.', 422);
            }
        }
        if ($normalizedSchedule['ot_start_time'] && $normalizedSchedule['ot_end_time']) {
            if ($this->ctoService->calculateDailyHours($normalizedSchedule['ot_start_time'], $normalizedSchedule['ot_end_time'], 0) === null) {
                return $this->errorResponse('The OT end time must be after the OT start time.', 422);
            }
        }

        $validated['ot_schedule_mode'] = $normalizedSchedule['ot_schedule_mode'];
        $validated['ot_dates'] = $normalizedSchedule['ot_dates'];
        $validated['ot_start_date'] = $normalizedSchedule['ot_start_date'];
        $validated['ot_end_date'] = $normalizedSchedule['ot_end_date'];
        $validated['ot_holiday_dates'] = $normalizedSchedule['ot_holiday_dates'];
        $validated['estimated_cto_hours'] = $this->resolveEstimatedHours($normalizedSchedule);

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
