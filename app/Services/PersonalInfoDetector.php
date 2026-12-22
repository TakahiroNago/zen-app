<?php

namespace App\Services;

use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoDetectionUnavailable;
use TakahiroNago\AppFoundation\PersonalInfo\PersonalInfoScanner;

/**
 * Tells which kinds of personal information a text seems to contain, and masks them.
 *
 * The detection rules are not here. They are maintained in llm-inspect (its default rules and the
 * personal-ja pack) and reached through a PersonalInfoScanner. This class only decides how the
 * findings are named and shown in this application.
 */
class PersonalInfoDetector
{
    public const EMAIL = 'email';

    public const PHONE = 'phone';

    public const POSTAL_CODE = 'postal_code';

    public const URL = 'url';

    public const CREDIT_CARD = 'credit_card';

    public const COMPANY = 'company';

    public const ADDRESS = 'address';

    public const NAME = 'name';

    public const MY_NUMBER = 'my_number';

    /**
     * llm-inspect rule id => the kind of personal information it stands for here. A finding of a
     * rule that is not listed (an IP address, an API key, a prompt-injection pattern) is not
     * personal information for this application and is ignored.
     */
    private const RULE_TYPES = [
        'pii.email' => self::EMAIL,
        'pii.ja.url' => self::URL,
        'pii.ja.sns_handle' => self::URL,
        'pii.ja.company' => self::COMPANY,
        'pii.ja.address' => self::ADDRESS,
        'pii.ja.postal_code' => self::POSTAL_CODE,
        'pii.credit_card' => self::CREDIT_CARD,
        'pii.phone_jp' => self::PHONE,
        'pii.phone_intl' => self::PHONE,
        'pii.ja.phone' => self::PHONE,
        'pii.ja.person_name' => self::NAME,
        'pii.ja.person_name_kana' => self::NAME,
        'pii.ja.my_number' => self::MY_NUMBER,
    ];

    /**
     * Translation keys of the placeholders, in the order detect() reports the kinds.
     */
    private const LABELS = [
        self::EMAIL => 'メールアドレス',
        self::URL => 'URL',
        self::COMPANY => '会社名',
        self::ADDRESS => '住所',
        self::POSTAL_CODE => '郵便番号',
        self::CREDIT_CARD => 'カード番号',
        self::MY_NUMBER => 'マイナンバー',
        self::PHONE => '電話番号',
        self::NAME => '氏名',
    ];

    public function __construct(private readonly PersonalInfoScanner $scanner) {}

    /**
     * @return list<string>
     *
     * @throws PersonalInfoDetectionUnavailable
     */
    public function detect(#[\SensitiveParameter] string $text): array
    {
        $found = array_column($this->findings($text), 'type', 'type');

        return array_values(array_filter(
            array_keys(self::LABELS),
            fn (string $type): bool => isset($found[$type]),
        ));
    }

    /**
     * Replaces detected personal information with placeholders such as [氏名]. Everything else is
     * returned exactly as it was written.
     *
     * @throws PersonalInfoDetectionUnavailable
     */
    public function redact(#[\SensitiveParameter] string $text): string
    {
        return implode('', array_map(
            fn (array $segment): string => $segment['type'] === null ? $segment['text'] : '['.$this->label($segment['type']).']',
            $this->segments($text),
        ));
    }

    /**
     * Splits the text, in order, into the parts that were detected and the parts between them, so
     * that a page can point at what was found. A part that was not detected has no type.
     *
     * @return list<array{text: string, type: ?string}>
     *
     * @throws PersonalInfoDetectionUnavailable
     */
    public function segments(#[\SensitiveParameter] string $text): array
    {
        $findings = $this->findings($text);
        usort($findings, fn (array $a, array $b): int => [$a['start'], $b['end']] <=> [$b['start'], $a['end']]);

        $segments = [];
        $cursor = 0;

        foreach ($findings as $finding) {
            // Overlapping findings form one part, of the kind of the one that starts first.
            if ($finding['start'] < $cursor) {
                if ($finding['end'] > $cursor) {
                    $segments[array_key_last($segments)]['text'] .= substr($text, $cursor, $finding['end'] - $cursor);
                    $cursor = $finding['end'];
                }

                continue;
            }

            if ($finding['start'] > $cursor) {
                $segments[] = ['text' => substr($text, $cursor, $finding['start'] - $cursor), 'type' => null];
            }

            $segments[] = ['text' => substr($text, $finding['start'], $finding['end'] - $finding['start']), 'type' => $finding['type']];
            $cursor = $finding['end'];
        }

        if ($cursor < strlen($text)) {
            $segments[] = ['text' => substr($text, $cursor), 'type' => null];
        }

        return $segments;
    }

    /**
     * The name of a kind of personal information, in the current language.
     */
    public function label(string $type): string
    {
        return __(self::LABELS[$type]);
    }

    /**
     * @return list<array{type: string, start: int, end: int}>
     */
    private function findings(#[\SensitiveParameter] string $text): array
    {
        $findings = [];

        foreach ($this->scanner->scan($text) as $finding) {
            $type = self::RULE_TYPES[$finding['rule_id']] ?? null;

            if ($type !== null) {
                $findings[] = ['type' => $type, 'start' => $finding['start'], 'end' => $finding['end']];
            }
        }

        return $findings;
    }
}
