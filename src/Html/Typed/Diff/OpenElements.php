<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The elements open at a line of rendered HTML; the generated `<ins>` and `<del>` markers belong to their parent.
 *
 * @internal
 */
final class OpenElements
{
    /**
     * @var array<string, true>
     */
    private const VOID_ELEMENTS = [
        'area' => true,
        'base' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'link' => true,
        'meta' => true,
        'param' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

    /**
     * @var string
     */
    private const TAG = '~<(/?)([A-Za-z][\w-]*)\b[^>]*?(/?)>~';

    /**
     * @var string
     */
    private const DIV_TAG = '~<(/?)div\b[^>]*>~i';

    /**
     * @var string
     */
    private const LOW_HEADING = '/ role="heading" aria-level="(?:[7-9]|[1-9]\d+)"/';

    /**
     * Raw HTML of a block, which stands at column 0 in a container too.
     *
     * @var string
     */
    private const RAW_BLOCK = '~^</?(?:aside|blockquote|details|dl|div|figure|footer|form|h[1-6]|header|hr|main|nav|ol|p|pre'
        . '|section|table|ul)\b~i';

    /**
     * @var list<string>
     */
    private array $names = [];

    /**
     * Where the `div` of a heading below level six stands (C2-H-021), whose lines are inline text.
     */
    private ?int $heading = null;

    /**
     * @var array<int, int>|null
     */
    private ?array $closing = null;

    /**
     * @var array<int, int>|null For each line, the first one behind it that starts with a space.
     */
    private ?array $indented = null;

    /**
     * @param list<string> $lines
     */
    public function __construct(private readonly array $lines)
    {
    }

    public function parent(): ?string
    {
        return $this->names === [] ? null : $this->names[count($this->names) - 1];
    }

    public function inHeadingText(): bool
    {
        return $this->heading !== null && $this->heading === count($this->names) - 1;
    }

    public function follow(int $at): void
    {
        $line = $this->lines[$at];
        preg_match_all(self::TAG, $line, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as [[$text, $offset], [$closing], [$tag], [$selfClosing]]) {
            $name = strtolower($tag);
            if ($name === 'ins' || $name === 'del' || isset(self::VOID_ELEMENTS[$name]) || $selfClosing === '/') {
                continue;
            }
            $endsLine = $offset + strlen($text) === strlen($line);
            if ($closing !== '') {
                $this->close($name, $endsLine && $this->endsBlock($at));

                continue;
            }
            if ($this->heading === null && $name === 'div' && $this->opensHeading($text, $at, $endsLine)) {
                $this->heading = count($this->names);
            }
            $this->names[] = $name;
        }
    }

    /**
     * An authored `role` gives a block container the same name, but its content starts on the next line.
     */
    private function opensHeading(string $tag, int $at, bool $endsLine): bool
    {
        if (!str_contains($tag, ' role="heading"')) {
            return false;
        }

        return !$endsLine || (preg_match(self::LOW_HEADING, $tag) === 1 && $this->holdsText($at));
    }

    /**
     * Whether the `div` that ends line `$at` is a heading whose first line writes nothing. The blocks of a container are
     * indented, except raw HTML, and its closing tag stands alone at the indent of the opening one, as that of a heading
     * at column 0 whose last line writes nothing does.
     */
    private function holdsText(int $at): bool
    {
        if (preg_match('/^\s/', $this->lines[$at + 1] ?? ' ') === 1) {
            return false;
        }
        $this->closing ??= $this->closingLines();
        $end = $this->closing[$at] ?? null;
        $indent = str_repeat(' ', strspn($this->lines[$at], ' '));

        return $end === null || $end === $at + 1 || $this->lines[$end] !== $indent . '</div>'
            || ($indent === '' && $this->holdsWriting($at, $end) && $this->nextIndented($at) >= $end);
    }

    /**
     * Whether the first line that is written between `$at` and `$end` is text and not a raw block of a container.
     */
    private function holdsWriting(int $at, int $end): bool
    {
        $line = $at + 1;
        while ($line < $end && $this->lines[$line] === '') {
            $line++;
        }

        return $line < $end && preg_match(self::RAW_BLOCK, $this->lines[$line]) !== 1;
    }

    /**
     * The first line behind `$at` that starts with a space, which no text line does.
     */
    private function nextIndented(int $at): int
    {
        if ($this->indented === null) {
            $this->indented = [];
            $next = count($this->lines);
            for ($line = $next - 1; $line >= 0; $line--) {
                $this->indented[$line] = $next;
                if (str_starts_with($this->lines[$line], ' ')) {
                    $next = $line;
                }
            }
        }

        return $this->indented[$at];
    }

    /**
     * For each line that a `div` tag ends, the line that holds its balanced closing tag.
     *
     * @return array<int, int>
     */
    private function closingLines(): array
    {
        $open = [];
        $closing = [];
        foreach ($this->lines as $at => $line) {
            preg_match_all(self::DIV_TAG, $line, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($tags as [[$text, $offset], [$slash]]) {
                if ($slash === '') {
                    $open[] = $offset + strlen($text) === strlen($line) ? $at : -1;
                } else {
                    $closing[array_pop($open) ?? -1] = $at;
                }
            }
        }

        return $closing;
    }

    /**
     * Whether block layout can follow line `$at`: text of a heading behind a raw `div` starts at column 0.
     */
    private function endsBlock(int $at): bool
    {
        return preg_match('~^(?:\s|</)~', $this->lines[$at + 1] ?? ' ') === 1;
    }

    private function close(string $name, bool $endsBlock): void
    {
        // The heading ends its line, and raw HTML in it can leave a div of its own open.
        $at = $this->heading !== null && $name === 'div' && $endsBlock ? $this->heading : $this->place($name);
        if ($at === null || ($at === $this->heading && !$endsBlock)) {
            return;
        }
        array_splice($this->names, $at);
        if ($this->heading !== null && $at <= $this->heading) {
            $this->heading = null;
        }
    }

    private function place(string $name): ?int
    {
        for ($at = count($this->names) - 1; $at >= 0; $at--) {
            if ($this->names[$at] === $name) {
                return $at;
            }
        }

        return null;
    }
}
