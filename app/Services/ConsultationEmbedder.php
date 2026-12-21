<?php

namespace App\Services;

use App\Models\ZenConsultation;
use App\Models\ZenConsultationEmbedding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use OpenAI\Laravel\Facades\OpenAI;
use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoDetectionUnavailable;
use UnexpectedValueException;

/**
 * Turns search texts and saved consultations into vectors that can be compared by meaning.
 *
 * Consultations are embedded when their owner searches, not when they are saved, so nothing is sent
 * for members who never search. Personal information is masked before any text leaves this server.
 */
class ConsultationEmbedder
{
    /**
     * Consultations embedded per search. Concerns and summaries are short, so a full batch stays
     * below the API's limit of 300,000 tokens per request.
     */
    public const BATCH_LIMIT = 200;

    public function __construct(private readonly PersonalInfoDetector $personalInfoDetector) {}

    /**
     * Embeds the search text together with the newest given consultations that have no vector yet.
     * The vector is null when the search text is nothing but personal information.
     *
     * @param  list<int>  $consultationIds
     * @return array{vector: list<float>|null, complete: bool}
     *
     * @throws PersonalInfoDetectionUnavailable
     */
    public function embedQuery(#[\SensitiveParameter] string $query, array $consultationIds): array
    {
        $maskedQuery = $this->personalInfoDetector->redact($query);
        if ($maskedQuery !== $query && preg_match('/[\p{L}\p{N}]/u', (string) preg_replace('/\[[^\]]*\]/u', '', $maskedQuery)) !== 1) {
            return ['vector' => null, 'complete' => true];
        }

        $missing = ZenConsultation::query()
            ->whereIntegerInRaw('id', $consultationIds)
            ->whereDoesntHave('embedding', fn (Builder $embedding): Builder => $embedding->where('model', $this->storedModel()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::BATCH_LIMIT + 1)
            ->get(['id', 'concern', 'summary']);
        $batch = $missing->take(self::BATCH_LIMIT)->values();

        $vectors = $this->embed([
            $maskedQuery,
            ...$batch->map(fn (ZenConsultation $consultation): string => $this->personalInfoDetector->redact(
                trim($consultation->concern."\n".$consultation->summary),
            ))->all(),
        ]);
        $queryVector = array_shift($vectors);

        if ($vectors !== []) {
            $this->store(array_combine($batch->modelKeys(), $vectors));
        }

        return ['vector' => $queryVector, 'complete' => $missing->count() <= self::BATCH_LIMIT];
    }

    /**
     * The cosine similarity of the vector to each given consultation that has a vector, keyed by
     * consultation id.
     *
     * @param  list<float>  $vector
     * @param  list<int>  $consultationIds
     * @return array<int, float>
     */
    public function similarities(array $vector, array $consultationIds): array
    {
        $similarities = [];

        $embeddings = ZenConsultationEmbedding::query()
            ->whereIntegerInRaw('zen_consultation_id', $consultationIds)
            ->where('model', $this->storedModel())
            ->toBase()
            ->select(['id', 'zen_consultation_id', 'embedding'])
            ->lazyById(500);

        foreach ($embeddings as $embedding) {
            // Both vectors have length 1, so their dot product is the cosine similarity.
            $similarity = 0.0;
            foreach (unpack('g*', $embedding->embedding) as $position => $value) {
                $similarity += $value * $vector[$position - 1];
            }
            $similarities[(int) $embedding->zen_consultation_id] = $similarity;
        }

        return $similarities;
    }

    /**
     * Returns vectors of length 1, in the order of the texts.
     *
     * @param  non-empty-list<string>  $texts
     * @return non-empty-list<list<float>>
     */
    private function embed(#[\SensitiveParameter] array $texts): array
    {
        $response = OpenAI::embeddings()->create([
            'model' => config('zen.consultation_search.embedding_model'),
            'dimensions' => config('zen.consultation_search.embedding_dimensions'),
            'input' => $texts,
        ]);

        $vectors = [];
        foreach ($response->embeddings as $position => $embedding) {
            $vectors[$embedding->index ?? $position] = $this->normalize($embedding->embedding);
        }
        ksort($vectors);

        if (array_keys($vectors) !== array_keys($texts)) {
            throw new UnexpectedValueException('OpenAI returned an unexpected number of embeddings.');
        }

        return $vectors;
    }

    /**
     * @param  array<int, float|int>  $vector
     * @return list<float>
     */
    private function normalize(array $vector): array
    {
        $length = sqrt(array_sum(array_map(fn (float $value): float => $value ** 2, $vector)));
        if (count($vector) !== config('zen.consultation_search.embedding_dimensions') || $length <= 0.0) {
            throw new UnexpectedValueException('OpenAI returned an invalid embedding.');
        }

        return array_values(array_map(fn (float $value): float => $value / $length, $vector));
    }

    /**
     * @param  array<int, list<float>>  $vectors  Keyed by consultation id.
     */
    private function store(array $vectors): void
    {
        DB::transaction(function () use ($vectors): void {
            // A consultation may have been deleted while the API was answering.
            $existingIds = ZenConsultation::query()
                ->whereIntegerInRaw('id', array_keys($vectors))
                ->lockForUpdate()
                ->pluck('id');

            ZenConsultationEmbedding::query()->upsert(
                $existingIds->map(fn (int $id): array => [
                    'zen_consultation_id' => $id,
                    'model' => $this->storedModel(),
                    'embedding' => pack('g*', ...$vectors[$id]),
                ])->all(),
                ['zen_consultation_id'],
                ['model', 'embedding'],
            );
        });
    }

    /**
     * Vectors are only comparable within one model and size, so changing either embeds everything again.
     */
    private function storedModel(): string
    {
        return config('zen.consultation_search.embedding_model').':'.config('zen.consultation_search.embedding_dimensions');
    }
}
