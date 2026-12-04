<?php

namespace App\Services;

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Database\Eloquent\Collection;

/**
 * Pages through the saved consultations a user's plan can currently see, newest first.
 */
class ConsultationSidebarHistory
{
    public const PER_PAGE = 30;

    private const FREE_PLAN_LIMIT = 50;

    /**
     * @return array{consultations: Collection<int, ZenConsultation>, nextOffset: int|null}
     */
    public function page(User $user, int $offset = 0): array
    {
        $limit = self::PER_PAGE + 1;
        if ($user->plan === User::PLAN_FREE) {
            $limit = min($limit, max(0, self::FREE_PLAN_LIMIT - $offset));
        }

        $query = $user->zenConsultations()
            ->select(['id', 'concern', 'created_at'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        if ($user->plan !== User::PLAN_PREMIUM) {
            $query->where('created_at', '>=', now()->subMonths(3));
        }

        $consultations = $limit === 0
            ? new Collection
            : $query->offset($offset)->limit($limit)->get();

        return [
            'consultations' => $consultations->take(self::PER_PAGE)->values(),
            'nextOffset' => $consultations->count() > self::PER_PAGE ? $offset + self::PER_PAGE : null,
        ];
    }
}
