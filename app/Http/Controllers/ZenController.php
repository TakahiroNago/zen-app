<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ZenConsultation;
use App\Services\ConsultationCreditService;
use App\Services\ConsultationHighlights;
use App\Services\ConsultationUsageLimiter;
use App\Services\PersonalInfoDetector;
use App\Services\PromptLeakDetector;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoDetectionUnavailable;
use TakahiroNago\AppFoundation\Services\GuestTrialCreditService;
use Throwable;
use UnexpectedValueException;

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
                $topic = $this->consultationTopic($concern);
                $history = $user->zenConsultations()
                    ->where('topic', $topic)
                    ->whereNotNull('summary')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(3)
                    ->get(['summary', 'created_at']);
            }

            $response = $this->createChatCompletion([
                'model' => 'gpt-5.6-luna',
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => $this->zenPrompt('teacher.'.(app()->isLocale('en') ? 'en' : 'ja'))
                            .($isPremiumMember
                                ? $this->zenPrompt('premium_history_system.'.(app()->isLocale('ja') ? 'ja' : 'en'))
                                : ''),
                    ],
                    [
                        'role' => 'user',
                        'content' => $isPremiumMember
                            ? $this->premiumConsultationPrompt($concern, $history)
                            : $this->formatZenPrompt(
                                'concern_user.'.(app()->isLocale('ja') ? 'ja' : 'en'),
                                ['{concern}' => $concern],
                            ),
                    ],
                ],
            ]);

            $answer = $response->choices[0]->message->content;
            if (! is_string($answer) || trim($answer) === '') {
                throw new UnexpectedValueException('OpenAI returned no consultation response.');
            }

            // Leaked output is checked before it reaches the summary call, the database or the session.
            $promptLeakDetector = PromptLeakDetector::fromConfig();
            $leakDetection = $promptLeakDetector->detect($answer);
            if ($leakDetection !== null) {
                return $this->discardLeakedConsultation(
                    $request, $user, $refundUsageOnce, $creditService, $guestTrialCreditService, $concern, $containsPersonalInfo, 'answer', $leakDetection,
                );
            }

            [$metadata, $personalInfoJudgement] = $isPremiumMember
                ? $this->consultationSummary($concern, $answer)
                : $this->consultationMetadata($concern, $answer);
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

        return view('zen-result', [
            ...$consultation,
            'consultationId' => $consultationId,
            'creditsRemaining' => $creditsRemaining,
            'isGuest' => ! $user instanceof User,
        ]);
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

    private function consultationTopic(#[\SensitiveParameter] string $concern): string
    {
        $response = $this->createChatCompletion([
            'model' => 'gpt-5.6-luna',
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->consultationTopicPrompt($this->zenPrompt('topic.ja')),
                ],
                [
                    'role' => 'user',
                    'content' => $concern,
                ],
            ],
        ]);

        $topic = $response->choices[0]->message->content;
        if (! is_string($topic) || ! in_array(trim($topic), ZenConsultation::TOPICS, true)) {
            throw new UnexpectedValueException('OpenAI returned an invalid consultation topic.');
        }

        return trim($topic);
    }

    /**
     * @param  Collection<int, ZenConsultation>  $history
     */
    private function premiumConsultationPrompt(#[\SensitiveParameter] string $concern, Collection $history): string
    {
        $locale = app()->isLocale('ja') ? 'ja' : 'en';

        $historyText = $history->isEmpty()
            ? $this->zenPrompt('history_empty.'.$locale)
            : $history
                ->map(fn (ZenConsultation $consultation): string => $this->formatZenPrompt(
                    'history_list_item.'.$locale,
                    [
                        '{date}' => $consultation->created_at->format($locale === 'ja' ? 'Y/m/d H:i' : 'M j, Y H:i'),
                        '{summary}' => (string) $consultation->summary,
                    ]
                ))
                ->implode("\n");

        return $this->formatZenPrompt('history_user.'.$locale, [
            '{history}' => $historyText,
            '{concern}' => $concern,
        ]);
    }

    /**
     * Sends a chat completion, adding the configured output token cap when one is set.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function createChatCompletion(#[\SensitiveParameter] array $parameters): CreateResponse
    {
        $maxCompletionTokens = config('zen.openai_max_completion_tokens');
        if (is_int($maxCompletionTokens) && $maxCompletionTokens > 0) {
            $parameters['max_completion_tokens'] = $maxCompletionTokens;
        }

        return OpenAI::chat()->create($parameters);
    }

    private function zenPrompt(string $name): string
    {
        $prompt = config("zen.prompts.{$name}");

        if (! is_string($prompt) || trim($prompt) === '') {
            throw new UnexpectedValueException("Zen prompt [{$name}] is missing or invalid.");
        }

        return $prompt;
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function formatZenPrompt(string $name, #[\SensitiveParameter] array $replacements): string
    {
        return strtr($this->zenPrompt($name), $replacements);
    }

    /**
     * The summary and highlights, and next to them the model's judgement of personal information.
     *
     * @return array{0: array{summary: string, zengo: ?string, zengo_reading: ?string, zengo_meaning: ?string, daily_action: ?string}, 1: array{ai_concern_has_personal_info: bool, ai_response_has_personal_info: bool}}
     */
    private function consultationSummary(#[\SensitiveParameter] string $concern, #[\SensitiveParameter] string $answer): array
    {
        $response = $this->createChatCompletion([
            'model' => 'gpt-5.6-luna',
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->zenPrompt('summary.'.(app()->isLocale('ja') ? 'ja' : 'en'))
                        .$this->personalInfoJudgementPrompt(),
                ],
                [
                    'role' => 'user',
                    'content' => $this->formatZenPrompt(
                        'summary_user.'.(app()->isLocale('ja') ? 'ja' : 'en'),
                        ['{concern}' => $concern, '{answer}' => $answer],
                    ),
                ],
            ],
            'response_format' => ['type' => 'json_object'],
        ]);

        $content = $response->choices[0]->message->content;
        if (! is_string($content)) {
            throw new UnexpectedValueException('OpenAI returned no consultation summary.');
        }

        $result = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $summary = is_array($result) ? ($result['summary'] ?? null) : null;
        if (
            ! is_string($summary)
            || trim($summary) === ''
            || mb_strlen($summary) > ZenConsultation::SUMMARY_MAX_LENGTH
        ) {
            throw new UnexpectedValueException('OpenAI returned an invalid consultation summary.');
        }

        return [
            [
                'summary' => $summary,
                ...$this->consultationHighlights($result, $answer),
            ],
            $this->personalInfoJudgement($result),
        ];
    }

    /**
     * The topic, summary and highlights, and next to them the model's judgement of personal information.
     *
     * @return array{0: array{topic: string, summary: string, zengo: ?string, zengo_reading: ?string, zengo_meaning: ?string, daily_action: ?string}, 1: array{ai_concern_has_personal_info: bool, ai_response_has_personal_info: bool}}
     */
    private function consultationMetadata(#[\SensitiveParameter] string $concern, #[\SensitiveParameter] string $answer): array
    {
        $response = $this->createChatCompletion([
            'model' => 'gpt-5.6-luna',
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->consultationTopicPrompt(
                        $this->zenPrompt('metadata.'.(app()->isLocale('ja') ? 'ja' : 'en')),
                    ).$this->personalInfoJudgementPrompt(),
                ],
                [
                    'role' => 'user',
                    'content' => $this->formatZenPrompt(
                        'metadata_user.'.(app()->isLocale('ja') ? 'ja' : 'en'),
                        ['{concern}' => $concern, '{answer}' => $answer],
                    ),
                ],
            ],
            'response_format' => ['type' => 'json_object'],
        ]);

        $content = $response->choices[0]->message->content;
        if (! is_string($content)) {
            throw new UnexpectedValueException('OpenAI returned no consultation metadata.');
        }

        $metadata = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $topic = is_array($metadata) ? ($metadata['topic'] ?? null) : null;
        $summary = is_array($metadata) ? ($metadata['summary'] ?? null) : null;

        if (
            ! is_string($topic)
            || ! in_array($topic, ZenConsultation::TOPICS, true)
            || ! is_string($summary)
            || trim($summary) === ''
            || mb_strlen($summary) > ZenConsultation::SUMMARY_MAX_LENGTH
        ) {
            throw new UnexpectedValueException('OpenAI returned invalid consultation metadata.');
        }

        return [
            [
                'topic' => $topic,
                'summary' => $summary,
                ...$this->consultationHighlights($metadata, $answer),
            ],
            $this->personalInfoJudgement($metadata),
        ];
    }

    /**
     * Asks the model, in the call that already summarizes the consultation, whether the concern and
     * the response contain personal information. It is a second check for the shared page, next to
     * llm-inspect, and catches what patterns cannot: a name without a title, a nickname.
     *
     * This text is appended in code because it is not part of the private prompts: it says nothing
     * about how the answers are written.
     */
    private function personalInfoJudgementPrompt(): string
    {
        return app()->isLocale('ja')
            ? "\n\n上の指定に加えて、次の2項目も必ずJSONオブジェクトに含めてください。concern_has_personal_info には、相談文に特定の個人や組織を指す情報が含まれるなら true、含まれないなら false を設定してください。response_has_personal_info には、回答本文について同じ判定を設定してください。特定の個人や組織を指す情報とは、人名やあだ名、電話番号、メールアドレス、住所、SNSのアカウント、会社名・学校名・店名などの固有名です。上司、同僚、母、友人、恋人のような一般的な呼び方、年齢、職業、禅語とその出典として挙げる歴史上の人物や書物の名前は含めません。"
            : "\n\nIn addition to the above, always include these two properties in the JSON object. Set concern_has_personal_info to true if the concern contains information that points to a specific person or organization, and to false if it does not. Set response_has_personal_info to the same judgement for the response. Such information is a person's name or nickname, a phone number, an email address, a street address, a social media account, or the proper name of a company, school or shop. General words such as boss, coworker, mother, friend or partner, an age, an occupation, and the names of historical figures or books cited as the source of a Zen saying do not count.";
    }

    /**
     * A judgement that is missing or not a boolean counts as "contains": the shared page then hides
     * the text, and the consultation itself does not fail.
     *
     * @return array{ai_concern_has_personal_info: bool, ai_response_has_personal_info: bool}
     */
    private function personalInfoJudgement(mixed $output): array
    {
        return [
            'ai_concern_has_personal_info' => ! is_array($output) || ($output['concern_has_personal_info'] ?? null) !== false,
            'ai_response_has_personal_info' => ! is_array($output) || ($output['response_has_personal_info'] ?? null) !== false,
        ];
    }

    /**
     * The Zen saying and the one thing to try today, extracted with the metadata. Invalid or missing
     * values only hide their block instead of failing the consultation.
     *
     * @return array{zengo: ?string, zengo_reading: ?string, zengo_meaning: ?string, daily_action: ?string}
     */
    private function consultationHighlights(#[\SensitiveParameter] array $output, #[\SensitiveParameter] string $answer): array
    {
        return app(ConsultationHighlights::class)->fromModelOutput(
            $output,
            $answer,
            app()->isLocale('ja') ? 'ja' : 'en',
        );
    }

    private function consultationTopicPrompt(#[\SensitiveParameter] string $prompt): string
    {
        $updatedPrompt = preg_replace(
            '/(?:「[^」]+」){2,}/u',
            '「'.implode('」「', ZenConsultation::TOPICS).'」',
            $prompt,
            1,
            $replacementCount,
        );

        if (! is_string($updatedPrompt) || $replacementCount !== 1) {
            throw new UnexpectedValueException('Zen consultation topic list is missing from its prompt.');
        }

        return $updatedPrompt;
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
