<?php

class DateTimeHelper {

    /**
     * Formats a datetime string into a human-readable format.
     *
     * @param string|null $datetimeString The datetime string from the database.
     * @param string $format The desired output format (e.g., 'M d, Y H:i:s').
     * @return string Formatted datetime or empty string if input is null.
     */
    public static function formatDateTime(?string $datetimeString, string $format = 'M d, Y H:i'): string {
        if (empty($datetimeString)) {
            return '';
        }
        $dateTime = new DateTime($datetimeString);
        return $dateTime->format($format);
    }

    /**
     * Calculates the time remaining until a specified end time.
     *
     * @param string $endTimeString The end datetime string from the database.
     * @return array An associative array with days, hours, minutes, seconds, and total_seconds remaining.
     */
    public static function getTimeRemaining(string $endTimeString): array {
        $now = new DateTime();
        $endTime = new DateTime($endTimeString);

        if ($now >= $endTime) {
            return ['days' => 0, 'hours' => 0, 'minutes' => 0, 'seconds' => 0, 'total_seconds' => 0];
        }

        $interval = $now->diff($endTime);
        $totalSeconds = $endTime->getTimestamp() - $now->getTimestamp();

        return [
            'days' => (int)$interval->format('%a'),
            'hours' => (int)$interval->format('%H'),
            'minutes' => (int)$interval->format('%I'),
            'seconds' => (int)$interval->format('%S'),
            'total_seconds' => $totalSeconds
        ];
    }

    /**
     * Checks if an auction is currently active.
     *
     * @param string|null $startTimeString The start datetime string.
     * @param string|null $endTimeString The end datetime string.
     * @return bool True if the auction is active, false otherwise.
     */
    public static function isAuctionActive(?string $startTimeString, ?string $endTimeString): bool {
        $now = new DateTime();
        $startTime = $startTimeString ? new DateTime($startTimeString) : null;
        $endTime = $endTimeString ? new DateTime($endTimeString) : null;

        if ($startTime && $now < $startTime) {
            return false; // Auction has not started yet
        }

        if ($endTime && $now >= $endTime) {
            return false; // Auction has already ended
        }

        return true; // Auction is currently between start and end times, or no times specified (implicitly active)
    }
}
