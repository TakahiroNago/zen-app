<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ZenConsultation;
use App\Services\ConsultationDeletionService;
use App\Services\ConsultationHighlights;
use App\Services\ConsultationSearch;
use App\Services\ConsultationSidebarHistory;
use App\Services\PublicConsultationShareService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoDetectionUnavailable;

class ConsultationHistoryController extends Controller
{
    /**
     * Returns one page of the sidebar history, loaded as the user scrolls.
     */
    public function sidebar(Request $request, ConsultationSidebarHistory $sidebarHistory): JsonResponse
    {
        $offset = (int) ($request->validate([
            'offset' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ])['offset'] ?? 0);
        $page = $sidebarHistory->page($request->user(), $offset);

        return response()->json([
            'items' => $page['consultations']->map(fn (ZenConsultation $consultation): array => [
                'concern' => $consultation->concern,
                'url' => route('consultations.show', $consultation->id),
                'created_at' => $consultation->created_at->toIso8601String(),
            ]),
            'next_offset' => $page['nextOffset'],
            'limited_by_plan' => $page['limitedByPlan'],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Searches the member's own history. The search text comes in the request body so that it does
     * not end up in URLs or access logs.
     */
    public function search(Request $request, ConsultationSearch $consultationSearch): JsonResponse
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'max:'.ConsultationSearch::QUERY_MAX_LENGTH],
        ]);
        $result = $consultationSearch->search($request->user(), $validated['query']);

        return response()->json([
            'items' => $result['consultations']->map(fn (ZenConsultation $consultation): array => [
                'concern' => $consultation->concern,
                'url' => route('consultations.show', $consultation->id),
                'created_at' => $consultation->created_at->toIso8601String(),
            ]),
            'keyword_only' => $result['keywordOnly'],
            'complete' => $result['complete'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $consultation): View|RedirectResponse
    {
        if (preg_match('/^session-(\d+)$/', $consultation, $matches) === 1) {
            $sessionConsultation = $request->session()->get('zen_consultations.'.$matches[1]);
            abort_unless($this->isConsultation($sessionConsultation), 404);

            $consultationData = [
                'concern' => $sessionConsultation['concern'],
                'response' => $sessionConsultation['response'],
                'image_number' => $sessionConsultation['image_number'] ?? null,
                ...app(ConsultationHighlights::class)->fromStored($sessionConsultation),
            ];
            $followUp = 'upsell';
            $dailyActionOutcome = null;
        } else {
            $user = $request->user();

            if (! $user instanceof User) {
                return redirect()->route('login');
            }

            if (! $user->hasVerifiedEmail()) {
                return redirect()->route('verification.notice');
            }

            $savedConsultation = $this->visibleSavedConsultation($user, $consultation);
            $consultationData = $savedConsultation
                ->only(['concern', 'response', 'image_number', 'created_at', ...ConsultationHighlights::KEYS]);
            // Premium members can continue a consultation that has a summary to hand to the model.
            $followUp = match (true) {
                $user->plan !== User::PLAN_PREMIUM => 'upsell',
                $savedConsultation->summary !== null => 'available',
                default => null,
            };
            $dailyActionOutcome = $savedConsultation->daily_action_outcome;
        }

        // Right after a consultation is answered, its page is the reading with what remains to consult.
        // The flash lasts one request, so a reload shows the plain record.
        $answered = $request->session()->get('consultation_answered');
        if (is_array($answered) && ($answered['id'] ?? null) === $consultation) {
            return view('zen-result', [
                ...$consultationData,
                'consultationId' => $consultation,
                'creditsRemaining' => $answered['credits_remaining'] ?? null,
                'isGuest' => ! $request->user() instanceof User,
                'followUp' => $followUp,
            ]);
        }

        return view('consultations.show', [
            'consultation' => $consultationData,
            'consultationId' => $consultation,
            'followUp' => $followUp,
            // Only a saved consultation can carry a record of how its one thing to try went.
            'canRecordDailyAction' => $request->user() instanceof User && ctype_digit($consultation),
            'dailyActionOutcome' => $dailyActionOutcome,
        ]);
    }

    /**
     * Records how the one thing to try from a consultation went. The member can change it later.
     */
    public function recordDailyAction(Request $request, string $consultation): RedirectResponse
    {
        $validated = $request->validate([
            'outcome' => ['required', 'string', Rule::in(array_keys(ZenConsultation::DAILY_ACTION_OUTCOMES))],
        ]);
        abort_unless(ctype_digit($consultation), 404);

        $savedConsultation = $this->visibleSavedConsultation($request->user(), $consultation);
        abort_unless(filled($savedConsultation->daily_action), 404);

        $savedConsultation->forceFill([
            'daily_action_outcome' => $validated['outcome'],
            'daily_action_outcome_recorded_at' => now(),
        ])->save();

        return redirect()->back(fallback: route('home'))->with('daily_action_recorded', true);
    }

    /**
     * Issues (or returns the still active) public share URL when the owner explicitly asks to share.
     */
    public function share(Request $request, string $consultation, PublicConsultationShareService $shareService): JsonResponse
    {
        if (preg_match('/^session-(\d+)$/', $consultation, $matches) === 1) {
            $sessionKey = 'zen_consultations.'.$matches[1];
            $sessionConsultation = $request->session()->get($sessionKey);
            abort_unless($this->isConsultation($sessionConsultation), 404);

            try {
                $sharedConsultation = $shareService->shareSessionConsultation($sessionConsultation);
            } catch (PersonalInfoDetectionUnavailable $exception) {
                report($exception);

                // The concern could not be checked, so no public copy of it is made.
                return response()->json(['message' => __('公開用URLを作成できませんでした。時間をおいて再度お試しください。')], 503)
                    ->header('Cache-Control', 'private, no-store');
            }
            $request->session()->put($sessionKey, $sharedConsultation);
            $token = $sharedConsultation['share_token'];
        } else {
            $user = $request->user();
            abort_unless($user instanceof User && $user->hasVerifiedEmail(), 403);

            $token = $shareService->shareSavedConsultation($this->visibleSavedConsultation($user, $consultation));
        }

        return response()->json(['url' => route('consultations.share', ['token' => $token])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(
        Request $request,
        string $consultation,
        ConsultationDeletionService $deletionService,
        PublicConsultationShareService $shareService,
    ): RedirectResponse {
        if (preg_match('/^session-(\d+)$/', $consultation, $matches) === 1) {
            $this->revokeSessionShare($request->session()->pull('zen_consultations.'.$matches[1]), $shareService);
        } else {
            $user = $request->user();
            abort_unless($user instanceof User, 403);
            abort_unless(ctype_digit($consultation), 404);
            abort_if($deletionService->delete($user->zenConsultations()->whereKey($consultation)) === 0, 404);
        }

        return redirect()->route('home')->with('consultation_deleted', true);
    }

    /**
     * Finds a saved consultation within the history the user's plan can currently see.
     */
    private function visibleSavedConsultation(User $user, string $consultation): ZenConsultation
    {
        $consultations = $user->zenConsultations();
        if ($user->plan !== User::PLAN_PREMIUM) {
            $consultations->where('created_at', '>=', now()->subMonths(3));
        }

        $savedConsultation = $consultations->findOrFail($consultation);
        if ($user->plan === User::PLAN_FREE) {
            $newerConsultations = $user->zenConsultations()
                ->where(function ($query) use ($savedConsultation): void {
                    $query->where('created_at', '>', $savedConsultation->created_at)
                        ->orWhere(function ($query) use ($savedConsultation): void {
                            $query->where('created_at', $savedConsultation->created_at)
                                ->where('id', '>', $savedConsultation->id);
                        });
                })
                ->count();

            abort_if($newerConsultations >= 50, 404);
        }

        return $savedConsultation;
    }

    private function revokeSessionShare(mixed $sessionConsultation, PublicConsultationShareService $shareService): void
    {
        if (is_array($sessionConsultation) && is_string($sessionConsultation['share_token'] ?? null)) {
            $shareService->revoke($shareService->tokenHash($sessionConsultation['share_token']));
        }
    }

    private function isConsultation(mixed $consultation): bool
    {
        return is_array($consultation)
            && is_string($consultation['concern'] ?? null)
            && is_string($consultation['response'] ?? null);
    }
}
