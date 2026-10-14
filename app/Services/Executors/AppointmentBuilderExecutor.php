<?php

namespace App\Services\Executors;

use App\Models\Appointment;
use Exception;
use Illuminate\Support\Facades\Validator;

class AppointmentBuilderExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function appointment_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->visibleQuery()->orderBy('start_time')->get()->map(fn (Appointment $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function appointment_get($arguments)
    {
        $row = $this->findOwned($arguments['appointment_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Appointment not found'];
        }

        return ['success' => true, 'data' => $this->present($row)];
    }

    public function appointment_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $tz = $arguments['timezone'] ?? null;
        if (! empty($arguments['start_time'])) {
            $arguments['start_time'] = Appointment::parseWallClock($arguments['start_time'], $tz);
        }
        if (! empty($arguments['end_time'])) {
            $arguments['end_time'] = Appointment::parseWallClock($arguments['end_time'], $tz);
        }
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_time' => 'required|date',
            'end_time' => 'required|date|after_or_equal:start_time',
            'all_day' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = Appointment::create([
                'user_id' => $this->user->id,
                'title' => $arguments['title'],
                'description' => $arguments['description'] ?? null,
                'start_time' => $arguments['start_time'],
                'end_time' => $arguments['end_time'],
                'all_day' => (bool) ($arguments['all_day'] ?? false),
            ]);

            return ['success' => true, 'data' => $this->present($row)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function appointment_update($arguments)
    {
        $row = $this->findOwned($arguments['appointment_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Appointment not found'];
        }
        $tz = $arguments['timezone'] ?? null;
        $payload = [];
        foreach (['title', 'description'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        foreach (['start_time', 'end_time'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = Appointment::parseWallClock($arguments[$field], $tz);
            }
        }
        if (array_key_exists('all_day', $arguments) && $arguments['all_day'] !== '') {
            $payload['all_day'] = (bool) $arguments['all_day'];
        }
        if ($payload) {
            $row->update($payload);
        }

        return ['success' => true, 'data' => $this->present($row->fresh())];
    }

    public function appointment_delete($arguments)
    {
        $row = $this->findOwned($arguments['appointment_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Appointment not found'];
        }
        $id = $row->id;
        $row->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'appointment_list',
                'description' => 'List this user\'s appointments',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'appointment_get',
                'description' => 'Get one appointment',
                'strict' => true,
                'parameters' => [
                    ['name' => 'appointment_id', 'type' => 'integer', 'required' => true, 'description' => 'Appointment id'],
                ],
            ],
            [
                'name' => 'appointment_create',
                'description' => 'Create an appointment. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Title'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Notes'],
                    ['name' => 'start_time', 'type' => 'string', 'required' => true, 'description' => 'Start datetime. Prefer ISO-8601 with offset (2026-12-15T15:00:00-06:00 for 3pm CT). Naive values are America/Chicago unless timezone is set.'],
                    ['name' => 'end_time', 'type' => 'string', 'required' => true, 'description' => 'End datetime, same rules as start_time'],
                    ['name' => 'timezone', 'type' => 'string', 'required' => false, 'description' => 'IANA timezone or CT/PT/ET. Default America/Chicago'],
                    ['name' => 'all_day', 'type' => 'boolean', 'required' => false, 'description' => 'All-day event'],
                ],
            ],
            [
                'name' => 'appointment_update',
                'description' => 'Update an appointment this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'appointment_id', 'type' => 'integer', 'required' => true, 'description' => 'Appointment id'],
                    ['name' => 'title', 'type' => 'string', 'required' => false, 'description' => 'Title'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Notes'],
                    ['name' => 'start_time', 'type' => 'string', 'required' => false, 'description' => 'Start datetime. Prefer ISO-8601 with offset; naive values are America/Chicago unless timezone is set'],
                    ['name' => 'end_time', 'type' => 'string', 'required' => false, 'description' => 'End datetime'],
                    ['name' => 'timezone', 'type' => 'string', 'required' => false, 'description' => 'IANA timezone or CT/PT/ET. Default America/Chicago'],
                    ['name' => 'all_day', 'type' => 'boolean', 'required' => false, 'description' => 'All-day event'],
                ],
            ],
            [
                'name' => 'appointment_delete',
                'description' => 'Delete an appointment this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'appointment_id', 'type' => 'integer', 'required' => true, 'description' => 'Appointment id'],
                ],
            ],
        ];
    }

    private function visibleQuery()
    {
        $query = Appointment::query();
        if ($this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin()) {
            return $query;
        }

        return $query->where('user_id', $this->user->id);
    }

    private function findOwned($id): ?Appointment
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return $this->visibleQuery()->find($id);
    }

    private function present(Appointment $row): array
    {
        return [
            'id' => $row->id,
            'title' => $row->title,
            'description' => $row->description,
            'start_time' => optional($row->start_time)?->format('Y-m-d\TH:i:s'),
            'end_time' => optional($row->end_time)?->format('Y-m-d\TH:i:s'),
            'start_display' => optional($row->start_time)?->format('M j, Y g:i A'),
            'end_display' => optional($row->end_time)?->format('M j, Y g:i A'),
            'all_day' => (bool) $row->all_day,
        ];
    }
}
