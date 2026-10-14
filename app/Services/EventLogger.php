<?php
namespace App\Services;

use App\Models\EventLog;
use Illuminate\Support\Facades\Auth;

class EventLogger
{
    /**
     * Log an event to the database.
     *
     * @param mixed $loggable
     * @param string $eventType
     * @param string|null $description
     * @param array $data
     * @return void
     */
    public static function log($loggable, string $eventType, ?string $description = null, array $data = [])
    {

        EventLog::create([
            'user_id' => Auth::id(), // Optional: Associate the event with the currently authenticated user
            'event_type' => $eventType,
            'description' => $description,
            'data' => self::scrub($data),
            'loggable_type' => get_class($loggable),
            'loggable_id' => $loggable->id,
        ]);
    }
    public static function simpleLog(string $eventType, ?string $description = null, array $data = [])
    {

        EventLog::create([
            //'user_id' => Auth::id(), // Optional: Associate the event with the currently authenticated user
            'event_type' => $eventType,
            'description' => $description,
            'data' => self::scrub($data),
            //'loggable_type' => get_class($loggable),
            //'loggable_id' => $loggable->id,
        ]);
    }

    public static function scrub(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $clean[$key] = self::scrub($value);
                continue;
            }
            if (preg_match('/token|password|secret|ssl_key|api_key|authorization/i', (string) $key)) {
                $clean[$key] = '[redacted]';
                continue;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }
}
