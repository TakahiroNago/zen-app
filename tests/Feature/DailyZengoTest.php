<?php

use App\Models\User;
use App\Services\DailyZengo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the daily saying page shows the saying of the day to guests without using a consultation', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-15 12:00', 'Asia/Tokyo'));
    app()->setLocale('ja');
    $saying = app(DailyZengo::class)->forDate(CarbonImmutable::parse('2027-01-15', 'Asia/Tokyo'));

    $this->get('/ja/daily-zengo')
        ->assertOk()
        ->assertSeeInOrder(['日めくり禅語', '2027年1月15日', $saying['text'], $saying['reading'], $saying['meaning'], $saying['note']])
        ->assertDontSee($saying['romaji'])
        ->assertDontSee('noindex');
});

test('the English page shows the romanized reading and the English meaning', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-15 12:00', 'Asia/Tokyo'));

    app()->setLocale('en');
    $saying = app(DailyZengo::class)->forDate(CarbonImmutable::parse('2027-01-15', 'Asia/Tokyo'));

    $this->get('/en/daily-zengo')
        ->assertOk()
        ->assertSeeInOrder(['Daily Zen saying', 'January 15, 2027', $saying['text'], $saying['romaji'], $saying['meaning'], $saying['note']]);
});

test('the saying changes at midnight in Japan and each day gets the next one', function () {
    $dailyZengo = app(DailyZengo::class);
    $count = count(config('zengo'));

    $texts = [];
    for ($day = 0; $day < $count; $day++) {
        $texts[] = $dailyZengo->forDate(CarbonImmutable::parse('2027-01-01', 'Asia/Tokyo')->addDays($day))['text'];
    }
    expect(array_unique($texts))->toHaveCount($count)
        ->and($dailyZengo->forDate(CarbonImmutable::parse('2027-01-01', 'Asia/Tokyo')->addDays($count))['text'])->toBe($texts[0]);

    // 23:30 on the 14th in UTC is already the 15th in Japan.
    $this->travelTo(CarbonImmutable::parse('2027-01-14 23:30', 'UTC'));
    expect($dailyZengo->today()['text'])
        ->toBe($dailyZengo->forDate(CarbonImmutable::parse('2027-01-15', 'Asia/Tokyo'))['text']);
});

test('every saying has all of its parts in both languages', function () {
    foreach (config('zengo') as $saying) {
        expect($saying)->toHaveKeys(['text', 'reading', 'romaji', 'meaning', 'note'])
            ->and($saying['meaning'])->toHaveCount(2)
            ->and($saying['note'])->toHaveCount(2);
        foreach ([$saying['text'], $saying['reading'], $saying['romaji'], ...$saying['meaning'], ...$saying['note']] as $part) {
            expect($part)->toBeString()->not->toBeEmpty();
        }
    }

    expect(array_unique(array_column(config('zengo'), 'text')))->toHaveCount(count(config('zengo')));
});

test('the home page and the footer lead to the daily saying', function () {
    $saying = app(DailyZengo::class)->today();

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('daily-zengo-teaser', false)
        ->assertSee($saying['text'])
        ->assertSee(route('daily-zengo'), false);

    $this->actingAs(User::factory()->create())
        ->get(route('plans'))
        ->assertOk()
        ->assertSee(route('daily-zengo'), false);
});
