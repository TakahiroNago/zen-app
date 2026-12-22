<?php

use App\Models\User;
use App\Models\ZenConsultation;
use App\Services\ConsultationCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;

uses(RefreshDatabase::class);

test('the home page hosts the consultation form with a privacy note and a character counter', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSeeInOrder([
            'action="'.route('zen.respond').'"',
            '<textarea',
            'aria-describedby="concern-privacy-note concern-character-count"',
            'id="concern-privacy-note"',
            'id="concern-character-count"',
            'data-requires-input',
        ], false)
        ->assertSee('maxlength="'.ZenConsultation::CONCERN_MAX_LENGTH.'"', false)
        ->assertSee('<span data-character-count>0</span> / '.ZenConsultation::CONCERN_MAX_LENGTH, false);
});

test('the old consultation form url redirects to the home page and keeps flashed messages', function () {
    $this->withSession(['_flash' => ['old' => ['consultation_rate_limited'], 'new' => []], 'consultation_rate_limited' => '別の相談に回答中です。'])
        ->get(route('zen'))
        ->assertRedirect(route('home'));

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('別の相談に回答中です。');
});

test('the consultation form offers the configured hint chips', function () {
    config(['zen.concern_hints' => ['眠れない夜が続いている']]);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('data-concern-hint="眠れない夜が続いている"', false)
        ->assertDontSee('data-concern-hint="仕事に疲れてしまった"', false);
});

test('concerns longer than the shared maximum length are rejected', function () {
    $this->post(route('zen.respond'), ['concern' => str_repeat('あ', ZenConsultation::CONCERN_MAX_LENGTH + 1)])
        ->assertSessionHasErrors('concern');
});

test('premium members may write a longer concern than everyone else', function () {
    $premiumMember = User::factory()->create();
    $premiumMember->forceFill(['plan' => User::PLAN_PREMIUM])->save();
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '仕事']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '静かな答えです。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"summary":"要約です。"}']]]]),
    ]);
    $longConcern = str_repeat('あ', ZenConsultation::PREMIUM_CONCERN_MAX_LENGTH);

    $this->actingAs($premiumMember)
        ->get(route('home'))
        ->assertOk()
        ->assertSee('maxlength="'.ZenConsultation::PREMIUM_CONCERN_MAX_LENGTH.'"', false)
        ->assertSee('<span data-character-count>0</span> / '.ZenConsultation::PREMIUM_CONCERN_MAX_LENGTH, false);

    $this->post(route('zen.respond'), ['concern' => $longConcern])->assertRedirect()->assertSessionHasNoErrors();
    expect($premiumMember->zenConsultations()->sole()->concern)->toBe($longConcern);

    $this->post(route('zen.respond'), ['concern' => $longConcern.'あ'])->assertSessionHasErrors('concern');

    $this->actingAs(User::factory()->create())
        ->post(route('zen.respond'), ['concern' => str_repeat('あ', ZenConsultation::CONCERN_MAX_LENGTH + 1)])
        ->assertSessionHasErrors('concern');
});

test('the home page shows a member the one thing to try from their latest consultation', function () {
    $user = User::factory()->create();
    $user->zenConsultations()->create(['concern' => '古い相談', 'response' => '回答です。', 'daily_action' => '古いひとつ'])
        ->forceFill(['created_at' => now()->subDays(2)])->save();
    $latest = $user->zenConsultations()->create(['concern' => '新しい相談', 'response' => '回答です。', 'daily_action' => '寝る前に深呼吸を三回する']);

    $this->actingAs($user)
        ->get(route('home'))
        ->assertOk()
        ->assertSee('前回のひとつ')
        ->assertSee('寝る前に深呼吸を三回する')
        ->assertSee('href="'.route('consultations.show', $latest->id).'"', false)
        ->assertDontSee('古いひとつ');
});

test('the home page shows no reminder when the latest consultation has nothing to try', function () {
    $user = User::factory()->create();
    $user->zenConsultations()->create(['concern' => '古い相談', 'response' => '回答です。', 'daily_action' => '古いひとつ'])
        ->forceFill(['created_at' => now()->subDays(2)])->save();
    $user->zenConsultations()->create(['concern' => '新しい相談', 'response' => '回答です。']);

    $this->actingAs($user)->get(route('home'))->assertOk()->assertDontSee('前回のひとつ');
    auth()->logout();
    $this->get(route('home'))->assertOk()->assertDontSee('前回のひとつ');
});

test('the home page sets the form aside once no consultations are left', function () {
    $user = User::factory()->create();
    app(ConsultationCreditService::class)->consume($user);

    $this->actingAs($user)
        ->get(route('home'))
        ->assertOk()
        ->assertSeeInOrder(['class="credit-panel"', '<textarea'], false)
        ->assertSee('data-concern-draft', false)
        ->assertSee(' disabled', false)
        ->assertDontSee('data-concern-hint', false)
        ->assertDontSee('data-requires-input', false);
});

test('a guest is told on the result page that signing up keeps the consultation', function () {
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '静かな答えです。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"要約です。"}']]]]),
    ]);

    $this->followingRedirects()
        ->post(route('zen.respond'), ['concern' => '仕事に迷っています'])
        ->assertOk()
        ->assertSee('data-clear-concern-draft', false)
        ->assertSee('会員登録またはログインをすると、この相談が記録に残ります。')
        ->assertSee('href="'.route('register').'"', false);

    $this->actingAs(User::factory()->create(['purchased_credits' => 5]))
        ->get(route('home'))
        ->assertDontSee('会員登録またはログインをすると、この相談が記録に残ります。');
});

test('the history sidebar carries the date of each saved consultation for its headings', function () {
    $user = User::factory()->create();
    $consultation = $user->zenConsultations()->create(['concern' => '家族のこと', 'response' => '回答です。']);

    $this->actingAs($user)
        ->get(route('home'))
        ->assertOk()
        ->assertSee('data-group-today="今日"', false)
        ->assertSee('data-created-at="'.$consultation->created_at->toIso8601String().'"', false);
});

test('the result page offers copy and share actions and leads to another consultation', function () {
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '静かな答えです。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"要約です。"}']]]]),
    ]);

    $response = $this->actingAs(User::factory()->create(['purchased_credits' => 5]))
        ->followingRedirects()
        ->post(route('zen.respond'), ['concern' => '仕事に迷っています'])
        ->assertOk();

    $response
        ->assertSeeInOrder([
            'data-copy-response="#consultation-copy"',
            'data-share-link',
            '記録に保存済み',
            'data-share-url-panel hidden',
            'value=""',
            'data-share-endpoint="'.route('consultations.share-link', $response->viewData('consultationId')).'"',
        ], false)
        ->assertSee('id="consultation-copy"', false)
        ->assertSeeInOrder([
            '<div class="result-actions">',
            '<a class="primary-action" href="'.route('home').'">',
            '<a class="text-link" href="'.route('home').'#history-sidebar">相談の記録を見る</a>',
        ], false);
});

test('an answered consultation redirects to its own page, so reloading never submits it again', function () {
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '静かな答えです。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"要約です。"}']]]]),
    ]);
    $user = User::factory()->create(['purchased_credits' => 5]);

    $this->actingAs($user)
        ->post(route('zen.respond'), ['concern' => '仕事に迷っています'])
        ->assertRedirect($consultationUrl = route('consultations.show', $user->zenConsultations()->sole()->id));

    $this->get($consultationUrl)
        ->assertOk()
        ->assertViewIs('zen-result')
        ->assertSee('静かな答えです。')
        ->assertSee('相談残り 5回');

    $this->get($consultationUrl)
        ->assertOk()
        ->assertViewIs('consultations.show')
        ->assertSee('静かな答えです。');

    OpenAI::assertSent(Chat::class, 2);
    expect($user->zenConsultations()->count())->toBe(1);
});

test('a guest consultation redirects to its page in the session', function () {
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '静かな答えです。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"要約です。"}']]]]),
    ]);

    $this->post(route('zen.respond'), ['concern' => '仕事に迷っています'])
        ->assertRedirect($consultationUrl = route('consultations.show', 'session-0'))
        ->assertSessionMissing('consultation_answered.concern');

    $this->get($consultationUrl)->assertOk()->assertViewIs('zen-result')->assertSee('静かな答えです。');
    $this->get($consultationUrl)->assertOk()->assertViewIs('consultations.show')->assertSee('静かな答えです。');

    OpenAI::assertSent(Chat::class, 2);
});

test('the saved consultation page uses the same share actions', function () {
    $user = User::factory()->create();
    $consultation = $user->zenConsultations()->create(['concern' => '家族のこと', 'response' => '回答です。']);

    $this->actingAs($user)
        ->get(route('consultations.show', $consultation->id))
        ->assertOk()
        ->assertSee('data-share-url-panel hidden', false)
        ->assertSee('data-share-link', false)
        ->assertSee('data-copy-response="#consultation-copy"', false)
        ->assertSee("const shareUrlInput = document.querySelector('#consultation-share-url');", false);
});

test('the result page does not lead with another consultation once credits are exhausted', function () {
    OpenAI::fake([
        CreateResponse::fake(['choices' => [['message' => ['content' => '静かな答えです。']]]]),
        CreateResponse::fake(['choices' => [['message' => ['content' => '{"topic":"仕事","summary":"要約です。"}']]]]),
    ]);

    $this->actingAs(User::factory()->create())
        ->followingRedirects()
        ->post(route('zen.respond'), ['concern' => '仕事に迷っています'])
        ->assertOk()
        ->assertSee('class="credit-panel"', false)
        ->assertDontSee('もう一度相談する');
});
