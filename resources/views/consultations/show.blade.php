@extends('layouts.app')

@section('title', __('相談の記録'))
@section('robots', 'noindex, nofollow, noarchive')
@section('main_class', 'content-page')
@section('history_sidebar', '1')

@section('content')
    @if (session('daily_action_recorded'))
        @include('partials.toast', ['message' => __('ひとつの結果を記録しました。')])
    @endif

    <article class="reading consultation-detail">
        <header class="reading-header">
            <div class="enso-disc">
                <img src="{{ App\Models\ZenConsultation::imageUrl($consultation['image_number'] ?? null) }}" alt="" width="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" height="{{ App\Models\ZenConsultation::IMAGE_SIZE }}" decoding="async" fetchpriority="high">
            </div>
            <div>
                <p class="eyebrow consultation-detail-eyebrow">YOUR REFLECTION</p>
                <h1 class="consultation-detail-title">{{ __('禅師からのことば') }}</h1>
                @if (($consultation['created_at'] ?? null) instanceof DateTimeInterface)
                    <p class="reading-date"><time datetime="{{ $consultation['created_at']->toIso8601String() }}" data-local-date>{{ $consultation['created_at']->format('Y/m/d') }}</time></p>
                @endif
            </div>
        </header>

        <section class="concern-block" aria-labelledby="concern-heading">
            <h2 class="concern-label" id="concern-heading">{{ __('あなたの思い') }}</h2>
            <p class="question-quote">{{ $consultation['concern'] }}</p>
        </section>

        @include('partials.consultation-zengo', ['zengo' => $consultation['zengo'] ?? null, 'zengoReading' => $consultation['zengo_reading'] ?? null, 'zengoMeaning' => $consultation['zengo_meaning'] ?? null])

        <section aria-labelledby="answer-heading">
            <h2 class="sr-only" id="answer-heading">{{ __('お答え') }}</h2>
            <div class="consultation-copy" id="consultation-copy">{!! app(App\Services\ConsultationResponseFormatter::class)->toHtml($consultation['response']) !!}</div>
        </section>

        @include('partials.consultation-daily-action', [
            'dailyAction' => $consultation['daily_action'] ?? null,
            'outcomeConsultationId' => ($canRecordDailyAction ?? false) ? $consultationId : null,
            'outcome' => $dailyActionOutcome ?? null,
        ])

        @include('partials.consultation-share', ['consultationId' => $consultationId])

        <div class="content-actions">
            <a class="text-link" href="{{ route('home') }}">{{ __('もう一度相談する') }}</a>
            @include('partials.consultation-follow-up')
            <form method="POST" action="{{ route('consultations.destroy', $consultationId) }}" data-delete-consultation-form>
                @csrf
                @method('DELETE')
                <button class="text-link" type="submit">{{ __('この記録を削除する') }}</button>
            </form>
        </div>
    </article>
@endsection

@push('page_end')
    <dialog class="confirm-dialog" data-delete-consultation-dialog aria-labelledby="delete-consultation-dialog-title">
        <h2 class="danger-title" id="delete-consultation-dialog-title">{{ __('この記録を削除する') }}</h2>
        <p>{{ __('この相談の記録を削除しますか？公開用URLも無効になります。') }}</p>
        <div class="confirm-dialog-actions">
            <button class="secondary-action" type="button" data-delete-consultation-cancel>{{ __('キャンセル') }}</button>
            <button class="danger-action" type="button" data-delete-consultation-confirm>{{ __('記録を削除する') }}</button>
        </div>
    </dialog>
@endpush
