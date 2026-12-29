<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use UnexpectedValueException;

/**
 * The Zen saying of the day: one entry of config/zengo.php per calendar day, the same for
 * everyone. It needs no consultation and makes no AI call.
 */
class DailyZengo
{
    /**
     * @return array{date: CarbonInterface, text: string, reading: string, romaji: string, meaning: string, note: string}
     */
    public function today(): array
    {
        return $this->forDate(CarbonImmutable::now($this->timezone()));
    }

    /**
     * The saying of the calendar day of $date, in the page's language.
     *
     * @return array{date: CarbonInterface, text: string, reading: string, romaji: string, meaning: string, note: string}
     */
    public function forDate(CarbonInterface $date): array
    {
        $sayings = config('zengo');
        if (! is_array($sayings) || $sayings === []) {
            throw new UnexpectedValueException('The daily Zen sayings are missing.');
        }

        // Days since the Unix epoch of the calendar date, so the sayings follow one another
        // without a jump at the end of a month or a year.
        $dayNumber = intdiv(CarbonImmutable::parse($date->toDateString(), 'UTC')->getTimestamp(), 86400);
        $saying = array_values($sayings)[$dayNumber % count($sayings)];
        $language = app()->isLocale('ja') ? 0 : 1;

        return [
            'date' => $date,
            'text' => $saying['text'],
            'reading' => $saying['reading'],
            'romaji' => $saying['romaji'],
            'meaning' => $saying['meaning'][$language],
            'note' => $saying['note'][$language],
        ];
    }

    /**
     * The day changes at midnight in this time zone, whatever the server's own time zone is.
     */
    private function timezone(): string
    {
        return (string) config('zen.daily_zengo_timezone', 'Asia/Tokyo');
    }
}
