<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ZenConsultation;
use App\Services\ConsultationAi;
use App\Services\ConsultationAnswerStream;
use App\Services\ConsultationCreditService;
use App\Services\ConsultationResponseFormatter;
use App\Services\ConsultationUsageLimiter;
use App\Services\DailyZengo;
use App\Services\PersonalInfoDetector;
use App\Services\PromptLeakDetector;
use Closure;
use Illuminate\Contracts\Cache\Lock;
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
use Symfony\Component\HttpFoundation\StreamedResponse;
use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoDetectionUnavailable;
use TakahiroNago\AppFoundation\Services\GuestTrialCreditService;
use Throwable;

class ZenController extends Controller
{
    private const GUEST_DEVICE_COOKIE = 'guest_trial_device';

    private const PREMIUM_DAILY_LIMIT = 1000;

    private const RESPONSE_LOCK_TTL_SECONDS = 300;

    private const STREAM_CONTENT_TYPE = 'application/x-ndjson';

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
    ): View|RedirectResponse|Response|StreamedResponse {
        $validated = $request->validate([
            'concern' => [
                'required',
                'string',
                'max:'.ZenConsultation::concernMaxLengthFor($request->user()),
            ],
            'confirm_personal_info' => ['nullable', 'boolean'],
            'follow_up_of' => ['nullable', 'integer', 'min:1'],
        ]);
        $concern = $validated['concern'];

        try {
            $containsPersonalInfo = $personalInfoDetector->detect($concern) !== [];
            $anonymizedConcern = null;
            $concernSegments = [];
            if ($containsPersonalInfo && ! $request->boolean('confirm_personal_info')) {
                $concernSegments = $personalInfoDetector->segments($concern);
                $anonymizedConcern = $personalInfoDetector->redact($concern);
                $anonymizedConcern = $personalInfoDetector->detect($anonymizedConcern) === [] && mb_strlen($anonymizedConcern) <= ZenConsultation::concernMaxLengthFor($request->user())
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
                'personalInfoSegments' => array_map(
                    fn (array $segment): array => [
                        'text' => $segment['text'],
                        'label' => $segment['type'] === null ? null : $personalInfoDetector->label($segment['type']),
                    ],
                    $concernSegments,
                ),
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

        $member = $user instanceof User ? $user : null;

        if ($this->wantsStreamedAnswer($request)) {
            return $this->respondWithStream(
                $request, $concern, $member, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter, $consultationAi, $containsPersonalInfo, $lock,
            );
        }

        try {
            return $this->respondWithLock(
                $request,
                $concern,
                $member,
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

    /**
     * The page script asks for the answer as a stream; a plain form post gets the whole page at once.
     */
    private function wantsStreamedAnswer(Request $request): bool
    {
        return in_array(self::STREAM_CONTENT_TYPE, $request->getAcceptableContentTypes(), true);
    }

    /**
     * Sends the answer while it is written, as one JSON object per line: "delta" events carry text
     * that has passed the leak check and everything shown so far as HTML. The last event is what a
     * plain form post would have received: "redirect" with the page of the saved consultation, or
     * "page" with the form when the answer was discarded. Anything refused before the AI is called
     * is answered as a plain form post.
     *
     * The lock is released when the stream ends, not when this method returns.
     */
    private function respondWithStream(
        Request $request,
        #[\SensitiveParameter] string $concern,
        ?User $user,
        ?string $guestDeviceToken,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        ConsultationUsageLimiter $usageLimiter,
        ConsultationAi $consultationAi,
        bool $containsPersonalInfo,
        Lock $lock,
    ): RedirectResponse|StreamedResponse {
        try {
            $creditBucket = $this->reserveUsage($request, $user, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter);
        } catch (Throwable $exception) {
            $lock->release();

            throw $exception;
        }

        if ($creditBucket instanceof RedirectResponse) {
            $lock->release();

            return $creditBucket;
        }

        return response()->stream(function () use ($request, $concern, $user, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter, $consultationAi, $containsPersonalInfo, $creditBucket, $lock): void {
            // A reader who leaves early still gets the consultation they were charged for in their history.
            ignore_user_abort(true);

            try {
                $shownText = '';
                $result = $this->completeConsultation(
                    $request, $concern, $user, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter, $consultationAi, $containsPersonalInfo, $creditBucket,
                    function (string $text) use (&$shownText): void {
                        $shownText .= $text;
                        $this->sendStreamEvent([
                            'type' => 'delta',
                            'text' => $text,
                            'html' => app(ConsultationResponseFormatter::class)->toHtml($shownText),
                        ]);
                    },
                );

                if ($result instanceof RedirectResponse) {
                    // The session was already written when the response started; write what the redirect
                    // flashed and, for a guest, the new consultation too.
                    $request->session()->save();

                    $this->sendStreamEvent(['type' => 'redirect', 'url' => $result->getTargetUrl()]);
                } else {
                    $this->sendStreamEvent(['type' => 'page', 'html' => (string) $result->getContent()]);
                }
            } catch (Throwable $exception) {
                report($exception);

                $this->sendStreamEvent([
                    'type' => 'error',
                    'message' => __('回答の途中で問題が起きました。しばらく時間をおいてから再度お試しください。'),
                ]);
            } finally {
                $lock->release();
            }
        }, 200, [
            'Content-Type' => self::STREAM_CONTENT_TYPE,
            'Cache-Control' => 'private, no-store',
            // Tells Nginx to pass each line on at once instead of collecting the response.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function sendStreamEvent(#[\SensitiveParameter] array $event): void
    {
        echo json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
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
        $creditBucket = $this->reserveUsage($request, $user, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter);
        if ($creditBucket instanceof RedirectResponse) {
            return $creditBucket;
        }

        return $this->completeConsultation(
            $request, $concern, $user, $guestDeviceToken, $creditService, $guestTrialCreditService, $usageLimiter, $consultationAi, $containsPersonalInfo, $creditBucket,
        );
    }

    /**
     * Applies the limits and takes the credit of one consultation. Returns the credit bucket that
     * was charged (null for guests), or the redirect that explains why the consultation is refused.
     */
    private function reserveUsage(
        Request $request,
        ?User $user,
        ?string $guestDeviceToken,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        ConsultationUsageLimiter $usageLimiter,
    ): string|RedirectResponse|null {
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

        return $creditBucket;
    }

    /**
     * Asks the AI, checks what it wrote and saves the consultation. With $onAnswerText the answer is
     * also handed over while it is written, in pieces that have passed the leak check.
     *
     * @param  (Closure(string): void)|null  $onAnswerText
     */
    private function completeConsultation(
        Request $request,
        #[\SensitiveParameter] string $concern,
        ?User $user,
        ?string $guestDeviceToken,
        ConsultationCreditService $creditService,
        GuestTrialCreditService $guestTrialCreditService,
        ConsultationUsageLimiter $usageLimiter,
        ConsultationAi $consultationAi,
        bool $containsPersonalInfo,
        ?string $creditBucket,
        ?Closure $onAnswerText = null,
    ): RedirectResponse|Response {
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
            // Handed to the model only when the member recorded how the one thing to try went.
            $previousAction = $this->latestConsultationWithDailyAction($user);
            if ($previousAction?->daily_action_outcome === null) {
                $previousAction = null;
            }

            if ($isPremiumMember) {
                $topic = $consultationAi->topic($concern);
                $history = $user->zenConsultations()
                    ->where('topic', $topic)
                    ->whereNotNull('summary')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(3)
                    ->get(['id', 'summary', 'created_at']);

                // A consultation that continues an earlier one always has that one in front of the model,
                // whatever its topic.
                $continuedConsultation = $this->followUpConsultation($user, $request->input('follow_up_of'));
                if ($continuedConsultation !== null) {
                    $history = $history
                        ->reject(fn (ZenConsultation $consultation): bool => $consultation->is($continuedConsultation))
                        ->prepend($continuedConsultation)
                        ->take(3)
                        ->values();
                }
            }

            // Leaked output is checked before it reaches the reader, the summary call, the database or the session.
            $promptLeakDetector = PromptLeakDetector::fromConfig();
            if ($onAnswerText === null) {
                $answer = $consultationAi->answer($concern, $isPremiumMember ? $history : null, $previousAction);
                $leakDetection = $promptLeakDetector->detect($answer);
            } else {
                $answerStream = new ConsultationAnswerStream($promptLeakDetector);
                $answer = $consultationAi->streamAnswer($concern, $isPremiumMember ? $history : null, function (string $piece) use ($answerStream, $onAnswerText): bool {
                    $text = $answerStream->push($piece);
                    if ($text !== '') {
                        $onAnswerText($text);
                    }

                    return $answerStream->detection() === null;
                }, $previousAction);
                $remainingText = $answerStream->finish();
                $leakDetection = $answerStream->detection();
                if ($remainingText !== null && $remainingText !== '') {
                    $onAnswerText($remainingText);
                }
            }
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
     * @return array{creditSummary: array<string, mixed>|null, guestCredits: int|null, imageNumber: int, concernMaxLength: int, followUpConsultation: ZenConsultation|null, lastDailyAction: array{id: string, text: string, outcome: string|null}|null, dailyZengo: array<string, string>}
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
            'concernMaxLength' => ZenConsultation::concernMaxLengthFor($user),
            'followUpConsultation' => $this->followUpConsultation($user, $request->query('follow') ?? $request->input('follow_up_of')),
            'lastDailyAction' => $this->lastDailyAction($user),
            'dailyZengo' => app(DailyZengo::class)->today(),
        ];
    }

    /**
     * The earlier consultation a premium member continues, or null when there is nothing to
     * continue: another plan, not their own consultation, or one without a summary.
     */
    private function followUpConsultation(?User $user, mixed $consultationId): ?ZenConsultation
    {
        if ($user?->plan !== User::PLAN_PREMIUM || ! is_numeric($consultationId) || (int) $consultationId < 1) {
            return null;
        }

        return $user->zenConsultations()
            ->whereNotNull('summary')
            ->find((int) $consultationId, ['id', 'user_id', 'concern', 'summary', 'created_at']);
    }

    /**
     * The one thing to try from a member's latest consultation, shown again on the next visit.
     * Guests are left out: their consultations only live in the session.
     *
     * @return array{id: string, text: string, outcome: string|null}|null
     */
    private function lastDailyAction(?User $user): ?array
    {
        $latest = $this->latestConsultationWithDailyAction($user);

        return $latest === null ? null : [
            'id' => (string) $latest->id,
            'text' => $latest->daily_action,
            'outcome' => $latest->daily_action_outcome,
        ];
    }

    /**
     * The member's latest consultation, when it has one thing to try. Null for guests.
     */
    private function latestConsultationWithDailyAction(?User $user): ?ZenConsultation
    {
        if (! $user instanceof User) {
            return null;
        }

        $consultations = $user->zenConsultations();
        if ($user->plan !== User::PLAN_PREMIUM) {
            // Older consultations are outside the history these plans can open.
            $consultations->where('created_at', '>=', now()->subMonths(3));
        }

        $latest = $consultations->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'daily_action', 'daily_action_outcome']);

        return filled($latest?->daily_action) ? $latest : null;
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
