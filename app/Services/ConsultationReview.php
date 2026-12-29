<?php

namespace App\Services;

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Support\Collection;

/**
 * A look back over a member's recent consultations: how many there were, which topics came up,
 * the Zen sayings they received and how the things to try went. Built from what is already
 * saved with each consultation, so it makes no AI call.
 */
class ConsultationReview
{
    /** Days covered by each period the page offers. */
    public const PERIODS = ['week' => 7, 'month' => 30];

    /** The most consultations one review reads. */
    private const CONSULTATION_LIMIT = 300;

    private const LIST_LIMIT = 12;

    /**
     * @return array{
     *     days: int,
     *     total: int,
     *     topics: list<array{topic: string, count: int, percent: int}>,
     *     zengo: Collection<int, ZenConsultation>,
     *     actions: Collection<int, ZenConsultation>,
     *     outcomes: array<string, int>,
     *     unrecorded: int,
     * }
     */
    public function forPeriod(User $user, string $period): array
    {
        $days = self::PERIODS[$period] ?? self::PERIODS['week'];

        $consultations = $user->zenConsultations()
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::CONSULTATION_LIMIT)
            ->get(['id', 'topic', 'zengo', 'zengo_reading', 'zengo_meaning', 'daily_action', 'daily_action_outcome', 'created_at']);

        $total = $consultations->count();
        $topics = $consultations
            ->countBy(fn (ZenConsultation $consultation): string => in_array($consultation->topic, ZenConsultation::TOPICS, true) ? $consultation->topic : 'その他')
            ->sortDesc()
            ->map(fn (int $count, string $topic): array => [
                'topic' => $topic,
                'count' => $count,
                'percent' => (int) round($count / max($total, 1) * 100),
            ])
            ->values()
            ->all();

        $withAction = $consultations->filter(fn (ZenConsultation $consultation): bool => filled($consultation->daily_action));
        $outcomes = [];
        foreach (array_keys(ZenConsultation::DAILY_ACTION_OUTCOMES) as $outcome) {
            $outcomes[$outcome] = $withAction->where('daily_action_outcome', $outcome)->count();
        }

        return [
            'days' => $days,
            'total' => $total,
            'topics' => $topics,
            // Each saying once, at its most recent consultation.
            'zengo' => $consultations
                ->filter(fn (ZenConsultation $consultation): bool => filled($consultation->zengo) && filled($consultation->zengo_reading) && filled($consultation->zengo_meaning))
                ->unique('zengo')
                ->take(self::LIST_LIMIT)
                ->values(),
            'actions' => $withAction->take(self::LIST_LIMIT)->values(),
            'outcomes' => $outcomes,
            'unrecorded' => $withAction->count() - array_sum($outcomes),
        ];
    }
}
