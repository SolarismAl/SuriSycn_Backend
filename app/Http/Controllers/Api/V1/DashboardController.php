<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Announcement;
use App\Models\Reservation;
use App\Models\Task;
use App\Models\User;
use App\Http\Resources\AnnouncementResource;
use App\Http\Resources\ReservationResource;
use App\Http\Resources\TaskResource;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends BaseApiController
{
    public function index(Request $request)
    {
        $user = $request->user();
        $isPrivileged = $user->isAdmin() || $user->isManager() || $user->isStaff();
        $today = Carbon::today();

        // --- Stats ---
        $totalEmployees = $isPrivileged ? User::count() : 0;

        $pendingQuery = Reservation::where('status', 'pending');
        if (! $isPrivileged) {
            $pendingQuery->where('requested_by', $user->id);
        }
        $pendingReservations = (clone $pendingQuery)->count();

        $taskQuery = Task::query();
        if (! $isPrivileged) {
            $taskQuery->where(function ($q) use ($user) {
                $q->where('created_by', $user->id)
                    ->orWhere('assigned_to', $user->id);
            });
        }
        $tasksAvgProgress = (clone $taskQuery)->avg('progress') ?? 0;

        // Today's reservations (approved ones starting today)
        $todayReservationsCount = Reservation::whereDate('start_time', $today)
            ->where('status', 'approved')
            ->count();

        // --- Today's Schedule: upcoming/ongoing approved reservations today ---
        $todaySchedule = Reservation::with('requester')
            ->whereDate('start_time', $today)
            ->where('status', 'approved')
            ->orderBy('start_time')
            ->limit(5)
            ->get();

        // --- Pending Approvals (pending reservations) ---
        $pendingApprovals = $pendingQuery->with('requester')
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // --- Announcements (hide unpublished drafts from non-admins) ---
        $announcementQuery = Announcement::with('creator')
            ->orderBy('published_at', 'desc');
        if (! $user->isAdmin()) {
            $announcementQuery->whereNotNull('published_at')
                ->where('published_at', '<=', Carbon::now());
        }
        $announcements = $announcementQuery->limit(5)->get();

        // --- Recent Tasks ---
        $recentTasks = $taskQuery->with(['assignee', 'creator'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        return $this->successResponse([
            'stats' => [
                'total_employees'       => $totalEmployees,
                'pending_approvals'     => $pendingReservations,
                'tasks_progress'        => round($tasksAvgProgress),
                'today_reservations'    => $todayReservationsCount,
            ],
            'today_schedule'    => ReservationResource::collection($todaySchedule),
            'pending_approvals' => ReservationResource::collection($pendingApprovals),
            'announcements'     => AnnouncementResource::collection($announcements),
            'recent_tasks'      => TaskResource::collection($recentTasks),
        ], 'Dashboard data retrieved successfully');
    }
}
