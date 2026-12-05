<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @hasSection('robots')
        <meta name="robots" content="@yield('robots')">
    @endif
    @stack('meta')
    @php($siteName = e(__('心の庵')).' ZEN REFLECTIONS')
    @php($pageTitle = trim($__env->yieldContent('title')) !== '' ? trim($__env->yieldContent('title')).' | '.$siteName : $siteName)
    @php($pageDescription = trim($__env->yieldContent('description')) ?: e(__('AIとの対話を通じて、禅の考え方を手がかりに自分の心を見つめ直すための場所です。')))
    <title>{!! $pageTitle !!}</title>
    <meta name="description" content="{!! $pageDescription !!}">
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    @sectionMissing('robots')
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="{!! $siteName !!}">
        <meta property="og:title" content="{!! $pageTitle !!}">
        <meta property="og:description" content="{!! $pageDescription !!}">
        <meta property="og:url" content="{{ url()->current() }}">
        <meta property="og:image" content="{{ asset('images/logo.png') }}">
        <meta property="og:locale" content="{{ app()->isLocale('ja') ? 'ja_JP' : 'en_US' }}">
        <meta name="twitter:card" content="summary">
    @endif
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Shippori+Mincho:wght@500;700&family=Noto+Sans+JP:wght@400;500;700&display=swap">
    @vite(['resources/css/app.css'])
</head>
{{-- Members always get the history sidebar; guests get it once they have consulted in this session. --}}
@php($hasSidebarHistory = auth()->check() ? auth()->user()->hasVerifiedEmail() : app(App\Services\ConsultationSidebarHistory::class)->sessionConsultations(request()) !== [])
@php($showHistorySidebar = $__env->hasSection('history_sidebar') && $hasSidebarHistory)
@php($bodyClass = trim($__env->yieldContent('body_class').($showHistorySidebar ? ' has-history-sidebar' : '')))
<body @if ($bodyClass !== '')class="{{ $bodyClass }}"@endif>
    @if ($showHistorySidebar)
        {{-- Restores the collapsed desktop sidebar before the first paint, so it does not flash open. --}}
        <script>
            try {
                if (window.localStorage.getItem('history-sidebar-collapsed') === '1') {
                    document.body.classList.add('history-sidebar-collapsed');
                }
            } catch {}
        </script>
        @include('partials.history-sidebar')
    @endif
    <div class="page-frame">
        @section('header')
            @include('partials.site-header')
        @show

        <main class="{{ trim('page-content '.$__env->yieldContent('main_class')) }}">
            @yield('content')
        </main>

        @include('partials.site-footer')
    </div>
    @stack('page_end')
</body>
</html>
