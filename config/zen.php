<?php

$privatePromptsPath = storage_path('app/private/zen-prompts.php');
$prompts = is_file($privatePromptsPath) ? require $privatePromptsPath : [];

if (! is_array($prompts)) {
    throw new UnexpectedValueException('Private Zen prompts must return an array.');
}

return [

    'prompts' => $prompts,

    /*
    | Output leak checks for the prompts above. Consultation output that
    | contains a marker (ZEN_PROMPT_LEAK_MARKERS, comma separated canary
    | strings embedded in the prompts) or a verbatim run of prompt text at
    | least fragment_length characters long (whitespace ignored) is discarded.
    | Markers shorter than 12 characters are ignored, and a fragment_length
    | outside 20-200 falls back to 50 (see App\Services\PromptLeakDetector).
    */
    'prompt_leak' => [
        'markers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ZEN_PROMPT_LEAK_MARKERS', '')),
        ))),
        'fragment_length' => env('ZEN_PROMPT_LEAK_FRAGMENT_LENGTH'),
    ],

    /*
    | Emergency stop for new consultations. Set ZEN_CONSULTATIONS_ENABLED=false
    | (then re-cache the config) to stop all AI API calls immediately.
    */
    'consultations_enabled' => (bool) env('ZEN_CONSULTATIONS_ENABLED', true),

    /*
    | Application-wide caps on consultations that reach the AI API, counted
    | per clock hour and per calendar day across all users and guests. They
    | bound the total AI API spend. Set a value to 0 to disable that cap.
    */
    'global_consultation_limits' => [
        'hourly' => (int) env('ZEN_GLOBAL_HOURLY_CONSULTATION_LIMIT', 500),
        'daily' => (int) env('ZEN_GLOBAL_DAILY_CONSULTATION_LIMIT', 3000),
    ],

    /*
    | Chat model used for every consultation call: the topic, the reading and
    | the summary.
    */
    'openai_chat_model' => env('ZEN_OPENAI_CHAT_MODEL', 'gpt-5.6-luna'),

    /*
    | Optional cap on output tokens per AI API call (max_completion_tokens).
    | Reasoning tokens count towards it, so a value that is too low makes
    | readings fail. Leave unset until the model's limits are confirmed.
    */
    'openai_max_completion_tokens' => env('ZEN_OPENAI_MAX_COMPLETION_TOKENS') === null
        ? null
        : (int) env('ZEN_OPENAI_MAX_COMPLETION_TOKENS'),

    /*
    | Number of days saved consultations that contain detected personal
    | information are kept before they are deleted automatically.
    | Consultations without personal information are kept until the user
    | deletes them. Set to 0 to disable automatic deletion.
    */
    'consultation_retention_days' => (int) env('ZEN_CONSULTATION_RETENTION_DAYS', 365),

    /*
    | Search by meaning in a member's own history. Consultations less similar
    | to the search text than min_similarity (cosine, 0 to 1) are not shown.
    | Changing the model or the dimensions embeds consultations again the
    | next time their owner searches. Also stopped by consultations_enabled.
    */
    'consultation_search' => [
        'embedding_model' => env('ZEN_SEARCH_EMBEDDING_MODEL', 'text-embedding-3-small'),
        'embedding_dimensions' => 512,
        'min_similarity' => (float) env('ZEN_SEARCH_MIN_SIMILARITY', 0.3),
    ],

    /*
    | Time zone in which the daily Zen saying (config/zengo.php) moves to the
    | next one at midnight.
    */
    'daily_zengo_timezone' => env('ZEN_DAILY_ZENGO_TIMEZONE', 'Asia/Tokyo'),

    /*
    | Example concerns offered as hint chips on the consultation form. Each
    | entry is a translation key (Japanese source text; see lang/en.json).
    */
    'concern_hints' => [
        '仕事に疲れてしまった',
        '人間関係に悩んでいる',
        '毎日を楽しみたい',
    ],

];
