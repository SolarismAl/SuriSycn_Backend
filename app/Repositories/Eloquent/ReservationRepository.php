<?php

namespace App\Repositories\Eloquent;

use App\Models\Reservation;
use App\Repositories\Contracts\ReservationRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

class ReservationRepository extends BaseRepository implements ReservationRepositoryInterface
{
    public function __construct(Reservation $model)
    {
        parent::__construct($model);
    }

    public function getConflictingReservations(string $roomName, string $startTime, string $endTime, ?string $excludeId = null): Collection
    {
        $query = $this->model->where('room_name', $roomName)
            ->whereIn('status', ['pending', 'approved'])
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime);

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->get();
    }

    public function getPendingReservations(): Collection
    {
        return $this->model->where('status', 'pending')->orderBy('created_at', 'asc')->get();
    }
}
