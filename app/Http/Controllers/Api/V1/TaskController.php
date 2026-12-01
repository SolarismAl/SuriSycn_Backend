<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\BaseApiController;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use App\Repositories\Contracts\TaskRepositoryInterface;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TaskController extends BaseApiController
{
    protected TaskService $taskService;
    protected TaskRepositoryInterface $taskRepository;

    public function __construct(TaskService $taskService, TaskRepositoryInterface $taskRepository)
    {
        $this->taskService = $taskService;
        $this->taskRepository = $taskRepository;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        if ($user->isAdmin() || $user->isManager() || $user->isStaff()) {
            $tasks = $this->taskRepository->all();
        } else {
            $tasks = Task::with(['assignee', 'creator', 'department'])
                ->where(function ($q) use ($user) {
                    $q->where('created_by', $user->id)
                        ->orWhere('assigned_to', $user->id);
                })
                ->orderBy('created_at', 'desc')
                ->get();
        }

        return $this->successResponse(TaskResource::collection($tasks), 'Tasks retrieved successfully');
    }

    public function store(StoreTaskRequest $request)
    {
        Gate::authorize('create', Task::class);

        $data = $request->validated();
        $data['created_by'] = $request->user()->id;

        $task = $this->taskService->createTask($data);
        return $this->successResponse(new TaskResource($task), 'Task created successfully', 201);
    }

    public function show(string $id)
    {
        $task = $this->taskRepository->findOrFail($id);
        Gate::authorize('view', $task);

        return $this->successResponse(new TaskResource($task), 'Task retrieved successfully');
    }

    public function update(UpdateTaskRequest $request, string $id)
    {
        $task = $this->taskRepository->findOrFail($id);
        Gate::authorize('update', $task);

        $data = $request->validated();

        $task = $this->taskService->updateTask($id, $data);
        return $this->successResponse(new TaskResource($task), 'Task updated successfully');
    }

    public function destroy(string $id)
    {
        $task = $this->taskRepository->findOrFail($id);
        Gate::authorize('delete', $task);

        $this->taskRepository->delete($id);
        return $this->successResponse(null, 'Task deleted successfully');
    }
}
