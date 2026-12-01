<?php

namespace App\Services;

use App\Jobs\ReservationNotificationJob;
use App\Models\Reservation;
use App\Repositories\Contracts\ReservationRepositoryInterface;
use Illuminate\Support\Facades\DB;

class ReservationService extends BaseService
{
    protected ReservationRepositoryInterface $reservationRepository;

    public function __construct(ReservationRepositoryInterface $reservationRepository)
    {
        $this->reservationRepository = $reservationRepository;
    }

    public function createReservation(array $data)
    {
        return DB::transaction(function () use ($data) {
            $hasConflict = Reservation::where('room_name', $data['room_name'])
                ->whereIn('status', ['pending', 'approved'])
                ->where('start_time', '<', $data['end_time'])
                ->where('end_time', '>', $data['start_time'])
                ->lockForUpdate()
                ->exists();

            if ($hasConflict) {
                throw new \RuntimeException('The room is already reserved or pending during this time.');
            }

            $data['status'] = 'pending';
            return $this->reservationRepository->create($data);
        });
    }

    public function updateStatus(string $id, string $status, string $adminId)
    {
        $reservation = DB::transaction(function () use ($id, $status, $adminId) {
            $reservation = Reservation::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($status === 'approved') {
                $hasConflict = Reservation::where('room_name', $reservation->room_name)
                    ->where('id', '!=', $reservation->id)
                    ->where('status', 'approved')
                    ->where('start_time', '<', $reservation->end_time)
                    ->where('end_time', '>', $reservation->start_time)
                    ->lockForUpdate()
                    ->exists();

                if ($hasConflict) {
                    throw new \RuntimeException('Cannot approve. The room is already approved for another reservation during this time.');
                }
            }

            $reservation->update([
                'status'      => $status,
                'approved_by' => $adminId,
            ]);

            return $reservation->fresh();
        });

        ReservationNotificationJob::dispatch($reservation->id);

        return $reservation;
    }

    public function updateReservation(string $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $reservation = Reservation::where('id', $id)->lockForUpdate()->firstOrFail();

            $roomName  = $data['room_name']  ?? $reservation->room_name;
            $startTime = $data['start_time'] ?? $reservation->start_time;
            $endTime   = $data['end_time']   ?? $reservation->end_time;

            $hasConflict = Reservation::where('room_name', $roomName)
                ->where('id', '!=', $id)
                ->where('status', 'approved')
                ->where('start_time', '<', $endTime)
                ->where('end_time', '>', $startTime)
                ->lockForUpdate()
                ->exists();

            if ($hasConflict) {
                throw new \RuntimeException('The room already has an approved reservation during this time.');
            }

            $updateData = array_intersect_key($data, array_flip(['room_name', 'start_time', 'end_time']));
            $updateData['status'] = 'pending';

            $reservation->update($updateData);

            return $reservation->fresh();
        });
    }
}
