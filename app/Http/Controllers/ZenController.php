<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ZenConsultation;
use App\Services\ConsultationAi;
use App\Services\ConsultationCreditService;
use App\Services\ConsultationUsageLimiter;
use App\Services\PersonalInfoDetector;
use App\Services\PromptLeakDetector;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoDetectionUnavailable;
use TakahiroNago\AppFoundation\Services\GuestTrialCreditService;
use Throwable;

class ZenController extends Controller
{
    private const GUEST_DEVICE_COOKIE = 'guest_trial_device';

    private const PREMIUM_DAILY_LIMIT = 1000;

    private const RESPONSE_LOCK_TTL_SECONDS = 300;

    public function index(
        Request $request,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
    ): View {
        return view('welcome', $this->consultationFormData($request, $creditService, $guestTrialCreditService));
    }

    public function respond(
        Request $request,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        PersonalInfoDetector $personalInfoDetector,
        ConsultationUsageLimiter $usageLimiter,
        ConsultationAi $consultationAi,
    ): View|RedirectResponse|Response {
        $validated = $request->validate([
            'concern' => [
                'required',
                'string',
                'max:'.ZenConsultation::CONCERN_MAX_LENGTH,
            ],
            'confirm_personal_info' => ['nullable', 'boolean'],
        ]);
        $concern = $validated['concern'];

        try {
            $containsPersonalInfo = $personalInfoDetector->detect($concern) !== [];
            $anonymizedConcern = null;
            if ($containsPersonalInfo && ! $request->boolean('confirm_personal_info')) {
                $anonymizedConcern = $personalInfoDetector->redact($concern);
                $anonymizedConcern = $personalInfoDetector->detect($anonymizedConcern) === [] && mb_strlen($anonymizedConcern) <= ZenConsultation::CONCERN_MAX_LENGTH
                    ? $anonymizedConcern
                    : null;
            }
        } catch (PersonalInfoDetectionUnavailable $exception) {
            report($exception);

            // A concern that could not be checked is not sent to the model. It is rendered back
            // directly, like the case below, so it is never flashed into the session.
            return response()->view('welcome', [
                ...$this->consultationFormData($request, $creditService, $guestTrialCreditService),
                'concernInput' => $concern,
                'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                    'concern' => __('現在、相談内容の確認ができないため、相談を受け付けられません。しばらく時間をおいてから再度お試しください。'),
                ])),
            ], 503);
        }

        if ($containsPersonalInfo && ! $request->boolean('confirm_personal_info')) {
            // Rendered directly instead of redirecting so the concern is never flashed into the session.
            return response()->view('welcome', [
                ...$this->consultationFormData($request, $creditService, $guestTrialCreditService),
                'concernInput' => $concern,
                'personalInfoDetected' => true,
                'anonymizedConcern' => $anonymizedConcern,
                'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                    'concern' => __('メールアドレス・電話番号・住所などの個人情報と思われる内容が含まれています。削除してから送信してください。このまま送信する場合は、下のチェックを入れてください。'),
                ])),
            ], 422);
        }
        $user = $request->user();
        $guestDeviceToken = $user instanceof User ? null : $this->guestDeviceToken($request);
        $lockIdentity = $user instanceof User
            ? 'user:'.$user->getAuthIdentifier()
            : 'guest:'.hash('sha256', $guestDeviceToken);
        $lock = Cache::lock('zen-consultation:'.$lockIdentity, self::RESPONSE_LOCK_TTL_SECONDS);

        if (! $lock->get()) {
            return redirect()->route('home')->with(
                'consultation_rate_limited',
                __('別の相談に回答中です。完了後にもう一度お試しください。'),
            );
        }

        try {
            return $this->respondWithLock(
                $request,
                $concern,
                $user instanceof User ? $user : null,
                $guestDeviceToken,
                $creditService,
                $guestTrialCreditService,
                $usageLimiter,
                $consultationAi,
                $containsPersonalInfo,
            );
        } finally {
            $lock->release();
        }
    }

    private function respondWithLock(
        Request $request,
        #[\SensitiveParameter] string $concern,
        ?User $user,
        ?string $guestDeviceToken,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        ConsultationUsageLimiter $usageLimiter,
        ConsultationAi $consultationAi,
        bool $containsPersonalInfo,
    ): View|RedirectResponse|Response {
        $creditBucket = null;

        if (! $usageLimiter->consultationsEnabled() || $usageLimiter->globalLimitReached()) {
            return redirect()->route('home')->with(
                'consultation_rate_limited',
                __('現在、相談の受付を一時的に停止しています。しばらく時間をおいてから再度お試しください。'),
            );
        }

        if ($user instanceof User) {
            if ($usageLimiter->memberHasTooManyFailures($user)) {
                return redirect()->route('home')->with(
                    'consultation_rate_limited',
                    __('相談の処理に繰り返し失敗したため、一時的に相談を制限しています。1時間ほど時間をおいてから再度お試しください。'),
                );
            }

            if ($user->plan === User::PLAN_PREMIUM) {
                $dailyRateLimitKey = 'premium-daily-consultation:'.$user->getAuthIdentifier().':'.now()->toDateString();
                if (RateLimiter::tooManyAttempts($dailyRateLimitKey, self::PREMIUM_DAILY_LIMIT)) {
                    return redirect()->route('home')->with(
                        'consultation_rate_limited',
                        __('本日のプレミアムプランの利用上限に達しました。明日以降に再度お試しください。'),
                    );
                }

                $rateLimitKey = 'premium-consultation:'.$user->getAuthIdentifier();
                if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
                    $secondsUntilAvailable = RateLimiter::availableIn($rateLimitKey);

                    return redirect()->route('home')->with(
                        'consultation_rate_limited',
                        __('プレミアムプランの相談は1分あたり5回までです。:seconds秒後に再度お試しください。', [
                            'seconds' => $secondsUntilAvailable,
                        ]),
                    );
                }

                RateLimiter::hit($dailyRateLimitKey, 86400);
                RateLimiter::hit($rateLimitKey, 60);
            }

            $creditBucket = $creditService->consume($user);
            if ($creditBucket === null) {
                return redirect()->route('home')->with('credit_exhausted', __('本日利用可能なクレジットを使い切りました。クレジット購入または有料プランをご検討ください。'));
            }
        } else {
            if (! is_string($guestDeviceToken)) {
                throw new \LogicException('Guest device token is required for guest consultations.');
            }

            $guestIpReservationKey = $usageLimiter->reserveGuestIpTrial($request->ip());
            if ($guestIpReservationKey === null) {
                return redirect()->route('home')->with(
                    'consultation_rate_limited',
                    __('このネットワークからの無料体験が上限に達しました。会員登録すると毎日1回相談できます。'),
                );
            }

            if (! $guestTrialCreditService->consume($guestDeviceToken)) {
                $usageLimiter->releaseGuestIpTrial($guestIpReservationKey);

                return redirect()->route('home')->with('credit_exhausted', __('無料体験を使い切りました。会員登録すると毎日1回相談できます。'));
            }
        }

        $usageLimiter->recordGlobalUsage();

        // Runs at most once per consultation, so a failure while discarding leaked output cannot refund twice.
        $usageRefunded = false;
        $refundUsageOnce = function () use (&$usageRefunded, $user, $creditBucket, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter): void {
            if ($usageRefunded) {
                return;
            }

            $usageRefunded = true;
            $this->refundFailedConsultation($user, $creditBucket, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter);
        };

        try {
            $isPremiumMember = $user instanceof User && $user->plan === User::PLAN_PREMIUM;
            $topic = null;
            $history = collect();

            if ($isPremiumMember) {
                $topic = $consultationAi->topic($concern);
                $history = $user->zenConsultations()
                    ->where('topic', $topic)
                    ->whereNotNull('summary')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(3)
                    ->get(['summary', 'created_at']);
            }

            $answer = $consultationAi->answer($concern, $isPremiumMember ? $history : null);

            // Leaked output is checked before it reaches the summary call, the database or the session.
            $promptLeakDetector = PromptLeakDetector::fromConfig();
            $leakDetection = $promptLeakDetector->detect($answer);
            if ($leakDetection !== null) {
                return $this->discardLeakedConsultation(
                    $request, $user, $refundUsageOnce, $creditService, $guestTrialCreditService, $concern, $containsPersonalInfo, 'answer', $leakDetection,
                );
            }

            [$metadata, $personalInfoJudgement] = $isPremiumMember
                ? $consultationAi->summary($concern, $answer)
                : $consultationAi->metadata($concern, $answer);
            if ($isPremiumMember) {
                $metadata = ['topic' => $topic, ...$metadata];
            }
            $leakDetection = $promptLeakDetector->detect(...array_values($metadata));
            if ($leakDetection !== null) {
                return $this->discardLeakedConsultation(
                    $request, $user, $refundUsageOnce, $creditService, $guestTrialCreditService, $concern, $containsPersonalInfo, $isPremiumMember ? 'summary' : 'metadata', $leakDetection,
                );
            }
            $consultation = [
                'concern' => $concern,
                'response' => $answer,
                'image_number' => random_int(1, ZenConsultation::IMAGE_COUNT),
                ...$metadata,
                ...$personalInfoJudgement,
            ];
            if ($user instanceof User) {
                $creditSummary = $creditService->balance($user);
                $creditsRemaining = $creditSummary['total'];
                $consultationId = (string) $user->zenConsultations()->create([
                    ...$consultation,
                    'contains_personal_info' => $containsPersonalInfo,
                ])->getKey();
            } else {
                $creditsRemaining = $guestTrialCreditService->remaining($guestDeviceToken);
                $sessionConsultations = $request->session()->get('zen_consultations', []);
                $sessionConsultations[] = $consultation;
                $request->session()->put('zen_consultations', $sessionConsultations);
                $consultationId = 'session-'.array_key_last($sessionConsultations);
            }
        } catch (Throwable $exception) {
            $refundUsageOnce();

            throw $exception;
        }

        // Redirected so that reloading or going back to the reading never submits the concern again.
        // Only the id and the remaining count are flashed, never the concern or the reading.
        return redirect()
            ->route('consultations.show', $consultationId)
            ->with('consultation_answered', ['id' => $consultationId, 'credits_remaining' => $creditsRemaining]);
    }

    /**
     * Gives back the credit of a consultation that produced no usable reading. The guest IP reservation,
     * global usage and premium rate limits are deliberately kept: the attempt already cost AI tokens,
     * and the member failure count stops repeated failures from becoming free retries.
     */
    private function refundFailedConsultation(
        ?User $user,
        ?string $creditBucket,
        ?string $guestDeviceToken,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        ConsultationUsageLimiter $usageLimiter,
    ): void {
        if ($user instanceof User) {
            $usageLimiter->recordMemberFailure($user);
            if ($creditBucket !== null) {
                $creditService->refund($user, $creditBucket);
            }
        } elseif ($guestDeviceToken !== null) {
            $guestTrialCreditService->refund($guestDeviceToken);
        }
    }

    /**
     * Drops AI output that leaked internal prompt content without storing any of it, refunds the
     * consultation and shows a fixed message instead. Only metadata is logged, never the output,
     * prompt or concern text.
     *
     * @param  Closure(): void  $refundUsageOnce
     */
    private function discardLeakedConsultation(
        Request $request,
        ?User $user,
        Closure $refundUsageOnce,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        #[\SensitiveParameter] string $concern,
        bool $containsPersonalInfo,
        string $stage,
        string $detection,
    ): Response {
        $refundUsageOnce();

        Log::warning('Discarded consultation output that leaked internal prompt content.', [
            'stage' => $stage,
            'detection' => $detection,
            'userId' => $user?->getAuthIdentifier(),
            'guest' => ! $user instanceof User,
            'locale' => app()->getLocale(),
        ]);

        // Rendered directly instead of redirecting so the concern is never flashed into the session.
        return response()->view('welcome', [
            ...$this->consultationFormData($request, $creditService, $guestTrialCreditService),
            'concernInput' => $concern,
            'personalInfoDetected' => $containsPersonalInfo,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                'concern' => __('今回は、安心してお届けできる回答を生成できませんでした。少し表現を変えて、もう一度お話しいただけますか。'),
            ])),
        ]);
    }

    /**
     * @return array{creditSummary: array<string, mixed>|null, guestCredits: int|null, imageNumber: int}
     */
    private function consultationFormData(
        Request $request,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
    ): array {
        $user = $request->user();
        $creditSummary = $user instanceof User ? $creditService->balance($user) : null;
        $guestCredits = null;
        if ($user === null) {
            $guestCredits = $guestTrialCreditService->remaining($this->guestDeviceToken($request));
        }

        return [
            'creditSummary' => $creditSummary,
            'guestCredits' => $guestCredits,
            'imageNumber' => random_int(1, ZenConsultation::IMAGE_COUNT),
        ];
    }

    private function guestDeviceToken(Request $request): string
    {
        $token = $request->cookie(self::GUEST_DEVICE_COOKIE);

        if (! is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            $token = bin2hex(random_bytes(32));
            Cookie::queue(cookie(
                self::GUEST_DEVICE_COOKIE,
                $token,
                60 * 24 * 365 * 5,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax',
            ));
        }

        return $token;
    }
}
