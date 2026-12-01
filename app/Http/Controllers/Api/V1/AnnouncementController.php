<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\BaseApiController;
use App\Http\Requests\StoreAnnouncementRequest;
use App\Http\Requests\UpdateAnnouncementRequest;
use App\Http\Resources\AnnouncementResource;
use App\Models\Announcement;
use App\Repositories\Contracts\AnnouncementRepositoryInterface;
use App\Services\AnnouncementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AnnouncementController extends BaseApiController
{
    protected AnnouncementService $announcementService;
    protected AnnouncementRepositoryInterface $announcementRepository;

    public function __construct(AnnouncementService $announcementService, AnnouncementRepositoryInterface $announcementRepository)
    {
        $this->announcementService = $announcementService;
        $this->announcementRepository = $announcementRepository;
    }

    public function index(Request $request)
    {
        if ($request->user() && $request->user()->isAdmin()) {
            $announcements = $this->announcementRepository->all();
        } else {
            $announcements = $this->announcementRepository->getPublishedAnnouncements();
        }

        return $this->successResponse(AnnouncementResource::collection($announcements), 'Announcements retrieved successfully');
    }

    public function store(StoreAnnouncementRequest $request)
    {
        Gate::authorize('create', Announcement::class);

        $data = $request->validated();
        $data['created_by'] = $request->user()->id;

        $announcement = $this->announcementService->createAnnouncement($data);
        return $this->successResponse(new AnnouncementResource($announcement), 'Announcement created successfully', 201);
    }

    public function show(string $id)
    {
        $announcement = $this->announcementRepository->findOrFail($id);
        Gate::authorize('view', $announcement);

        return $this->successResponse(new AnnouncementResource($announcement), 'Announcement retrieved successfully');
    }

    public function update(UpdateAnnouncementRequest $request, string $id)
    {
        $announcement = $this->announcementRepository->findOrFail($id);
        Gate::authorize('update', $announcement);

        $data = $request->validated();
        $announcement->update($data);
        $announcement->refresh();

        return $this->successResponse(new AnnouncementResource($announcement), 'Announcement updated successfully');
    }

    public function destroy(string $id)
    {
        $announcement = $this->announcementRepository->findOrFail($id);
        Gate::authorize('delete', $announcement);

        $this->announcementRepository->delete($id);
        return $this->successResponse(null, 'Announcement deleted successfully');
    }
}
