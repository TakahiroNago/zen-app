{{-- Consultation history sidebar: collapsible on desktop, a drawer opened from the header on smaller screens. --}}

@php
    $sidebarHistoryService = app(App\Services\ConsultationSidebarHistory::class);
    if (auth()->check()) {
        $sidebarHistory = $sidebarHistoryService->page(auth()->user());
        $sidebarConsultations = $sidebarHistory['consultations']
            ->map(fn (App\Models\ZenConsultation $consultation): array => ['id' => (string) $consultation->id, 'concern' => $consultation->concern, 'created_at' => $consultation->created_at?->toIso8601String()])
            ->all();
    } else {
        $sidebarHistory = ['nextOffset' => null, 'limitedByPlan' => false];
        $sidebarConsultations = $sidebarHistoryService->sessionConsultations(request());
    }
    $currentConsultationId = (string) request()->route('consultation');
@endphp

<aside class="history-sidebar" id="history-sidebar" aria-label="{{ __('相談の記録') }}" data-history-sidebar>
    <div class="history-sidebar-top">
        <a class="history-sidebar-new" href="{{ route('home') }}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            {{ __('新しい相談') }}
        </a>
        <button class="history-sidebar-close" type="button" aria-label="{{ __('相談の記録を閉じる') }}" data-history-sidebar-close>
            <svg class="history-sidebar-close-icon-panel" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M9 4v16"/></svg>
            <svg class="history-sidebar-close-icon-drawer" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
        </button>
    </div>

    @auth
        <a class="history-sidebar-review" href="{{ route('review') }}">{{ __('振り返り') }}</a>
    @endauth

    <h2 class="history-sidebar-heading">{{ __('相談の記録') }}</h2>

    @if (auth()->check() && $sidebarConsultations !== [])
        <form
            class="history-search"
            method="POST"
            action="{{ route('consultations.search') }}"
            role="search"
            data-history-search
            data-empty-message="{{ __('見つかりませんでした。別の言葉でお試しください。') }}"
            data-count-message="{{ __('検索結果：:count件') }}"
            data-keyword-only-message="{{ __('現在、意味の近い相談は検索できません。言葉が一致する相談だけを表示しています。') }}"
            data-incomplete-message="{{ __('古い相談の一部はまだ検索の準備中です。もう一度検索すると、続きが対象になります。') }}"
            data-limited-message="{{ __('検索の回数が上限に達しました。時間をおいてから再度お試しください。') }}"
            data-error-message="{{ __('検索できませんでした。時間をおいて再度お試しください。') }}"
        >
            @csrf
            <input
                class="history-search-input"
                type="search"
                name="query"
                maxlength="{{ App\Services\ConsultationSearch::QUERY_MAX_LENGTH }}"
                placeholder="{{ __('記録を検索') }}"
                aria-label="{{ __('相談の記録を検索') }}"
                autocomplete="off"
                enterkeyhint="search"
                required
            >
        </form>

        <div class="history-sidebar-scroll" data-history-search-results hidden>
            <p class="history-search-status" role="status" data-history-search-status></p>
            <ul class="history-sidebar-list" data-history-search-list></ul>
        </div>
    @endif

    <div class="history-sidebar-scroll" data-history-sidebar-scroll>
        @if ($sidebarConsultations === [])
            <p class="history-sidebar-empty">{{ __('まだ相談の記録がありません。') }}</p>
        @else
            {{-- app.js adds a heading where the dates move from today to the last seven days to earlier. --}}
            <ul
                class="history-sidebar-list"
                data-history-sidebar-list
                data-group-today="{{ __('今日') }}"
                data-group-week="{{ __('過去7日間') }}"
                data-group-earlier="{{ __('それ以前') }}"
            >
                @foreach ($sidebarConsultations as $consultation)
                    <li @if ($consultation['created_at'] ?? null) data-created-at="{{ $consultation['created_at'] }}" @endif>
                        <a
                            class="history-sidebar-link"
                            href="{{ route('consultations.show', $consultation['id']) }}"
                            @if ($consultation['id'] === $currentConsultationId) aria-current="page" @endif
                        >{{ $consultation['concern'] }}</a>
                    </li>
                @endforeach
            </ul>
            @if ($sidebarHistory['nextOffset'] !== null)
                <div
                    class="history-sidebar-more"
                    data-history-sidebar-more
                    data-url="{{ route('consultations.sidebar') }}"
                    data-next-offset="{{ $sidebarHistory['nextOffset'] }}"
                >
                    <span class="history-sidebar-spinner" aria-hidden="true"></span>
                </div>
            @endif
            @auth
                <p class="history-sidebar-limit" data-history-sidebar-limit{{ $sidebarHistory['limitedByPlan'] ? '' : ' hidden' }}>
                    {{ __('無料会員の履歴表示は直近3か月の50件までです。有料プランで、より多くの履歴を確認できます。') }}
                    <a href="{{ route('plans') }}">{{ __('有料プランを見る') }}</a>
                </p>
            @endauth
        @endif
    </div>
</aside>
<div class="history-sidebar-backdrop" data-history-sidebar-close></div>
