<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * One piece of a `style` between its semicolons.
 *
 * @internal
 */
final class CssPart
{
    /**
     * ASCII whitespace, which PHP's default for `trim()` does not match.
     *
     * @var string
     */
    public const WS = " \t\n\f\r";

    /**
     * @param string $text The piece as written.
     * @param string $bare The piece without its comments.
     * @param list<string> $runs The piece cut at its comments: text and comments in turn, text first.
     */
    public function __construct(
        public readonly string $text,
        public readonly string $bare,
        public readonly array $runs,
    ) {
    }

    /**
     * The piece as `name: value`, its comments as written and the name around them in lower case.
     */
    public function spaced(): string
    {
        $left = strpos($this->bare, ':');
        if ($left === false) {
            return trim($this->text, self::WS);
        }
        $name = '';
        foreach ($this->runs as $at => $run) {
            if ($at % 2 === 1) {
                $name .= $run;

                continue;
            }
            if (strlen($run) > $left) {
                $name .= strtolower(substr($run, 0, $left));

                break;
            }
            $name .= strtolower($run);
            $left -= strlen($run);
        }

        return trim($name, self::WS) . ': ' . trim(substr($this->text, strlen($name) + 1), self::WS);
    }
}
