<?php

namespace App\Services;

use App\Models\ZenConsultation;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use UnexpectedValueException;

/**
 * The AI calls of one consultation: the topic, the reading, and the summary with its highlights.
 * Each method validates what the model returned and throws when it cannot be used. Limits,
 * credits, leak checks and storage stay with the caller.
 */
class ConsultationAi
{
    public function __construct(private readonly ConsultationHighlights $highlights) {}

    /**
     * The reading itself. Premium members pass the summaries of their earlier consultations on the
     * same topic, which may be empty; everyone else passes null. $previousAction is the member's
     * latest consultation when they recorded how its one thing to try went.
     *
     * @param  Collection<int, ZenConsultation>|null  $history
     */
    public function answer(#[\SensitiveParameter] string $concern, ?Collection $history, ?ZenConsultation $previousAction = null): string
    {
        $response = $this->createChatCompletion($this->answerParameters($concern, $history, $previousAction));

        $answer = $response->choices[0]->message->content;
        if (! is_string($answer) || trim($answer) === '') {
            throw new UnexpectedValueException('OpenAI returned no consultation response.');
        }

        return $answer;
    }

    /**
     * The same reading as answer(), handed to $onPiece piece by piece while the model writes it.
     * Reading stops early when $onPiece returns false; the text received so far is returned.
     *
     * @param  Collection<int, ZenConsultation>|null  $history
     * @param  Closure(string): bool  $onPiece
     */
    public function streamAnswer(#[\SensitiveParameter] string $concern, ?Collection $history, Closure $onPiece, ?ZenConsultation $previousAction = null): string
    {
        $stream = OpenAI::chat()->createStreamed($this->withOutputTokenCap($this->answerParameters($concern, $history, $previousAction)));

        $answer = '';
        foreach ($stream as $response) {
            $piece = ($response->choices[0] ?? null)?->delta->content;
            if (! is_string($piece) || $piece === '') {
                continue;
            }

            $answer .= $piece;
            if (! $onPiece($piece)) {
                return $answer;
            }
        }

        if (trim($answer) === '') {
            throw new UnexpectedValueException('OpenAI returned no consultation response.');
        }

        return $answer;
    }

    /**
     * @param  Collection<int, ZenConsultation>|null  $history
     * @return array<string, mixed>
     */
    private function answerParameters(#[\SensitiveParameter] string $concern, ?Collection $history, ?ZenConsultation $previousAction = null): array
    {
        return [
            'model' => $this->chatModel(),
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->zenPrompt('teacher.'.(app()->isLocale('en') ? 'en' : 'ja'))
                        .($history !== null
                            ? $this->zenPrompt('premium_history_system.'.(app()->isLocale('ja') ? 'ja' : 'en'))
                            : ''),
                ],
                [
                    'role' => 'user',
                    'content' => ($history !== null
                        ? $this->premiumConsultationPrompt($concern, $history)
                        : $this->formatZenPrompt(
                            'concern_user.'.(app()->isLocale('ja') ? 'ja' : 'en'),
                            ['{concern}' => $concern],
                        )).$this->previousActionNote($previousAction),
                ],
            ],
        ];
    }

    /**
     * Tells the model what the member recorded about the one thing to try from their previous
     * consultation, so the reading can pick it up. Empty when nothing was recorded.
     *
     * Like the personal information judgement below, this text is appended in code because it is
     * not part of the private prompts.
     */
    private function previousActionNote(?ZenConsultation $previousAction): string
    {
        $action = $previousAction?->daily_action;
        $outcome = $previousAction?->daily_action_outcome;
        if (! is_string($action) || trim($action) === '' || ! array_key_exists((string) $outcome, ZenConsultation::DAILY_ACTION_OUTCOMES)) {
            return '';
        }

        if (app()->isLocale('ja')) {
            return "\n\n【前回の「今日のひとつ」】前回の相談では「{$action}」を提案し、相談者は「".ZenConsultation::DAILY_ACTION_OUTCOMES[$outcome].'」と記録しました。今回の相談に関係するときだけ、短く触れてください。関係しないときは触れないでください。';
        }

        $recorded = ['done' => 'I did it', 'not_done' => 'I could not do it', 'other' => 'I did something else'][$outcome];

        return "\n\n[The one thing to try from last time] In the previous consultation you suggested \"{$action}\", and the reader recorded: \"{$recorded}\". Mention it briefly only when it relates to this concern; otherwise leave it out.";
    }

    public function topic(#[\SensitiveParameter] string $concern): string
    {
        $response = $this->createChatCompletion([
            'model' => $this->chatModel(),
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
        return OpenAI::chat()->create($this->withOutputTokenCap($parameters));
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function withOutputTokenCap(#[\SensitiveParameter] array $parameters): array
    {
        $maxCompletionTokens = config('zen.openai_max_completion_tokens');
        if (is_int($maxCompletionTokens) && $maxCompletionTokens > 0) {
            $parameters['max_completion_tokens'] = $maxCompletionTokens;
        }

        return $parameters;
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
    public function summary(#[\SensitiveParameter] string $concern, #[\SensitiveParameter] string $answer): array
    {
        $response = $this->createChatCompletion([
            'model' => $this->chatModel(),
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
    public function metadata(#[\SensitiveParameter] string $concern, #[\SensitiveParameter] string $answer): array
    {
        $response = $this->createChatCompletion([
            'model' => $this->chatModel(),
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
        return $this->highlights->fromModelOutput(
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

    private function chatModel(): string
    {
        $model = config('zen.openai_chat_model');

        if (! is_string($model) || trim($model) === '') {
            throw new UnexpectedValueException('The consultation chat model is not configured.');
        }

        return $model;
    }
}
