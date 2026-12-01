<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Reservation;
use App\Models\Task;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends BaseApiController
{
    /**
     * Ensure the user is an admin or manager before allowing report generation.
     */
    private function checkAccess(Request $request): void
    {
        $user = $request->user();
        if (! $user || (! $user->isAdmin() && ! $user->isManager())) {
            abort(403, 'Unauthorized access to reports.');
        }
    }

    /**
     * Neutralize CSV/spreadsheet formula injection on untrusted cell values.
     */
    private function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'" . $str;
        }

        return $str;
    }

    public function exportTasks(Request $request)
    {
        $this->checkAccess($request);

        $validated = $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'format' => 'nullable|in:csv,pdf',
        ]);

        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;
        $format = $validated['format'] ?? 'csv';

        $query = Task::with(['assignee', 'creator']);

        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }

        $tasks = $query->orderBy('created_at', 'desc')->get();

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('reports.tasks', ['tasks' => $tasks, 'startDate' => $startDate, 'endDate' => $endDate]);
            return $pdf->download('tasks_report.pdf');
        }

        $headers = [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="tasks_report.csv"',
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        $callback = function () use ($tasks) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Task Number', 'Title', 'Status', 'Priority', 'Assigned To', 'Created By', 'Created At', 'Due Date']);

            foreach ($tasks as $task) {
                $assigneeName = $task->assignee ? $task->assignee->first_name . ' ' . $task->assignee->last_name : 'Unassigned';
                $creatorName = $task->creator ? $task->creator->first_name . ' ' . $task->creator->last_name : 'System';

                fputcsv($file, [
                    $this->sanitizeCsvCell($task->task_number),
                    $this->sanitizeCsvCell($task->title),
                    $this->sanitizeCsvCell($task->status),
                    $this->sanitizeCsvCell($task->priority),
                    $this->sanitizeCsvCell($assigneeName),
                    $this->sanitizeCsvCell($creatorName),
                    $task->created_at->format('Y-m-d H:i'),
                    $task->due_date ? Carbon::parse($task->due_date)->format('Y-m-d') : 'N/A',
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportReservations(Request $request)
    {
        $this->checkAccess($request);

        $validated = $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'format' => 'nullable|in:csv,pdf',
        ]);

        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;
        $format = $validated['format'] ?? 'csv';

        $query = Reservation::query();

        if ($startDate) {
            $query->whereDate('start_time', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('start_time', '<=', $endDate);
        }

        $reservations = $query->orderBy('start_time', 'desc')->get();

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('reports.reservations', ['reservations' => $reservations, 'startDate' => $startDate, 'endDate' => $endDate]);
            return $pdf->download('reservations_report.pdf');
        }

        $headers = [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="reservations_report.csv"',
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        $callback = function () use ($reservations) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['ID', 'Room Name', 'Start Time', 'End Time', 'Status', 'Created At']);

            foreach ($reservations as $res) {
                fputcsv($file, [
                    $this->sanitizeCsvCell($res->id),
                    $this->sanitizeCsvCell($res->room_name),
                    Carbon::parse($res->start_time)->format('Y-m-d H:i'),
                    Carbon::parse($res->end_time)->format('Y-m-d H:i'),
                    $this->sanitizeCsvCell($res->status),
                    $res->created_at->format('Y-m-d H:i'),
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
