<?php

namespace App\Services;

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

/**
 * Lists the consultations shown in the history sidebar, newest first: a member's saved
 * consultations within their plan's limits, or a guest's consultations from this session.
 */
class ConsultationSidebarHistory
{
    public const PER_PAGE = 30;

    private const FREE_PLAN_LIMIT = 50;

    /**
     * @return array{consultations: Collection<int, ZenConsultation>, nextOffset: int|null, limitedByPlan: bool}
     */
    public function page(User $user, int $offset = 0): array
    {
        $isFreePlan = $user->plan === User::PLAN_FREE;
        $pageSize = $isFreePlan
            ? min(self::PER_PAGE, max(0, self::FREE_PLAN_LIMIT - $offset))
            : self::PER_PAGE;

        // Replaces the plan's limit with one more than a page, to tell whether anything is left out.
        $consultations = $this->visibleConsultations($user)
            ->select(['id', 'concern', 'created_at'])
            ->offset($offset)
            ->limit($pageSize + 1)
            ->get();
        $hasMore = $consultations->count() > $pageSize;
        $reachedPlanLimit = $isFreePlan && $offset + $pageSize >= self::FREE_PLAN_LIMIT;

        return [
            'consultations' => $consultations->take($pageSize)->values(),
            'nextOffset' => $hasMore && ! $reachedPlanLimit ? $offset + self::PER_PAGE : null,
            'limitedByPlan' => $hasMore && $reachedPlanLimit,
        ];
    }

    /**
     * The saved consultations the member's plan can currently see, newest first.
     *
     * @return HasMany<ZenConsultation, User>
     */
    public function visibleConsultations(User $user): HasMany
    {
        $consultations = $user->zenConsultations()
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        if ($user->plan !== User::PLAN_PREMIUM) {
            $consultations->where('created_at', '>=', now()->subMonths(3));
        }
        if ($user->plan === User::PLAN_FREE) {
            $consultations->limit(self::FREE_PLAN_LIMIT);
        }

        return $consultations;
    }

    /**
     * Lists the consultations a guest made in this session, newest first.
     *
     * @return list<array{id: string, concern: string}>
     */
    public function sessionConsultations(Request $request): array
    {
        $sessionConsultations = $request->session()->get('zen_consultations', []);

        return collect(is_array($sessionConsultations) ? $sessionConsultations : [])
            ->filter(fn (mixed $consultation): bool => is_array($consultation)
                && is_string($consultation['concern'] ?? null)
                && is_string($consultation['response'] ?? null))
            ->map(fn (array $consultation, int|string $index): array => [
                'id' => 'session-'.$index,
                'concern' => $consultation['concern'],
            ])
            ->reverse()
            ->values()
            ->all();
    }
}
