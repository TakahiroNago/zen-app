{{-- The Zen saying of the day. Open to everyone and uses no consultation. --}}

@extends('layouts.app')

@section('title', __('日めくり禅語'))
@section('description', __('毎日ひとつ、禅のことばとその意味をお届けします。'))
@section('main_class', 'content-page')

@section('content')
    <article class="content-panel daily-zengo-panel">
        <p class="eyebrow">{{ __('DAILY ZEN SAYING') }}</p>
        <h1>{{ __('日めくり禅語') }}</h1>
        <p class="reading-date">
            <time datetime="{{ $saying['date']->toDateString() }}">{{ $saying['date']->format(app()->isLocale('ja') ? 'Y年n月j日' : 'F j, Y') }}</time>
        </p>

        <figure class="zengo-block daily-zengo-block">
            <blockquote class="zengo-text" lang="ja">{{ $saying['text'] }}</blockquote>
            <figcaption class="zengo-caption">
                <span class="zengo-reading" lang="ja">{{ $saying['reading'] }}</span>
                @unless (app()->isLocale('ja'))
                    <span class="zengo-reading">{{ $saying['romaji'] }}</span>
                @endunless
                <span class="zengo-meaning">{{ $saying['meaning'] }}</span>
            </figcaption>
        </figure>

        <p class="daily-zengo-note">{{ $saying['note'] }}</p>

        <p class="page-description">{{ __('ことばは毎日入れ替わります。相談の回数は使いません。') }}</p>

        <div class="content-actions">
            <a class="text-link" href="{{ route('home') }}">→ {{ __('このことばを手がかりに、禅師に相談する') }}</a>
        </div>
    </article>
@endsection
