<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\LineOptions;

/**
 * @internal
 */
final readonly class FenceLineOptions
{
    private function __construct(
        public ?string $highlight,
        public bool $lineNumbers,
        public ?string $start,
        public ?string $language = null,
    ) {
    }

    public static function parse(string $words): ?self
    {
        $tokens = preg_split('/[ \t]+/', trim($words));
        if ($tokens === false || $tokens === ['']) {
            return null;
        }
        $highlight = null;
        $lineNumbers = false;
        $start = null;
        foreach ($tokens as $token) {
            if (preg_match('/^\{([1-9][0-9]*(?:-[1-9][0-9]*)?(?:,[1-9][0-9]*(?:-[1-9][0-9]*)?)*)\}$/', $token, $match) === 1) {
                if ($highlight !== null || !self::validHighlight($match[1])) {
                    return null;
                }
                $highlight = $match[1];

                continue;
            }
            if ($token === 'showLineNumbers' || $token === ':line-numbers') {
                if ($lineNumbers) {
                    return null;
                }
                $lineNumbers = true;

                continue;
            }
            if (
                preg_match('/^(?:showLineNumbers(?:=|\{)|:line-numbers=)([1-9][0-9]*)(\})?$/', $token, $match) !== 1
                || $lineNumbers || str_contains($token, '{') !== isset($match[2])
            ) {
                return null;
            }
            $lineNumbers = true;
            $start = $match[1];
        }

        return new self($highlight, $lineNumbers, $start);
    }

    public static function fromInfo(string $info): ?self
    {
        $parts = preg_split('/[ \t]+/', trim($info), 2);
        if ($parts === false || $parts[0] === '') {
            return null;
        }
        $language = $parts[0];
        $glued = '';
        if (preg_match('/^([A-Za-z0-9_+.-]+)(:line-numbers(?:=[1-9][0-9]*)?|\{[^}]+\})$/', $language, $match) === 1) {
            $language = $match[1];
            $glued = $match[2];
        }
        $options = self::parse(trim($glued . ' ' . ($parts[1] ?? '')));
        if ($options === null) {
            return null;
        }

        return new self($options->highlight, $options->lineNumbers, $options->start, $language);
    }

    private static function validHighlight(string $value): bool
    {
        foreach (explode(',', $value) as $item) {
            $ends = explode('-', $item);
            if (
                isset($ends[1]) && (strlen($ends[0]) > strlen($ends[1])
                || (strlen($ends[0]) === strlen($ends[1]) && strcmp($ends[0], $ends[1]) > 0))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $existing
     *
     * @return list<string>
     */
    public function attributeParts(array $existing = []): array
    {
        $parts = [];
        if ($this->lineNumbers && !isset($existing['class:line-numbers'])) {
            $parts[] = '.line-numbers';
        }
        if ($this->highlight !== null && !isset($existing['data-highlight'])) {
            $parts[] = 'data-highlight=' . $this->highlight;
        }
        if ($this->start !== null && !isset($existing['data-line-start'])) {
            $parts[] = 'data-line-start=' . $this->start;
        }

        return $parts;
    }
}
