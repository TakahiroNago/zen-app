{{-- Home page with the consultation form. --}}

@extends('layouts.app')

@section('body_class', 'welcome-page')
@section('history_sidebar', '1')

@php
    $canConsult = auth()->check()
        ? ($creditSummary['unlimited'] || $creditSummary['total'] > 0)
        : $guestCredits > 0;
@endphp

@section('content')
    <section class="home-panel">
        @if (session('status') === 'email-verified')
            @include('partials.toast', ['message' => __('メールアドレスを確認しました。')])
        @elseif (session('consultation_deleted'))
            @include('partials.toast', ['message' => __('相談の記録を削除しました。')])
        @endif
        @if (session('daily_action_recorded'))
            @include('partials.toast', ['message' => __('ひとつの結果を記録しました。')])
        @endif
        @if (session('consultation_rate_limited'))
            @include('partials.toast', ['message' => session('consultation_rate_limited'), 'type' => 'error'])
        @endif

        <div class="home-copy">
            <div class="home-intro" data-reveal="eyebrow">
                <div class="enso-disc">
                    <img src="{{ App\Models\ZenConsultation::imageUrl($imageNumber) }}" alt="" width="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" height="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" decoding="async" fetchpriority="high">
                </div>
                <p class="eyebrow">{{ __('今日のあなたへ') }}</p>
            </div>
            <h1 class="welcome-title" data-reveal="title">{{ __('いま、心にあることを') }}<br>{{ __('聞かせてください') }}</h1>
            <p class="welcome-description" data-reveal="description">{{ __('禅の考え方をもとに、AI禅師があなたの思いに静かに向き合います。') }}</p>

            <div data-reveal="action">
                @auth
                    @if ($canConsult && session('credit_exhausted'))
                        <a class="form-notice credit-notice credit-notice-link" href="{{ route('plans') }}" role="alert">
                            {{ session('credit_exhausted') }} {{ __('クレジット・プランを見る') }}
                        </a>
                    @endif
                @else
                    @if ($canConsult && session('credit_exhausted'))
                        <a class="form-notice credit-notice credit-notice-link" href="{{ route('register') }}" role="alert">
                            {{ session('credit_exhausted') }} {{ __('会員登録はこちら') }}
                        </a>
                    @endif
                @endauth

                <form class="question-form consultation-card" method="POST" action="{{ route('zen.respond') }}" data-consultation-form data-answer-stream>
                    @csrf
                    @unless ($canConsult)
                        @include('partials.credit-exhausted-notice', ['isGuest' => auth()->guest()])
                    @endunless
                    @if ($followUpConsultation ?? null)
                        <div class="form-notice follow-up-notice">
                            <input type="hidden" name="follow_up_of" value="{{ $followUpConsultation->id }}">
                            <p>{{ __('この相談の続きとして、禅師に話します。') }}</p>
                            <p class="follow-up-concern">{{ Str::limit($followUpConsultation->concern, 80) }}</p>
                            <a href="{{ route('home') }}">{{ __('続きにせず、新しく相談する') }}</a>
                        </div>
                    @endif
                    <label class="question-label" for="concern">{{ __('あなたの思い') }}</label>
                    <textarea
                        class="question-input question-auto-grow"
                        id="concern"
                        name="concern"
                        placeholder="{{ __('例：新しい一歩を踏み出すのが怖いです。') }}"
                        rows="4"
                        maxlength="{{ $concernMaxLength }}"
                        aria-describedby="concern-privacy-note concern-character-count"
                        data-auto-grow
                        data-submit-shortcut
                        data-concern-input
                        data-concern-draft
                        data-character-count-target="concern-character-count"
                        required
                        @disabled(! $canConsult)
                    >{{ old('concern', $concernInput ?? '') }}</textarea>
                    <div class="question-meta">
                        <p class="question-privacy-note" id="concern-privacy-note">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                            <span>{{ __('名前や連絡先など、個人が特定できる情報は書かないでください') }}</span>
                        </p>
                        <p class="question-character-count" id="concern-character-count">
                            <span data-character-count>{{ mb_strlen((string) old('concern', $concernInput ?? '')) }}</span> / {{ $concernMaxLength }}
                        </p>
                    </div>
                    @error('concern')
                        <p class="form-error" role="alert">{{ $message }}</p>
                    @enderror
                    @if (($personalInfoSegments ?? []) !== [])
                        <div class="personal-info-preview">
                            <p class="personal-info-preview-label">{{ __('個人情報と思われる箇所') }}</p>
                            {{-- Built as one string so that no whitespace is added to the text; every part is escaped. --}}
                            @php
                                $markedConcern = collect($personalInfoSegments)
                                    ->map(fn (array $segment): string => $segment['label'] === null
                                        ? e($segment['text'])
                                        : '<mark class="personal-info-mark" title="'.e($segment['label']).'">'.e($segment['text']).'<span class="sr-only">（'.e($segment['label']).'）</span></mark>')
                                    ->implode('');
                            @endphp
                            <p class="question-quote">{!! $markedConcern !!}</p>
                        </div>
                    @endif
                    @if (($personalInfoDetected ?? false) || old('confirm_personal_info'))
                        <label class="form-notice">
                            <input type="checkbox" name="confirm_personal_info" value="1" @checked(old('confirm_personal_info'))>
                            {{ __('個人情報が含まれていることを理解したうえで、このまま送信する（共有URLでは相談文が非表示になります）') }}
                        </label>
                    @endif
                    @if ($canConsult && config('zen.concern_hints'))
                        <div class="concern-hints" role="group" aria-labelledby="concern-hints-label">
                            <span class="concern-hints-label" id="concern-hints-label">{{ __('ヒント') }}</span>
                            @foreach (config('zen.concern_hints') as $hint)
                                <button class="concern-hint" type="button" data-concern-hint="{{ __($hint) }}">{{ __($hint) }}</button>
                            @endforeach
                        </div>
                    @endif
                    @if ($canConsult)
                        <div class="question-submit-bar">
                            <button class="primary-action" type="submit" data-requires-input data-submitting-label="{{ __('読み解いています...') }}">
                                <span class="loading-spinner" aria-hidden="true"></span>
                                <span class="submit-label">{{ __('禅師に相談する') }}</span>
                                <svg class="action-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                            </button>
                        </div>
                        @guest
                            <p class="credit-summary">{{ app()->isLocale('ja') ? __('無料体験の残り').' '.$guestCredits.'回' : __('無料体験の残り: :count回', ['count' => $guestCredits]) }}</p>
                        @endguest
                    @endif
                </form>

                @if ($anonymizedConcern ?? null)
                    <form class="question-form consultation-card" method="POST" action="{{ route('zen.respond') }}" data-consultation-form data-answer-stream>
                        @csrf
                        <p class="form-notice">{{ __('個人情報と思われる部分を伏せた内容で相談できます。内容をご確認ください。') }}</p>
                        <p class="question-quote">{{ $anonymizedConcern }}</p>
                        <input type="hidden" name="concern" value="{{ $anonymizedConcern }}">
                        @if ($followUpConsultation ?? null)
                            <input type="hidden" name="follow_up_of" value="{{ $followUpConsultation->id }}">
                        @endif
                        <button class="primary-action" type="submit" data-submitting-label="{{ __('読み解いています...') }}">
                            <span class="loading-spinner" aria-hidden="true"></span>
                            <span class="submit-label">{{ __('この内容で相談する') }}</span>
                            <svg class="action-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                        </button>
                    </form>
                @endif

                @if ($lastDailyAction ?? null)
                    <section class="daily-action last-daily-action" aria-labelledby="last-daily-action-heading">
                        <span class="daily-action-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3c3 3 5 6 5 9a5 5 0 0 1-10 0c0-3 2-6 5-9z"/><path d="M12 21v-6"/></svg>
                        </span>
                        <div class="daily-action-copy">
                            <h2 class="daily-action-label" id="last-daily-action-heading">{{ __('前回のひとつ') }}</h2>
                            <p class="daily-action-text">{{ $lastDailyAction['text'] }}</p>
                            @include('partials.daily-action-outcome', ['consultationId' => $lastDailyAction['id'], 'outcome' => $lastDailyAction['outcome']])
                            <p class="last-daily-action-note">
                                <a href="{{ route('consultations.show', $lastDailyAction['id']) }}">{{ __('前回のことばを読み返す') }}</a>
                            </p>
                        </div>
                    </section>
                @endif

                <a class="daily-zengo-teaser" href="{{ route('daily-zengo') }}">
                    <span class="daily-zengo-teaser-label">{{ __('日めくり禅語') }}</span>
                    <span class="daily-zengo-teaser-text" lang="ja">{{ $dailyZengo['text'] }}</span>
                    <span class="daily-zengo-teaser-meaning">{{ $dailyZengo['meaning'] }}</span>
                </a>
            </div>
        </div>

        {{-- Covers the page while a consultation is being answered; app.js shows it on submit. --}}
        <div class="consultation-waiting" aria-hidden="true" data-consultation-waiting hidden>
            <div class="enso-disc consultation-waiting-enso">
                <img src="{{ App\Models\ZenConsultation::imageUrl($imageNumber) }}" alt="" width="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" height="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" decoding="async">
            </div>
            <p class="consultation-waiting-title">{{ __('禅師があなたの思いを読み解いています') }}</p>
            <p class="consultation-waiting-note">{{ __('ゆっくり息を吸って、吐いて。そのまましばらくお待ちください。') }}</p>
        </div>
        <p class="sr-only" role="status" data-consultation-waiting-status data-message="{{ __('禅師があなたの思いを読み解いています') }}"></p>
    </section>

    {{-- Shown by the page script while the answer arrives; the page of the consultation follows it. --}}
    <template data-answer-stream-template>
        <article class="reading" aria-busy="true">
            <header class="reading-header">
                <div class="enso-disc">
                    <img src="{{ App\Models\ZenConsultation::imageUrl($imageNumber) }}" alt="" width="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" height="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" decoding="async">
                </div>
                <div>
                    <p class="eyebrow">WORDS FOR YOU</p>
                    <h1 class="result-heading">{{ __('禅師からのことば') }}</h1>
                </div>
            </header>

            <section class="concern-block" aria-labelledby="answer-stream-concern-heading">
                <h2 class="concern-label" id="answer-stream-concern-heading">{{ __('あなたの思い') }}</h2>
                <p class="question-quote" data-answer-stream-concern></p>
            </section>

            <section aria-labelledby="answer-stream-heading">
                <h2 class="sr-only" id="answer-stream-heading">{{ __('お答え') }}</h2>
                <div class="consultation-copy" data-answer-stream-copy></div>
            </section>

            <p class="answer-stream-status" role="status" data-answer-stream-status data-interrupted-message="{{ __('接続が途中で切れました。回答は相談の記録から確認できます。') }}">
                <span class="loading-spinner" aria-hidden="true"></span>
                <span data-answer-stream-status-text>{{ __('読み解いています...') }}</span>
            </p>
            <a class="text-link" href="{{ route('home') }}" data-answer-stream-home hidden>{{ __('もう一度相談する') }}</a>
        </article>
    </template>
@endsection
