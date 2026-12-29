<?php

use App\Models\User;
use App\Models\ZenConsultation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function reviewMember(string $plan): User
{
    $user = User::factory()->create();
    $user->forceFill(['plan' => $plan])->save();

    return $user;
}

function reviewedConsultation(User $user, int $daysAgo, array $attributes = []): ZenConsultation
{
    $consultation = $user->zenConsultations()->create([
        'concern' => '相談文です',
        'response' => '回答です。',
        'topic' => '仕事',
        'summary' => '要約です。',
        ...$attributes,
    ]);
    $consultation->forceFill(['created_at' => now()->subDays($daysAgo)->subHour()])->save();

    return $consultation;
}

test('a premium member looks back over the week: topics, sayings and the things to try', function () {
    $user = reviewMember(User::PLAN_PREMIUM);
    $withSaying = reviewedConsultation($user, 1, [
        'zengo' => '日日是好日', 'zengo_reading' => 'にちにち これ こうじつ', 'zengo_meaning' => 'どの日も良い日',
        'daily_action' => '好きな飲み物をゆっくり味わう。', 'daily_action_outcome' => 'done',
    ]);
    reviewedConsultation($user, 2, ['daily_action' => '窓を開けて深呼吸をする。']);
    reviewedConsultation($user, 3, ['topic' => '家族']);
    reviewedConsultation($user, 20, ['topic' => '健康', 'zengo' => '喫茶去', 'zengo_reading' => 'きっさこ', 'zengo_meaning' => 'お茶をどうぞ']);

    $this->actingAs($user)
        ->get(route('review'))
        ->assertOk()
        ->assertSee('noindex', false)
        ->assertSeeInOrder(['過去7日間', '過去30日間', 'この期間の相談：3件', '相談の主題', '仕事', '家族', '受け取った禅語', '日日是好日', '今日のひとつ', '好きな飲み物をゆっくり味わう。', '窓を開けて深呼吸をする。'])
        ->assertSee(route('consultations.show', $withSaying->id), false)
        ->assertDontSee('健康')
        ->assertDontSee('喫茶去')
        ->assertViewHas('review', fn (array $review): bool => $review['outcomes'] === ['done' => 1, 'not_done' => 0, 'other' => 0]
            && $review['unrecorded'] === 1
            && $review['topics'][0] === ['topic' => '仕事', 'count' => 2, 'percent' => 67]);
});

test('the month includes older consultations and an unknown period falls back to the week', function () {
    $user = reviewMember(User::PLAN_PREMIUM);
    reviewedConsultation($user, 1);
    reviewedConsultation($user, 20, ['topic' => '健康']);
    reviewedConsultation($user, 40, ['topic' => '家族']);

    $this->actingAs($user)
        ->get(route('review', ['period' => 'month']))
        ->assertOk()
        ->assertSee('この期間の相談：2件')
        ->assertSee('健康')
        ->assertDontSee('家族');

    $this->get(route('review', ['period' => 'year']))
        ->assertOk()
        ->assertSee('この期間の相談：1件');
});

test('a period without consultations says so', function () {
    $this->actingAs(reviewMember(User::PLAN_PREMIUM))
        ->get(route('review'))
        ->assertOk()
        ->assertSee('この期間の相談の記録はありません。');
});

test('other plans see what the review offers and none of their consultations', function (string $plan) {
    $user = reviewMember($plan);
    reviewedConsultation($user, 1, ['zengo' => '日日是好日', 'zengo_reading' => 'にちにち これ こうじつ', 'zengo_meaning' => 'どの日も良い日']);

    $this->actingAs($user)
        ->get(route('review'))
        ->assertOk()
        ->assertSee('振り返りは、プレミアムプランでご利用いただけます。')
        ->assertSee(route('plans'), false)
        ->assertDontSee('日日是好日')
        ->assertDontSee('この期間の相談：');
})->with([User::PLAN_FREE, User::PLAN_LITE]);

test('a member never sees another member\'s consultations in the review', function () {
    reviewedConsultation(reviewMember(User::PLAN_PREMIUM), 1, ['topic' => '健康']);

    $this->actingAs(reviewMember(User::PLAN_PREMIUM))
        ->get(route('review'))
        ->assertOk()
        ->assertDontSee('健康');
});

test('guests are sent to the login page and the plans page lists the review', function () {
    $this->get(route('review'))->assertRedirect(route('login'));

    $this->get(route('plans'))->assertOk()->assertSee('週・月ごとの振り返り');
    $this->get('/en/review')->assertRedirect();
});
