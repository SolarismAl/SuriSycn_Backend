<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateReservationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // We'll handle authorization in the controller/middleware
    }

    public function rules(): array
    {
        return [
            'status'     => 'sometimes|string|in:approved,rejected,pending',
            'room_name'  => 'sometimes|string|max:255',
            'start_time' => 'sometimes|date',
            'end_time'   => 'sometimes|date',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->has('start_time') || $validator->errors()->has('end_time')) {
                return;
            }

            $reservationId = $this->route('reservation');
            $existing = $reservationId ? \App\Models\Reservation::find($reservationId) : null;

            $start = $this->input('start_time') ?? $existing?->start_time;
            $end = $this->input('end_time') ?? $existing?->end_time;

            if ($start && $end && \Illuminate\Support\Carbon::parse($end)->lte(\Illuminate\Support\Carbon::parse($start))) {
                $validator->errors()->add('end_time', 'The end time must be after the start time.');
            }
        });
    }
}
