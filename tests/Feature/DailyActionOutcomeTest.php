<?php

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;

uses(RefreshDatabase::class);

function consultationWithAction(User $user, array $attributes = []): ZenConsultation
{
    return $user->zenConsultations()->create([
        'concern' => '毎日を楽しみたいです',
        'response' => '以前の回答です。',
        'topic' => '自分自身',
        'summary' => '日々の小さな味わいに目を向ける助言です。',
        'daily_action' => '好きな飲み物をひとつ選び、ゆっくり味わってみる。',
        ...$attributes,
    ]);
}

/**
 * The text sent to the model as the reader's message in the call that writes the reading.
 */
function readingUserMessage(mixed $openAiFake): string
{
    $message = '';
    $openAiFake->assertSent(Chat::class, function (string $method, array $parameters) use (&$message): bool {
        if ($message === '' && ! isset($parameters['response_format'])) {
            $message = $parameters['messages'][1]['content'];
        }

        return true;
    });

    return $message;
}

test('the home page asks how the last one thing went and records the answer', function () {
    $user = User::factory()->create();
    $consultation = consultationWithAction($user);

    $this->actingAs($user)
        ->get(route('home'))
        ->assertOk()
        ->assertSeeInOrder(['前回のひとつ', '試してみて、いかがでしたか。', 'できた', 'できなかった', '別のことをした', '前回のことばを読み返す'])
        ->assertSee(route('consultations.daily-action', $consultation->id), false);

    $this->from(route('home'))
        ->put(route('consultations.daily-action', $consultation->id), ['outcome' => 'done'])
        ->assertRedirect(route('home'))
        ->assertSessionHas('daily_action_recorded', true);

    $consultation->refresh();
    expect($consultation->daily_action_outcome)->toBe('done')
        ->and($consultation->daily_action_outcome_recorded_at)->not->toBeNull();

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('記録しました。あとから変更もできます。')
        ->assertSee('aria-pressed="true"', false);
});

test('the record can be changed from the page of the consultation', function () {
    $user = User::factory()->create();
    $consultation = consultationWithAction($user, ['daily_action_outcome' => 'done']);

    $this->actingAs($user)
        ->get(route('consultations.show', $consultation->id))
        ->assertOk()
        ->assertSee('記録しました。あとから変更もできます。');

    $this->put(route('consultations.daily-action', $consultation->id), ['outcome' => 'other'])->assertRedirect();

    expect($consultation->refresh()->daily_action_outcome)->toBe('other');
});

test('an unknown outcome, a consultation without one thing to try and another member\'s consultation are refused', function () {
    $user = User::factory()->create();
    $consultation = consultationWithAction($user);
    $withoutAction = consultationWithAction($user, ['daily_action' => null]);
    $othersConsultation = consultationWithAction(User::factory()->create());

    $this->actingAs($user)
        ->put(route('consultations.daily-action', $consultation->id), ['outcome' => 'perfect'])
        ->assertSessionHasErrors('outcome');
    $this->put(route('consultations.daily-action', $withoutAction->id), ['outcome' => 'done'])->assertNotFound();
    $this->put(route('consultations.daily-action', $othersConsultation->id), ['outcome' => 'done'])->assertNotFound();
    $this->put(route('consultations.daily-action', 'session-0'), ['outcome' => 'done'])->assertNotFound();

    expect(ZenConsultation::whereNotNull('daily_action_outcome')->count())->toBe(0);
});

test('guests cannot record an outcome and their consultation page offers no record', function () {
    $consultation = consultationWithAction(User::factory()->create());

    $this->put(route('consultations.daily-action', $consultation->id), ['outcome' => 'done'])
        ->assertRedirect(route('login'));

    $this->withSession(['zen_consultations' => [[
        'concern' => '毎日を楽しみたいです',
        'response' => '好きな飲み物をひとつ選び、ゆっくり味わってみる。',
        'daily_action' => '好きな飲み物をひとつ選び、ゆっくり味わってみる。',
    ]]])
        ->get(route('consultations.show', 'session-0'))
        ->assertOk()
        ->assertDontSee('試してみて、いかがでしたか。');
});

test('the next reading is told what the member recorded, and only when they recorded it', function (?string $outcome, ?string $expected) {
    $user = User::factory()->create();
    consultationWithAction($user, ['daily_action_outcome' => $outcome]);
    $openAiFake = OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '次の回答です。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"次の要約です。"}']]]]),
    ]);

    $this->actingAs($user)
        ->post(route('zen.respond'), ['concern' => '仕事に疲れてしまった'])
        ->assertRedirect();

    $message = readingUserMessage($openAiFake);
    expect($message)->toContain('仕事に疲れてしまった');
    if ($expected === null) {
        expect($message)->not->toContain('好きな飲み物をひとつ選び');
    } else {
        expect($message)->toContain('好きな飲み物をひとつ選び、ゆっくり味わってみる。')->toContain($expected);
    }
})->with([
    'done' => ['done', '「できた」と記録しました'],
    'not done' => ['not_done', '「できなかった」と記録しました'],
    'not recorded' => [null, null],
]);

test('only the latest consultation\'s record is handed to the next reading', function () {
    $user = User::factory()->create();
    $older = consultationWithAction($user, ['daily_action' => '窓を開けて深呼吸をする。', 'daily_action_outcome' => 'done']);
    $older->forceFill(['created_at' => now()->subDay()])->save();
    consultationWithAction($user);
    $openAiFake = OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '次の回答です。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"次の要約です。"}']]]]),
    ]);

    $this->actingAs($user)
        ->post(route('zen.respond'), ['concern' => '仕事に疲れてしまった'])
        ->assertRedirect();

    expect(readingUserMessage($openAiFake))->not->toContain('窓を開けて深呼吸をする。');
});
