<?php

namespace App\Services;

/**
 * Decides how much of an answer that is still being written may be shown. The answer so far is
 * checked for leaked prompt content before any more of it is released, and the end of it is kept
 * back until the text after it shows that no leak starts there. Once a leak is found nothing more
 * is released.
 */
class ConsultationAnswerStream
{
    /**
     * Characters received between two checks. Every check reads the whole answer so far, so
     * checking on every piece would cost far more than the answer is worth.
     */
    private const CHECK_INTERVAL = 40;

    private string $answer = '';

    private int $checkedLength = 0;

    private int $releasedLength = 0;

    private ?string $detection = null;

    public function __construct(private readonly PromptLeakDetector $detector) {}

    /**
     * Takes the next piece of the answer and returns the text that may be shown now, which is
     * often empty.
     */
    public function push(#[\SensitiveParameter] string $piece): string
    {
        if ($this->detection !== null) {
            return '';
        }

        $this->answer .= $piece;
        $length = mb_strlen($this->answer);
        if ($length - $this->checkedLength < self::CHECK_INTERVAL) {
            return '';
        }

        $this->checkedLength = $length;
        $this->detection = $this->detector->detect($this->answer);
        if ($this->detection !== null) {
            return '';
        }

        return $this->releaseUpTo($length - $this->detector->unverifiedTailLength($this->answer));
    }

    /**
     * Checks the complete answer and returns the text that was still kept back, or null when the
     * answer leaks prompt content.
     */
    public function finish(): ?string
    {
        $this->detection ??= $this->detector->detect($this->answer);
        if ($this->detection !== null) {
            return null;
        }

        return $this->releaseUpTo(mb_strlen($this->answer));
    }

    /**
     * The detection type once a leak was found, or null while the answer is clean.
     */
    public function detection(): ?string
    {
        return $this->detection;
    }

    private function releaseUpTo(int $length): string
    {
        if ($length <= $this->releasedLength) {
            return '';
        }

        $text = mb_substr($this->answer, $this->releasedLength, $length - $this->releasedLength);
        $this->releasedLength = $length;

        return $text;
    }
}
