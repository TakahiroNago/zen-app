{{-- Continuing a consultation is a premium feature. Expects $followUp ('available', 'upsell' or null) and $consultationId. --}}
@if (($followUp ?? null) === 'available')
    <a class="text-link" href="{{ route('home', ['follow' => $consultationId]) }}">{{ __('この相談の続きを話す') }}</a>
@elseif (($followUp ?? null) === 'upsell')
    <a class="text-link" href="{{ route('plans') }}">{{ __('プレミアムプランでは、この相談の続きを話せます') }}</a>
@endif
