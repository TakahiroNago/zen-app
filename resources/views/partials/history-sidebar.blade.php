{{-- Consultation history sidebar: collapsible on desktop, a drawer opened from the header on smaller screens. --}}

@php
    $sidebarHistoryService = app(App\Services\ConsultationSidebarHistory::class);
    if (auth()->check()) {
        $sidebarHistory = $sidebarHistoryService->page(auth()->user());
        $sidebarConsultations = $sidebarHistory['consultations']
            ->map(fn (App\Models\ZenConsultation $consultation): array => ['id' => (string) $consultation->id, 'concern' => $consultation->concern])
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

    <h2 class="history-sidebar-heading">{{ __('相談の記録') }}</h2>

    <div class="history-sidebar-scroll" data-history-sidebar-scroll>
        @if ($sidebarConsultations === [])
            <p class="history-sidebar-empty">{{ __('まだ相談の記録がありません。') }}</p>
        @else
            <ul class="history-sidebar-list" data-history-sidebar-list>
                @foreach ($sidebarConsultations as $consultation)
                    <li>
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
