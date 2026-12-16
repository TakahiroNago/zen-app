<?php

use App\Models\User;
use App\Models\ZenConsultation;
use App\Models\ZenConsultationEmbedding;
use App\Services\ConsultationEmbedder;
use App\Services\ConsultationSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Embeddings;
use OpenAI\Responses\Embeddings\CreateResponse;
use OpenAI\Testing\ClientFake;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'zen.consultation_search.embedding_dimensions' => 2,
        'zen.consultation_search.min_similarity' => 0.5,
    ]);
});

function searchableConsultation(User $user, string $concern, array $attributes = []): ZenConsultation
{
    $createdAt = $attributes['created_at'] ?? null;
    unset($attributes['created_at']);
    $consultation = $user->zenConsultations()->create(['concern' => $concern, 'response' => '回答です。', ...$attributes]);
    if ($createdAt !== null) {
        $consultation->forceFill(['created_at' => $createdAt])->saveQuietly();
    }

    return $consultation;
}

/**
 * An API answer with one vector per text that is sent: the search text first, then the consultations
 * without a vector, newest first.
 *
 * @param  list<array{float, float}>  $vectors
 */
function embeddingsResponse(array $vectors): CreateResponse
{
    // Built with from(): fake() merges into a fixture that has a single embedding.
    return CreateResponse::from([
        'object' => 'list',
        'model' => 'text-embedding-3-small',
        'data' => array_map(
            fn (array $vector, int $index): array => ['object' => 'embedding', 'index' => $index, 'embedding' => $vector],
            $vectors,
            array_keys($vectors),
        ),
        'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1],
    ], CreateResponse::fake()->meta());
}

/**
 * The texts of each request sent to OpenAI.
 *
 * @return list<list<string>>
 */
function embeddedTexts(ClientFake $openAiFake): array
{
    $texts = [];
    $openAiFake->assertSent(Embeddings::class, function (string $method, array $parameters) use (&$texts): bool {
        $texts[] = $parameters['input'];

        return true;
    });

    return $texts;
}

function searchHistory(User $user, string $query): TestResponse
{
    return test()->actingAs($user)->postJson(route('consultations.search', ['locale' => 'ja']), ['query' => $query]);
}

/**
 * @return list<string>
 */
function foundConcerns(TestResponse $response): array
{
    return array_column($response->assertOk()->json('items'), 'concern');
}

test('literal matches come first, then consultations close in meaning', function () {
    $user = User::factory()->create();
    $literal = searchableConsultation($user, '上司が怖い', ['created_at' => now()->subDays(4)]);
    $close = searchableConsultation($user, '職場の人間関係がつらい', ['created_at' => now()->subDays(3)]);
    $closer = searchableConsultation($user, '会社の先輩と合わない', ['created_at' => now()->subDays(2)]);
    searchableConsultation($user, '旅行に行きたい', ['created_at' => now()->subDay()]);
    OpenAI::fake([embeddingsResponse([[1.0, 0.0], [0.0, 1.0], [0.9, 0.1], [0.6, 0.4], [0.0, 1.0]])]);

    $response = searchHistory($user, '上司')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('keyword_only', false)
        ->assertJsonPath('complete', true);

    expect(array_column($response->json('items'), 'url'))->toBe([
        route('consultations.show', $literal->id),
        route('consultations.show', $closer->id),
        route('consultations.show', $close->id),
    ]);
});

test('only the searching member\'s own consultations are searched and sent', function () {
    $user = User::factory()->create();
    searchableConsultation($user, '仕事の悩み');
    searchableConsultation(User::factory()->create(), '他人の仕事の悩み');
    $openAiFake = OpenAI::fake([embeddingsResponse([[1.0, 0.0], [1.0, 0.0]])]);

    expect(foundConcerns(searchHistory($user, '仕事')))->toBe(['仕事の悩み'])
        ->and(embeddedTexts($openAiFake))->toBe([['仕事', '仕事の悩み']]);
});

test('the search covers what the plan can see', function (string $plan, array $expectedConcerns) {
    config(['zen.consultations_enabled' => false]);
    $user = User::factory()->create(['plan' => $plan]);
    searchableConsultation($user, '仕事A', ['created_at' => now()->subMonths(4)]);
    searchableConsultation($user, '仕事B', ['created_at' => now()->subDays(60)]);
    foreach (range(1, 50) as $number) {
        searchableConsultation($user, '別の話'.$number, ['created_at' => now()->subDays(50)]);
    }

    expect(foundConcerns(searchHistory($user, '仕事')))->toBe($expectedConcerns);
})->with([
    'free: the latest 50 of 3 months' => [User::PLAN_FREE, []],
    'lite: 3 months' => [User::PLAN_LITE, ['仕事B']],
    'premium: everything' => [User::PLAN_PREMIUM, ['仕事B', '仕事A']],
]);

test('personal information is masked before anything is sent', function () {
    $user = User::factory()->create();
    searchableConsultation($user, '田中さんと話せない', ['summary' => '田中さんとの関係の悩み']);
    personalInfoScanner()->flag('田中', 'pii.ja.person_name');
    $openAiFake = OpenAI::fake([embeddingsResponse([[1.0, 0.0], [1.0, 0.0]])]);

    searchHistory($user, '田中さんとの関係')->assertOk()->assertJsonCount(1, 'items');

    expect(embeddedTexts($openAiFake))->toBe([['[氏名]さんとの関係', "[氏名]さんと話せない\n[氏名]さんとの関係の悩み"]]);
});

test('searching only for personal information stays inside the database', function () {
    $user = User::factory()->create();
    searchableConsultation($user, '田中さんと話せない');
    personalInfoScanner()->flag('田中', 'pii.ja.person_name');
    $openAiFake = OpenAI::fake();

    $response = searchHistory($user, '田中')->assertJsonPath('keyword_only', false);

    expect(foundConcerns($response))->toBe(['田中さんと話せない']);
    $openAiFake->assertNothingSent();
});

test('a consultation is sent once and its vector is reused', function () {
    $user = User::factory()->create();
    searchableConsultation($user, '眠れない');
    $openAiFake = OpenAI::fake([
        embeddingsResponse([[1.0, 0.0], [1.0, 0.0]]),
        embeddingsResponse([[1.0, 0.0]]),
    ]);

    expect(foundConcerns(searchHistory($user, '睡眠')))->toBe(['眠れない'])
        ->and(foundConcerns(searchHistory($user, '不眠')))->toBe(['眠れない'])
        ->and(embeddedTexts($openAiFake))->toBe([['睡眠', '眠れない'], ['不眠']]);
});

test('vectors of another model are replaced', function () {
    $user = User::factory()->create();
    searchableConsultation($user, '眠れない');
    OpenAI::fake([
        embeddingsResponse([[1.0, 0.0], [0.0, 1.0]]),
        embeddingsResponse([[1.0, 0.0], [1.0, 0.0]]),
    ]);

    searchHistory($user, '睡眠')->assertJsonCount(0, 'items');
    config(['zen.consultation_search.embedding_model' => 'another-model']);
    searchHistory($user, '睡眠')->assertJsonCount(1, 'items');

    expect(ZenConsultationEmbedding::query()->pluck('model')->all())->toBe(['another-model:2']);
});

test('a long history is prepared over several searches', function () {
    $user = User::factory()->create(['plan' => User::PLAN_PREMIUM]);
    $user->zenConsultations()->createMany(array_fill(0, ConsultationEmbedder::BATCH_LIMIT + 1, ['concern' => '眠れない', 'response' => '回答']));
    OpenAI::fake([
        embeddingsResponse(array_fill(0, ConsultationEmbedder::BATCH_LIMIT + 1, [1.0, 0.0])),
        embeddingsResponse([[1.0, 0.0], [1.0, 0.0]]),
    ]);

    searchHistory($user, '睡眠')->assertJsonCount(ConsultationSearch::RESULT_LIMIT, 'items')->assertJsonPath('complete', false);
    searchHistory($user, '睡眠')->assertJsonPath('complete', true);

    expect(ZenConsultationEmbedding::query()->count())->toBe(ConsultationEmbedder::BATCH_LIMIT + 1);
});

test('deleting a consultation or an account deletes its vector', function () {
    $user = User::factory()->create();
    $deleted = searchableConsultation($user, '眠れない');
    searchableConsultation($user, '起きられない');
    OpenAI::fake([embeddingsResponse([[1.0, 0.0], [1.0, 0.0], [1.0, 0.0]])]);
    searchHistory($user, '睡眠')->assertJsonCount(2, 'items');

    $this->actingAs($user)->delete(route('consultations.destroy', $deleted->id))->assertRedirect();
    expect(ZenConsultationEmbedding::query()->count())->toBe(1);

    $user->delete();
    expect(ZenConsultationEmbedding::query()->count())->toBe(0);
});

test('literal matches are still shown when the search by meaning is unavailable', function (Closure $breakSearch, bool $reachesOpenAi) {
    $openAiFake = OpenAI::fake([new RuntimeException('The API is down.')]);
    $breakSearch();
    $user = User::factory()->create();
    searchableConsultation($user, '仕事の悩み');
    searchableConsultation($user, '家族の悩み');

    $response = searchHistory($user, '仕事')->assertJsonPath('keyword_only', true);

    expect(foundConcerns($response))->toBe(['仕事の悩み'])
        ->and(ZenConsultationEmbedding::query()->count())->toBe(0);
    if (! $reachesOpenAi) {
        $openAiFake->assertNothingSent();
    }
})->with([
    'OpenAI fails' => [fn () => null, true],
    'personal information cannot be checked' => [fn () => personalInfoScanner()->unavailable(), false],
    'AI calls are stopped' => [fn () => config(['zen.consultations_enabled' => false]), false],
]);

test('every word must match and wildcards are taken literally', function (string $query, array $expectedConcerns) {
    config(['zen.consultations_enabled' => false]);
    $user = User::factory()->create();
    searchableConsultation($user, '仕事を100%頑張る', ['created_at' => now()->subMinute()]);
    searchableConsultation($user, '仕事と家族の両立');

    expect(foundConcerns(searchHistory($user, $query)))->toBe($expectedConcerns);
})->with([
    'full-width space' => ['家族　仕事', ['仕事と家族の両立']],
    'percent' => ['%', ['仕事を100%頑張る']],
    'underscore' => ['_', []],
    'escape character' => ['!', []],
]);

test('the search requires a verified account and a short text', function () {
    $this->postJson(route('consultations.search', ['locale' => 'ja']), ['query' => '仕事'])->assertUnauthorized();

    searchHistory(User::factory()->unverified()->create(), '仕事')->assertForbidden();

    $user = User::factory()->create();
    searchHistory($user, '')->assertJsonValidationErrors('query');
    searchHistory($user, str_repeat('あ', ConsultationSearch::QUERY_MAX_LENGTH + 1))->assertJsonValidationErrors('query');
});

test('searches are limited per member by minute and by day', function () {
    $user = User::factory()->create();

    foreach (range(1, 10) as $minute) {
        foreach (range(1, 10) as $attempt) {
            searchHistory($user, '仕事')->assertOk();
        }
        if ($minute === 1) {
            searchHistory($user, '仕事')->assertTooManyRequests();
            searchHistory(User::factory()->create(), '仕事')->assertOk();
        }
        $this->travel(61)->seconds();
    }

    searchHistory($user, '仕事')->assertTooManyRequests();
});

test('the search box is shown to members with a history', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('home'))->assertOk()->assertDontSee('role="search"', false);

    searchableConsultation($user, '仕事の悩み');
    $this->actingAs($user)->get(route('home'))->assertOk()->assertSee('role="search"', false);
});

test('guests do not get the search box', function () {
    $this->withSession(['zen_consultations' => [['concern' => '最初の相談', 'response' => '回答です。']]])
        ->get(route('home'))
        ->assertOk()
        ->assertSee('data-history-sidebar', false)
        ->assertDontSee('role="search"', false);
});
