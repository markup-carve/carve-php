<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * A single paragraph whose entire content is literal text. Other source takes the parser path.
 *
 * @internal
 */
final class SimpleParagraph
{
    /**
     * Starts of backtick runs, indexed by run length.
     *
     * @var array<int, list<int>>
     */
    private array $runs = [];

    /**
     * Next unread run by length.
     *
     * @var array<int, int>
     */
    private array $runPtr = [];

    public function render(string $source): ?string
    {
        $text = rtrim(str_ends_with($source, "\n") ? substr($source, 0, -1) : $source, " \t");
        if ($text === '' || $text[0] === ' ' || str_contains($text, '  ') || strspn($text, '`') >= 3) {
            return null;
        }
        if (str_contains($text, "\n")) {
            return $this->multiline($text);
        }
        if ($text[0] === '#') {
            return $this->tags($text);
        }
        $html = str_starts_with($text, '$`') ? $this->math($text)
            : (str_contains($text, '`') ? $this->code($text)
                : (strpbrk($text, "\"'") === false ? $this->literal($text) : $this->quotes($text)));

        return $html === null ? null : '<p>' . $html . '</p>';
    }

    private function multiline(string $text): ?string
    {
        if (
            str_starts_with($text, "\n") || str_ends_with($text, "\n")
            || str_contains($text, "\n\n") || str_contains($text, "\n ")
            || str_contains($text, '::') || str_contains($text, " \n")
            || preg_match('~\A[\p{L}\p{M}\p{N} :^\n]+\z~u', $text) !== 1
        ) {
            return null;
        }

        return '<p>' . Escape::text($text) . '</p>';
    }

    private function tags(string $text): ?string
    {
        $html = [];
        foreach (explode(' ', $text) as $tag) {
            if (preg_match('~\A\#[A-Za-z][A-Za-z0-9]*\z~', $tag) !== 1) {
                return null;
            }
            $html[] = '<span class="tag"><strong>' . $tag . '</strong></span>';
        }

        return '<p>' . implode(' ', $html) . '</p>';
    }

    private function literal(string $text): ?string
    {
        if ($text[0] === '{' && preg_match('~\A(?:\{[.#][A-Za-z][A-Za-z0-9_-]*\})+\z~', $text) === 1) {
            return Escape::text($text);
        }
        if ($this->unsafeLiteralMix($text)) {
            return null;
        }
        if (preg_match('~\A[\p{L}\p{M}\p{N}_ /\\\\\[\]<:{^]+\z~u', $text) !== 1) {
            return null;
        }
        if (strpbrk($text, '/\\') === false) {
            return Escape::text($text);
        }
        $plain = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '\\') {
                if ($i + 1 >= $length || !ctype_punct($text[$i + 1])) {
                    return null;
                }
                $plain .= $text[++$i];
            } elseif ($char === '/') {
                $run = strspn($text, '/', $i);
                if ($run < 2) {
                    return null;
                }
                $plain .= str_repeat('/', $run);
                $i += $run - 1;
            } else {
                $plain .= $char;
            }
        }

        return Escape::text($plain);
    }

    private function unsafeLiteralMix(string $text): bool
    {
        if (strpbrk($text, '<:') !== false && !str_starts_with($text, '<')) {
            return true;
        }
        if (
            (str_contains($text, '<') && strpbrk($text, '[]') !== false)
            || str_contains($text, '][ ') || str_contains($text, ' ]')
            || (str_contains($text, '\\') && strpbrk($text, '[]') !== false)
        ) {
            return true;
        }
        if (str_contains($text, '{') && strpbrk($text, '}/') !== false) {
            return true;
        }

        return str_contains($text, '^') && (!str_contains($text, '{') || str_contains($text, '['));
    }

    private function code(string $text): ?string
    {
        if (preg_match('~\A[\p{L}\p{M}\p{N}_ `]+\z~u', $text) !== 1) {
            return null;
        }
        $this->indexRuns($text);
        $html = '';
        $length = strlen($text);
        for ($i = 0; $i < $length;) {
            if ($text[$i] !== '`') {
                $end = strpos($text, '`', $i);
                $end = $end === false ? $length : $end;
                $html .= Escape::text(substr($text, $i, $end - $i));
                $i = $end;

                continue;
            }
            $run = strspn($text, '`', $i);
            $close = $this->closingRun($i + $run, $run);
            if ($close === null) {
                $html .= str_repeat('`', $run);
                $i += $run;

                continue;
            }
            $value = substr($text, $i + $run, $close - $i - $run);
            if (str_starts_with($value, ' `')) {
                $value = substr($value, 1);
            }
            if (str_ends_with($value, '` ')) {
                $value = substr($value, 0, -1);
            }
            $html .= '<code>' . Escape::text($value) . '</code>';
            $i = $close + $run;
        }

        return $html;
    }

    private function math(string $text): ?string
    {
        $html = '';
        $length = strlen($text);
        for ($i = 0; $i < $length;) {
            if (substr($text, $i, 2) !== '$`') {
                return null;
            }
            $close = strpos($text, '`', $i + 2);
            if ($close === false || $close === $i + 2) {
                return null;
            }
            $value = substr($text, $i + 2, $close - $i - 2);
            if (preg_match('~\A[\p{L}\p{M}\p{N}_$ ]+\z~u', $value) !== 1) {
                return null;
            }
            $html .= '<span class="math inline" role="math">\\(' . Escape::text($value) . '\\)</span>';
            $i = $close + 1;
        }

        return $html;
    }

    private function quotes(string $text): ?string
    {
        if (preg_match("~'(?=[0-9])~", $text) === 1) {
            return null;
        }
        if (preg_match('~\A[\p{L}\p{M}\p{N} "\']+\z~u', $text) !== 1) {
            return null;
        }
        $onlyQuotes = preg_match('~\A[ "\']+\z~', $text) === 1;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return null;
        }
        $html = '';
        $previous = '';
        foreach ($chars as $char) {
            if ($char === '"' || $char === "'") {
                if (!$onlyQuotes && ($previous === '"' || $previous === "'")) {
                    return null;
                }
                $close = !$onlyQuotes && $previous !== ''
                    && preg_match('~[\p{L}\p{M}\p{N}]~u', $previous) === 1;
                $html .= $char === '"' ? ($close ? '”' : '“') : ($close ? '’' : '‘');
            } else {
                $html .= Escape::text($char);
            }
            $previous = $char;
        }

        return $html;
    }

    private function indexRuns(string $text): void
    {
        $this->runs = [];
        $this->runPtr = [];
        $from = 0;
        while (($next = strpos($text, '`', $from)) !== false) {
            $run = strspn($text, '`', $next);
            $this->runs[$run][] = $next;
            $from = $next + $run;
        }
    }

    private function closingRun(int $from, int $length): ?int
    {
        $list = $this->runs[$length] ?? [];
        $at = $this->runPtr[$length] ?? 0;
        while (isset($list[$at]) && $list[$at] < $from) {
            $at++;
        }
        $this->runPtr[$length] = $at;

        return $list[$at] ?? null;
    }
}
