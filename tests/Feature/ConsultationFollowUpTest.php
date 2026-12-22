<?php

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;

uses(RefreshDatabase::class);

function followUpMember(string $plan): User
{
    $user = User::factory()->create();
    $user->forceFill(['plan' => $plan])->save();

    return $user;
}

function earlierConsultation(User $user, ?string $summary = 'Summary of the earlier consultation.'): ZenConsultation
{
    return $user->zenConsultations()->create([
        'concern' => '恋人とすれ違っています',
        'response' => '以前の回答です。',
        'topic' => '恋愛',
        'summary' => $summary,
    ]);
}

function fakeFollowUpResponses(): mixed
{
    return OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '仕事']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '続きの回答です。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"summary":"続きの要約です。"}']]]]),
    ]);
}

/**
 * Whether the summary of the earlier consultation was handed to the model with the concern.
 */
function sentEarlierSummary(mixed $openAiFake): bool
{
    $sent = false;
    $openAiFake->assertSent(Chat::class, function (string $method, array $parameters) use (&$sent): bool {
        $sent = $sent || str_contains($parameters['messages'][1]['content'], 'Summary of the earlier consultation.');

        return true;
    });

    return $sent;
}

test('a premium member continues a consultation from its page and the form carries it', function () {
    $user = followUpMember(User::PLAN_PREMIUM);
    $earlier = earlierConsultation($user);

    $this->actingAs($user)
        ->get(route('consultations.show', $earlier->id))
        ->assertOk()
        ->assertSee('href="'.route('home', ['follow' => $earlier->id]).'"', false);

    $this->get(route('home', ['follow' => $earlier->id]))
        ->assertOk()
        ->assertSee('name="follow_up_of" value="'.$earlier->id.'"', false)
        ->assertSee('恋人とすれ違っています');
});

test('a continued consultation hands the earlier one to the model, whatever its topic', function () {
    $openAiFake = fakeFollowUpResponses();
    $user = followUpMember(User::PLAN_PREMIUM);
    $earlier = earlierConsultation($user);

    $this->actingAs($user)
        ->post(route('zen.respond'), ['concern' => 'その後、仕事も手につきません', 'follow_up_of' => $earlier->id])
        ->assertRedirect();

    expect(sentEarlierSummary($openAiFake))->toBeTrue();
});

test('a consultation that is not continued does not use an earlier one from another topic', function () {
    $openAiFake = fakeFollowUpResponses();
    $user = followUpMember(User::PLAN_PREMIUM);
    earlierConsultation($user);

    $this->actingAs($user)
        ->post(route('zen.respond'), ['concern' => 'その後、仕事も手につきません'])
        ->assertRedirect();

    expect(sentEarlierSummary($openAiFake))->toBeFalse();
});

test('the consultation of another member cannot be continued', function () {
    $openAiFake = fakeFollowUpResponses();
    $user = followUpMember(User::PLAN_PREMIUM);
    $earlier = earlierConsultation(followUpMember(User::PLAN_PREMIUM));

    $this->actingAs($user)
        ->get(route('home', ['follow' => $earlier->id]))
        ->assertOk()
        ->assertDontSee('name="follow_up_of"', false)
        ->assertDontSee('恋人とすれ違っています');

    $this->post(route('zen.respond'), ['concern' => 'その後、仕事も手につきません', 'follow_up_of' => $earlier->id])
        ->assertRedirect();

    expect(sentEarlierSummary($openAiFake))->toBeFalse();
});

test('members of other plans are pointed to the plans instead of continuing', function () {
    $user = followUpMember(User::PLAN_FREE);
    $earlier = earlierConsultation($user);

    $this->actingAs($user)
        ->get(route('consultations.show', $earlier->id))
        ->assertOk()
        ->assertSee('プレミアムプランでは、この相談の続きを話せます')
        ->assertDontSee('follow='.$earlier->id, false);

    $this->get(route('home', ['follow' => $earlier->id]))
        ->assertOk()
        ->assertDontSee('name="follow_up_of"', false);
});

test('a consultation without a summary offers nothing to continue', function () {
    $user = followUpMember(User::PLAN_PREMIUM);
    $earlier = earlierConsultation($user, null);

    $this->actingAs($user)
        ->get(route('consultations.show', $earlier->id))
        ->assertOk()
        ->assertDontSee('この相談の続きを話す')
        ->assertDontSee('プレミアムプランでは、この相談の続きを話せます');
});
