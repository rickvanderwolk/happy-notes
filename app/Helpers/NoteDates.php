<?php

namespace App\Helpers;

use App\Models\Note;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final class NoteDates
{
    private const FULL_FORMAT = 'l j F Y, H:i';

    /**
     * @return array{
     *     created: array{label: string, full: string, iso: string}|null,
     *     edited: array{label: string, full: string, iso: string}|null
     * }
     */
    public static function for(Note $note, string $timezone): array
    {
        $now = Carbon::now($timezone);
        $created = $note->created_at?->copy()->setTimezone($timezone);
        $updated = $note->updated_at?->copy()->setTimezone($timezone);

        return [
            'created' => $created === null ? null : [
                'label' => self::dayLabel($created, $now),
                'full' => $created->format(self::FULL_FORMAT),
                'iso' => $created->toIso8601String(),
            ],
            'edited' => $created === null || $updated === null || $updated->isSameDay($created) ? null : [
                'label' => self::relativeLabel($updated, $now),
                'full' => $updated->format(self::FULL_FORMAT),
                'iso' => $updated->toIso8601String(),
            ],
        ];
    }

    private static function dayLabel(CarbonInterface $date, CarbonInterface $now): string
    {
        if ($date->isSameDay($now)) {
            return 'today';
        }

        if ($date->isSameDay($now->copy()->subDay())) {
            return 'yesterday';
        }

        return $date->format($date->isSameYear($now) ? 'j M' : 'j M Y');
    }

    private static function relativeLabel(CarbonInterface $date, CarbonInterface $now): string
    {
        if ($date->diffInSeconds($now) < 60) {
            return 'just now';
        }

        $days = (int) $date->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());

        if ($days === 1) {
            return 'yesterday';
        }

        if ($days > 1 && $days < 7) {
            return $days . ' days ago';
        }

        return $date->diffForHumans($now, CarbonInterface::DIFF_RELATIVE_TO_NOW);
    }
}
