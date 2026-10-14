<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use Illuminate\Http\Request;

class AppointmentController extends Controller
{
    /**
     * Display a listing of the appointments.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $mine = $request->boolean('mine');
        $appointments = (!$mine && ($user?->isAdmin() || $user?->id === 1))
            ? Appointment::query()->orderBy('start_time')->get()
            : Appointment::query()->where('user_id', $user->id)->orderBy('start_time')->get();

        return response()->json($appointments);
    }

    /**
     * Store a newly created appointment in storage.
     */
    public function store(Request $request)
    {
        // Validate the request data
        $request->validate([
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_time'  => 'required|date',
            'end_time'    => 'required|date|after_or_equal:start_time',
            'all_day'     => 'sometimes|boolean',
        ]);

        // Create a new appointment
        $tz = $request->input('timezone');
        $data = $request->except(['timezone']);
        if ($request->filled('start_time')) {
            $data['start_time'] = Appointment::parseWallClock($request->input('start_time'), $tz);
        }
        if ($request->filled('end_time')) {
            $data['end_time'] = Appointment::parseWallClock($request->input('end_time'), $tz);
        }

        $appointment = Appointment::create(array_merge($data, [
            'user_id' => $request->user()->id,
        ]));

        return response()->json($appointment, 201);
    }

    /**
     * Display the specified appointment.
     */
    public function show(Request $request, Appointment $appointment)
    {
        $this->authorizeAppointment($request, $appointment);

        return response()->json($appointment);
    }

    /**
     * Update the specified appointment in storage.
     */
    public function update(Request $request, Appointment $appointment)
    {
        $this->authorizeAppointment($request, $appointment);
        // Validate the request data
        $request->validate([
            'title'       => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'start_time'  => 'sometimes|required|date',
            'end_time'    => 'sometimes|required|date|after_or_equal:start_time',
            'all_day'     => 'sometimes|boolean',
        ]);

        // Update the appointment
        $tz = $request->input('timezone');
        $data = $request->except(['timezone']);
        if ($request->filled('start_time')) {
            $data['start_time'] = Appointment::parseWallClock($request->input('start_time'), $tz);
        }
        if ($request->filled('end_time')) {
            $data['end_time'] = Appointment::parseWallClock($request->input('end_time'), $tz);
        }

        $appointment->update($data);

        return response()->json($appointment);
    }

    /**
     * Remove the specified appointment from storage.
     */
    public function destroy(Request $request, Appointment $appointment)
    {
        $this->authorizeAppointment($request, $appointment);
        $appointment->delete();

        return response()->json(null, 204);
    }

    private function authorizeAppointment(Request $request, Appointment $appointment): void
    {
        $user = $request->user();
        if ($user && ($user->isAdmin() || $user->id === 1 || (int) $appointment->user_id === (int) $user->id)) {
            return;
        }
        abort(403);
    }
}
