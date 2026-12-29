{{-- Lets a member record how the one thing to try went, and change it later. Expects $consultationId and $outcome (nullable). --}}
<form class="daily-action-outcome" method="POST" action="{{ route('consultations.daily-action', $consultationId) }}">
    @csrf
    @method('PUT')
    <p class="daily-action-outcome-question">{{ filled($outcome ?? null) ? __('記録しました。あとから変更もできます。') : __('試してみて、いかがでしたか。') }}</p>
    <div class="daily-action-outcome-options" role="group" aria-label="{{ __('ひとつの結果を記録する') }}">
        @foreach (App\Models\ZenConsultation::DAILY_ACTION_OUTCOMES as $value => $label)
            <button
                class="daily-action-outcome-option{{ ($outcome ?? null) === $value ? ' is-selected' : '' }}"
                type="submit"
                name="outcome"
                value="{{ $value }}"
                aria-pressed="{{ ($outcome ?? null) === $value ? 'true' : 'false' }}"
            >{{ __($label) }}</button>
        @endforeach
    </div>
</form>
