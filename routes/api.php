<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\ReservationController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\AnnouncementController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ReportController;

$uuidPattern = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
Route::pattern('id', $uuidPattern);
Route::pattern('event', $uuidPattern);
Route::pattern('reservation', $uuidPattern);
Route::pattern('task', $uuidPattern);
Route::pattern('document', $uuidPattern);
Route::pattern('office_order', $uuidPattern);
Route::pattern('announcement', $uuidPattern);

Route::prefix('v1')->middleware('throttle:api')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/register', [AuthController::class, 'register']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::patch('/me', [AuthController::class, 'updateProfile']);
        Route::patch('/me/password', [AuthController::class, 'updatePassword']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);

        // Reports
        Route::get('/reports/tasks/export', [ReportController::class, 'exportTasks']);
        Route::get('/reports/reservations/export', [ReportController::class, 'exportReservations']);

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread', [NotificationController::class, 'unread']);
        Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

        // Core Business Modules
        Route::get('/users', [\App\Http\Controllers\Api\V1\UserController::class, 'index']);
        Route::get('/departments', [\App\Http\Controllers\Api\V1\DepartmentController::class, 'index']);
        Route::post('/events/{id}/rsvp', [EventController::class, 'rsvp']);
        Route::get('/events/{id}/export', [EventController::class, 'export']);
        Route::apiResource('events', EventController::class);
        Route::apiResource('reservations', ReservationController::class);
        Route::apiResource('tasks', TaskController::class);
        Route::get('/documents/{document}/download', [\App\Http\Controllers\Api\V1\DocumentController::class, 'download']);
        Route::apiResource('documents', \App\Http\Controllers\Api\V1\DocumentController::class);

        // CTO (Compensatory Time Off)
        Route::get('/cto', [\App\Http\Controllers\Api\V1\CtoController::class, 'index']);
        Route::get('/cto/balance', [\App\Http\Controllers\Api\V1\CtoController::class, 'balance']);
        Route::post('/cto', [\App\Http\Controllers\Api\V1\CtoController::class, 'store']);

        // Office Orders
        Route::apiResource('office-orders', \App\Http\Controllers\Api\V1\OfficeOrderController::class);

        // Announcements (Public read access if authenticated)
        Route::get('/announcements', [AnnouncementController::class, 'index']);
        Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show']);

        // Admin only routes
        Route::middleware(\App\Http\Middleware\CheckRole::class.':admin')->group(function () {
            Route::patch('/users/{id}/role', [\App\Http\Controllers\Api\V1\UserController::class, 'updateRole']);
            Route::post('/announcements', [AnnouncementController::class, 'store']);
            Route::put('/announcements/{announcement}', [AnnouncementController::class, 'update']);
            Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy']);
        });

        // Admin and Manager routes (CTO approval & overview)
        Route::middleware(\App\Http\Middleware\CheckRole::class.':admin,manager')->group(function () {
            Route::get('/cto/overview', [\App\Http\Controllers\Api\V1\CtoController::class, 'overview']);
            Route::patch('/cto/bulk-status', [\App\Http\Controllers\Api\V1\CtoController::class, 'bulkUpdateStatus']);
            Route::patch('/cto/{id}/status', [\App\Http\Controllers\Api\V1\CtoController::class, 'updateStatus']);
        });

        // Staff, Manager, and Admin routes
        Route::middleware(\App\Http\Middleware\CheckRole::class.':staff,manager,admin')->group(function () {
            Route::post('/departments', [\App\Http\Controllers\Api\V1\DepartmentController::class, 'store']);
        });
    });
});
