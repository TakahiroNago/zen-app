<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['concern', 'response', 'topic', 'summary', 'share_token_hash', 'share_token', 'share_expires_at', 'contains_personal_info', 'ai_concern_has_personal_info', 'ai_response_has_personal_info', 'image_number', 'zengo', 'zengo_reading', 'zengo_meaning', 'daily_action', 'daily_action_outcome', 'daily_action_outcome_recorded_at'])]
#[Hidden(['share_token', 'share_token_hash'])]
class ZenConsultation extends Model
{
    public const TOPICS = ['仕事', '恋愛', 'お金', '家族', '人間関係', '健康', '将来', '自分自身', '芸術', 'その他'];

    public const SUMMARY_MAX_LENGTH = 150;

    public const CONCERN_MAX_LENGTH = 200;

    public const PREMIUM_CONCERN_MAX_LENGTH = 500;

    /**
     * What a member can record about the one thing to try, each with its label as a translation key.
     */
    public const DAILY_ACTION_OUTCOMES = [
        'done' => 'できた',
        'not_done' => 'できなかった',
        'other' => '別のことをした',
    ];

    public const IMAGE_COUNT = 16;

    public const IMAGE_SIZE = 640;

    /**
     * How long a concern the user may write: premium members get more room than everyone else.
     */
    public static function concernMaxLengthFor(?User $user): int
    {
        return $user?->plan === User::PLAN_PREMIUM ? self::PREMIUM_CONCERN_MAX_LENGTH : self::CONCERN_MAX_LENGTH;
    }

    public static function imageUrl(mixed $imageNumber): string
    {
        if (! is_int($imageNumber) || $imageNumber < 1 || $imageNumber > self::IMAGE_COUNT) {
            $imageNumber = 1;
        }

        return asset(sprintf('images/%02d.webp', $imageNumber));
    }

    protected function casts(): array
    {
        return [
            'daily_consultation_date' => 'date',
            'contains_personal_info' => 'boolean',
            'ai_concern_has_personal_info' => 'boolean',
            'ai_response_has_personal_info' => 'boolean',
            'image_number' => 'integer',
            'share_token' => 'encrypted',
            'share_expires_at' => 'datetime',
            'daily_action_outcome_recorded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasOne<ZenConsultationEmbedding, $this> */
    public function embedding(): HasOne
    {
        return $this->hasOne(ZenConsultationEmbedding::class);
    }
}
