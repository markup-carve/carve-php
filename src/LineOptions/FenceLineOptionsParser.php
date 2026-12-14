<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\LineOptions;

/**
 * @internal
 */
final class FenceLineOptionsParser
{
    public function parse(string $words): ?FenceLineOptions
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
                if ($highlight !== null || !$this->validHighlight($match[1])) {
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

        return new FenceLineOptions($highlight, $lineNumbers, $start);
    }

    public function fromInfo(string $info): ?FenceLineOptions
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
        $options = $this->parse(trim($glued . ' ' . ($parts[1] ?? '')));
        if ($options === null) {
            return null;
        }

        return new FenceLineOptions($options->highlight, $options->lineNumbers, $options->start, $language);
    }

    private function validHighlight(string $value): bool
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
}
