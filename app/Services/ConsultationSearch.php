<?php

namespace App\Services;

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Searches the consultations a member can currently see: literal matches first, then consultations
 * that are close in meaning. Literal matching stays inside the database, so it also finds names and
 * other personal information, and it keeps working while the external services do not.
 */
class ConsultationSearch
{
    public const QUERY_MAX_LENGTH = 100;

    public const RESULT_LIMIT = 10;

    private const KEYWORD_COLUMNS = ['concern', 'summary', 'response'];

    public function __construct(
        private readonly ConsultationSidebarHistory $sidebarHistory,
        private readonly ConsultationEmbedder $embedder,
        private readonly ConsultationUsageLimiter $usageLimiter,
    ) {}

    /**
     * keywordOnly tells that the search by meaning was unavailable, and complete that no visible
     * consultation is still waiting to take part in it.
     *
     * @return array{consultations: Collection<int, ZenConsultation>, keywordOnly: bool, complete: bool}
     */
    public function search(User $user, #[\SensitiveParameter] string $query): array
    {
        $visibleIds = $this->sidebarHistory->visibleConsultations($user)->pluck('id')->all();
        $resultIds = $this->keywordMatches($user, $query, $visibleIds);
        $keywordOnly = false;
        $complete = true;

        if ($visibleIds !== [] && count($resultIds) < self::RESULT_LIMIT) {
            if ($this->usageLimiter->consultationsEnabled()) {
                try {
                    ['ids' => $similarIds, 'complete' => $complete] = $this->similarConsultations($query, $visibleIds);
                    $resultIds = array_slice(array_values(array_unique([...$resultIds, ...$similarIds])), 0, self::RESULT_LIMIT);
                } catch (Throwable $exception) {
                    report($exception);
                    $keywordOnly = true;
                }
            } else {
                $keywordOnly = true;
            }
        }

        $positions = array_flip($resultIds);

        return [
            'consultations' => $user->zenConsultations()
                ->whereIntegerInRaw('id', $resultIds)
                ->get(['id', 'concern', 'created_at'])
                ->sortBy(fn (ZenConsultation $consultation): int => $positions[$consultation->id])
                ->values(),
            'keywordOnly' => $keywordOnly,
            'complete' => $complete,
        ];
    }

    /**
     * The newest consultations that contain every word of the query.
     *
     * @param  list<int>  $visibleIds
     * @return list<int>
     */
    private function keywordMatches(User $user, #[\SensitiveParameter] string $query, array $visibleIds): array
    {
        $matches = $user->zenConsultations()->whereIntegerInRaw('id', $visibleIds);

        foreach (preg_split('/[\s\x{3000}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $pattern = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

            $matches->where(function (Builder $consultation) use ($pattern): void {
                foreach (self::KEYWORD_COLUMNS as $column) {
                    $consultation->orWhereRaw($column." like ? escape '!'", [$pattern]);
                }
            });
        }

        return $matches
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RESULT_LIMIT)
            ->pluck('id')
            ->all();
    }

    /**
     * Returns the ids of the closest consultations, closest first.
     *
     * @param  list<int>  $visibleIds
     * @return array{ids: list<int>, complete: bool}
     */
    private function similarConsultations(#[\SensitiveParameter] string $query, array $visibleIds): array
    {
        ['vector' => $vector, 'complete' => $complete] = $this->embedder->embedQuery($query, $visibleIds);
        if ($vector === null) {
            return ['ids' => [], 'complete' => $complete];
        }

        $minimumSimilarity = (float) config('zen.consultation_search.min_similarity');
        $similarities = array_filter(
            $this->embedder->similarities($vector, $visibleIds),
            fn (float $similarity): bool => $similarity >= $minimumSimilarity,
        );
        arsort($similarities);

        return [
            'ids' => array_slice(array_keys($similarities), 0, self::RESULT_LIMIT),
            'complete' => $complete,
        ];
    }
}
