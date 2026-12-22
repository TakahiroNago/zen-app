<?php

use App\Models\User;
use App\Models\ZenConsultation;
use App\Services\ConsultationSidebarHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function sidebarConsultation(User $user, string $concern, ?DateTimeInterface $createdAt = null): ZenConsultation
{
    $consultation = $user->zenConsultations()->create(['concern' => $concern, 'response' => '回答です。']);
    if ($createdAt !== null) {
        $consultation->forceFill(['created_at' => $createdAt])->saveQuietly();
    }

    return $consultation;
}

test('a signed-in user sees recent consultations in the home page sidebar', function () {
    $user = User::factory()->create();
    $older = sidebarConsultation($user, '古い相談', now()->subDay());
    $newer = sidebarConsultation($user, '新しい相談ごと');
    sidebarConsultation(User::factory()->create(), '他人の相談');

    $this->actingAs($user)
        ->get(route('home', ['locale' => 'ja']))
        ->assertOk()
        ->assertSee('has-history-sidebar', false)
        ->assertSee('data-history-sidebar-toggle', false)
        ->assertSee('data-history-sidebar-close', false)
        ->assertSee("localStorage.getItem('history-sidebar-collapsed')", false)
        ->assertSeeInOrder([
            'href="'.route('consultations.show', $newer->id).'"',
            'href="'.route('consultations.show', $older->id).'"',
        ], false)
        ->assertDontSee('他人の相談')
        ->assertDontSee('data-history-sidebar-more', false);
});

test('guests see the consultations of their session in the sidebar', function () {
    $this->get(route('home', ['locale' => 'ja']))
        ->assertOk()
        ->assertDontSee('data-history-sidebar', false);

    $this->withSession(['zen_consultations' => [
        ['concern' => '最初の相談', 'response' => '回答です。'],
        ['concern' => '次の相談', 'response' => '回答です。'],
    ]])
        ->get(route('consultations.show', ['locale' => 'ja', 'consultation' => 'session-0']))
        ->assertOk()
        ->assertSee('data-history-sidebar-toggle', false)
        ->assertSeeInOrder([
            'href="'.route('consultations.show', 'session-1').'"',
            'href="'.route('consultations.show', 'session-0').'"',
            'aria-current="page"',
        ], false)
        ->assertDontSee('data-history-sidebar-limit', false);
});

test('the sidebar marks the consultation being viewed', function () {
    $user = User::factory()->create();
    $consultation = sidebarConsultation($user, '家族のこと');

    $this->actingAs($user)
        ->get(route('consultations.show', $consultation->id))
        ->assertOk()
        ->assertSeeInOrder(['href="'.route('consultations.show', $consultation->id).'"', 'aria-current="page"'], false);
});

test('older consultations are loaded page by page', function () {
    $user = User::factory()->create(['plan' => User::PLAN_PREMIUM]);
    $total = ConsultationSidebarHistory::PER_PAGE + 2;
    foreach (range(1, $total) as $number) {
        sidebarConsultation($user, '相談'.$number, now()->subMinutes($total - $number));
    }

    $this->actingAs($user)
        ->get(route('home', ['locale' => 'ja']))
        ->assertOk()
        ->assertSee('data-next-offset="'.ConsultationSidebarHistory::PER_PAGE.'"', false)
        ->assertSee('相談'.$total)
        ->assertDontSee('>相談2<', false);

    $this->actingAs($user)
        ->getJson(route('consultations.sidebar', ['locale' => 'ja', 'offset' => ConsultationSidebarHistory::PER_PAGE]))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonCount(2, 'items')
        ->assertJsonPath('items.0.concern', '相談2')
        ->assertJsonPath('items.0.created_at', fn (mixed $createdAt): bool => is_string($createdAt) && strtotime($createdAt) !== false)
        ->assertJsonPath('items.1.concern', '相談1')
        ->assertJsonPath('next_offset', null)
        ->assertJsonPath('limited_by_plan', false);
});

test('the sidebar history endpoint requires a verified account', function () {
    $this->getJson(route('consultations.sidebar', ['locale' => 'ja']))->assertUnauthorized();

    $this->actingAs(User::factory()->unverified()->create())
        ->getJson(route('consultations.sidebar', ['locale' => 'ja']))
        ->assertForbidden();
});
