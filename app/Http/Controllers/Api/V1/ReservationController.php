<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\BaseApiController;
use App\Http\Requests\StoreReservationRequest;
use App\Http\Requests\UpdateReservationRequest;
use App\Http\Resources\ReservationResource;
use App\Models\Reservation;
use App\Repositories\Contracts\ReservationRepositoryInterface;
use App\Services\ReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ReservationController extends BaseApiController
{
    protected ReservationService $reservationService;
    protected ReservationRepositoryInterface $reservationRepository;

    public function __construct(ReservationService $reservationService, ReservationRepositoryInterface $reservationRepository)
    {
        $this->reservationService = $reservationService;
        $this->reservationRepository = $reservationRepository;
    }

    public function index(Request $request)
    {
        $reservations = $this->reservationRepository->all();
        return $this->successResponse(ReservationResource::collection($reservations), 'Reservations retrieved successfully');
    }

    public function store(StoreReservationRequest $request)
    {
        Gate::authorize('create', Reservation::class);

        $data = $request->validated();
        $data['requested_by'] = $request->user()->id;

        try {
            $reservation = $this->reservationService->createReservation($data);
            return $this->successResponse(new ReservationResource($reservation), 'Reservation request submitted successfully', 201);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 409);
        }
    }

    public function show(string $id)
    {
        $reservation = $this->reservationRepository->findOrFail($id);
        Gate::authorize('view', $reservation);

        return $this->successResponse(new ReservationResource($reservation), 'Reservation retrieved successfully');
    }

    public function update(UpdateReservationRequest $request, string $id)
    {
        $reservation = $this->reservationRepository->findOrFail($id);
        Gate::authorize('update', $reservation);

        $user = $request->user();
        $data = $request->validated();

        if (isset($data['status'])) {
            Gate::authorize('approve', $reservation);
        }

        try {
            // If only status is being changed, use the approval flow
            if (isset($data['status']) && count($data) === 1) {
                $this->reservationService->updateStatus($id, $data['status'], $user->id);
            } else {
                $requestedStatus = $data['status'] ?? null;
                unset($data['status']);

                if (! empty($data)) {
                    $this->reservationService->updateReservation($id, $data);
                }

                if ($requestedStatus !== null) {
                    $this->reservationService->updateStatus($id, $requestedStatus, $user->id);
                }
            }

            $reservation = $this->reservationRepository->findOrFail($id);
            return $this->successResponse(new ReservationResource($reservation), 'Reservation updated successfully');
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 409);
        }
    }

    public function destroy(Request $request, string $id)
    {
        $reservation = $this->reservationRepository->findOrFail($id);
        Gate::authorize('delete', $reservation);

        $this->reservationRepository->delete($id);
        return $this->successResponse(null, 'Reservation deleted successfully');
    }
}
