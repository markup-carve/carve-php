<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;

/**
 * Keep template state across sibling runs, preserving byte offsets and glued attribute runs.
 *
 * @internal
 */
final class TemplateGroup
{
    /**
     * @var list<array{run: \MarkupCarve\Carve\Lint\TextRunRecord, at: int, bare: bool, glued: bool}>
     */
    private array $slots = [];

    /**
     * @var list<int>
     */
    private array $opens = [];

    public function add(TextRunRecord $run, string $text): void
    {
        $run->template_text = $run->text = $text;
        $last = -1;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            if ($text[$i] === '\\') {
                $i++;
            } elseif (substr($text, $i, 2) === '{{') {
                $this->opens[] = count($this->slots);
                $this->slots[] = ['run' => $run, 'at' => $i, 'bare' => false, 'glued' => false];
                $this->slots[] = ['run' => $run, 'at' => ++$i, 'bare' => false, 'glued' => false];
            } elseif (substr($text, $i, 2) === '}}') {
                $this->close();
                $i++;
            } elseif ($text[$i] === '{') {
                $last = $this->candidate($run, $text, $i, $last);
            }
        }
    }

    private function candidate(TextRunRecord $run, string $text, int $at, int $last): int
    {
        if ($at < $last) {
            $this->slots[] = ['run' => $run, 'at' => $at, 'bare' => false, 'glued' => false];

            return $last;
        }
        $slot = preg_match('/\G\{[a-zA-Z_][a-zA-Z0-9_-]*\}/', $text, $match, 0, $at) === 1;
        $end = $slot ? $at + strlen($match[0]) : $this->attributeEnd($text, $at);
        $glued = $last === $at && $end > $at;
        if ($glued && $this->slots !== []) {
            $this->slots[count($this->slots) - 1]['glued'] = true;
        }
        $bare = $slot && $run->leaf === 'paragraph';
        $this->slots[] = ['run' => $run, 'at' => $at, 'bare' => $bare, 'glued' => $glued];

        return $end;
    }

    private function attributeEnd(string $text, int $at): int
    {
        // Avoid retrying a malformed suffix for each nested unquoted opening brace.
        $next = $at + 1 + strcspn($text, "{}\"'", $at + 1);
        if (($text[$next] ?? '{') === '{') {
            return -1;
        }

        return AttributeParser::read($text, $at, strlen($text), new Attrs(), false);
    }

    private function close(): void
    {
        $from = array_pop($this->opens);
        if ($from !== null) {
            while (isset($this->slots[$from])) {
                $slot = array_pop($this->slots);
                $slot['run']->template_text[$slot['at']] = ' ';
            }
        }
    }

    public function finish(): void
    {
        if (array_sum(array_column($this->slots, 'bare')) > 1) {
            foreach ($this->slots as $slot) {
                if ($slot['bare'] && !$slot['glued']) {
                    $slot['run']->template_text[$slot['at']] = ' ';
                }
            }
        }
    }
}
