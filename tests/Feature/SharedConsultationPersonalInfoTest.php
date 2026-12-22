<?php

use App\Models\User;
use App\Services\PublicConsultationShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;

uses(RefreshDatabase::class);

/**
 * The address of the shared page of a saved consultation with these attributes.
 */
function savedConsultationShareUrl(array $attributes = []): string
{
    $consultation = User::factory()->create()->zenConsultations()->create([
        'concern' => '仕事に迷っています',
        'response' => '回答です。',
        'daily_action' => '深呼吸をひとつする。',
        ...$attributes,
    ]);

    return route('consultations.share', [
        'token' => app(PublicConsultationShareService::class)->shareSavedConsultation($consultation),
    ]);
}

test('the shared page hides what the model judged to contain personal information', function (array $judgement, bool $concernShown, bool $responseShown) {
    $page = $this->get(savedConsultationShareUrl($judgement))->assertOk();

    $concernShown
        ? $page->assertSee('仕事に迷っています')
        : $page->assertDontSee('仕事に迷っています')->assertSee('プライバシー保護のため、相談文は表示されません。');
    $responseShown
        ? $page->assertSee('回答です。')->assertSee('深呼吸をひとつする。')
        : $page->assertDontSee('回答です。')->assertDontSee('深呼吸をひとつする。')->assertSee('プライバシー保護のため、回答は表示されません。');
})->with([
    'nothing found' => [['ai_concern_has_personal_info' => false, 'ai_response_has_personal_info' => false], true, true],
    'in the concern' => [['ai_concern_has_personal_info' => true, 'ai_response_has_personal_info' => false], false, true],
    'in the response' => [['ai_concern_has_personal_info' => false, 'ai_response_has_personal_info' => true], true, false],
    'a consultation the model never judged' => [[], true, true],
]);

test('the shared page masks personal information that llm-inspect finds in the response', function () {
    personalInfoScanner()->flag('田中さん', 'pii.ja.person_name');

    $this->get(savedConsultationShareUrl(['response' => '田中さんと**話して**みましょう。田中さんも待っています。']))
        ->assertOk()
        ->assertDontSee('田中さん')
        ->assertSee('[氏名]と<strong>話して</strong>みましょう。[氏名]も待っています。', false);
});

test('a consultation without the judgement of the model is stored and hidden on its shared page', function (string $metadata) {
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => 'A useful answer.']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => $metadata]]]]),
    ]);
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->followingRedirects()
        ->post(route('zen.respond'), ['concern' => 'What should I focus on?'])
        ->assertOk()
        ->assertSee('A useful answer.');

    $consultation = $user->zenConsultations()->sole();
    expect($consultation->ai_concern_has_personal_info)->toBeTrue()
        ->and($consultation->ai_response_has_personal_info)->toBeTrue();

    $this->get(issueShareUrl($this, $response->viewData('consultationId')))
        ->assertOk()
        ->assertDontSee('What should I focus on?')
        ->assertDontSee('A useful answer.')
        ->assertSee('プライバシー保護のため、相談文は表示されません。')
        ->assertSee('プライバシー保護のため、回答は表示されません。');
})->with([
    'no judgement' => ['{"topic":"仕事","summary":"要約です。"}'],
    'a judgement that is not a boolean' => ['{"topic":"仕事","summary":"要約です。","concern_has_personal_info":"no","response_has_personal_info":null}'],
]);

test('the judgement of the model is asked for in the call that summarizes the consultation', function () {
    $openAi = OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => 'A useful answer.']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"要約です。","concern_has_personal_info":false,"response_has_personal_info":true}']]]]),
    ]);
    $user = User::factory()->create();

    $this->actingAs($user)->followingRedirects()->post(route('zen.respond'), ['concern' => 'What should I focus on?'])->assertOk();

    $openAi->assertSent(Chat::class, fn (string $method, array $parameters): bool => ($parameters['response_format']['type'] ?? null) === 'json_object'
        && str_contains($parameters['messages'][0]['content'], 'concern_has_personal_info')
        && str_contains($parameters['messages'][0]['content'], 'response_has_personal_info'));

    $consultation = $user->zenConsultations()->sole();
    expect($consultation->ai_concern_has_personal_info)->toBeFalse()
        ->and($consultation->ai_response_has_personal_info)->toBeTrue();
});
