{{-- A member's look back over the last week or month. Expects $period and $review (null for plans without it). --}}

@extends('layouts.app')

@section('title', __('振り返り'))
@section('robots', 'noindex, nofollow, noarchive')
@section('main_class', 'content-page')

@section('content')
    <section class="content-panel review-panel">
        <p class="eyebrow">{{ __('LOOKING BACK') }}</p>
        <h1>{{ __('振り返り') }}</h1>

        @if ($review === null)
            <p class="page-description">{{ __('振り返りは、プレミアムプランでご利用いただけます。') }}</p>
            <ul class="review-offer">
                <li>{{ __('この1週間・1か月に、どんな主題の相談が多かったか') }}</li>
                <li>{{ __('受け取った禅語の一覧') }}</li>
                <li>{{ __('「今日のひとつ」をどれだけ試せたか') }}</li>
            </ul>
            <a class="text-link" href="{{ route('plans') }}">→ {{ __('料金・プランを見る') }}</a>
        @else
            <nav class="review-periods" aria-label="{{ __('振り返る期間') }}">
                @foreach (['week' => '過去7日間', 'month' => '過去30日間'] as $value => $label)
                    <a
                        class="review-period{{ $period === $value ? ' is-current' : '' }}"
                        href="{{ route('review', ['period' => $value]) }}"
                        @if ($period === $value) aria-current="page" @endif
                    >{{ __($label) }}</a>
                @endforeach
            </nav>

            @if ($review['total'] === 0)
                <p class="page-description">{{ __('この期間の相談の記録はありません。') }}</p>
                <a class="text-link" href="{{ route('home') }}">→ {{ __('禅師に相談する') }}</a>
            @else
                <p class="review-total">{{ __('この期間の相談：:count件', ['count' => $review['total']]) }}</p>

                <section class="review-section" aria-labelledby="review-topics-heading">
                    <h2 id="review-topics-heading">{{ __('相談の主題') }}</h2>
                    <ul class="review-topics">
                        @foreach ($review['topics'] as $topic)
                            <li class="review-topic">
                                <span class="review-topic-name">{{ __($topic['topic']) }}</span>
                                <span class="review-topic-bar" aria-hidden="true"><span style="width: {{ $topic['percent'] }}%"></span></span>
                                <span class="review-topic-count">{{ $topic['count'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>

                @if ($review['zengo']->isNotEmpty())
                    <section class="review-section" aria-labelledby="review-zengo-heading">
                        <h2 id="review-zengo-heading">{{ __('受け取った禅語') }}</h2>
                        <ul class="review-zengo">
                            @foreach ($review['zengo'] as $consultation)
                                <li>
                                    <a class="review-zengo-link" href="{{ route('consultations.show', $consultation->id) }}">
                                        <span class="review-zengo-text" lang="ja">{{ $consultation->zengo }}</span>
                                        <span class="review-zengo-reading" lang="ja">{{ $consultation->zengo_reading }}</span>
                                        <span class="review-zengo-meaning">{{ $consultation->zengo_meaning }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if ($review['actions']->isNotEmpty())
                    <section class="review-section" aria-labelledby="review-actions-heading">
                        <h2 id="review-actions-heading">{{ __('今日のひとつ') }}</h2>
                        <ul class="review-outcomes">
                            @foreach (App\Models\ZenConsultation::DAILY_ACTION_OUTCOMES as $value => $label)
                                <li>{{ __($label) }} <strong>{{ $review['outcomes'][$value] }}</strong></li>
                            @endforeach
                            <li>{{ __('まだ記録していない') }} <strong>{{ $review['unrecorded'] }}</strong></li>
                        </ul>
                        <ul class="review-actions">
                            @foreach ($review['actions'] as $consultation)
                                <li class="review-action">
                                    <a href="{{ route('consultations.show', $consultation->id) }}">{{ $consultation->daily_action }}</a>
                                    <span class="review-action-outcome{{ $consultation->daily_action_outcome === null ? ' is-unrecorded' : '' }}">{{ __(App\Models\ZenConsultation::DAILY_ACTION_OUTCOMES[$consultation->daily_action_outcome] ?? 'まだ記録していない') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @endif
        @endif

        <div class="content-actions review-back">
            <a class="text-link" href="{{ route('home') }}">→ {{ __('相談に戻る') }}</a>
        </div>
    </section>
@endsection
