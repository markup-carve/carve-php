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
                $this->slots[] = ['run' => $run, 'at' => ++$i, 'bare' => false, 'glued' => false];
            } elseif (substr($text, $i, 2) === '}}') {
                $this->close();
                $i++;
            } elseif ($text[$i] === '{') {
                $end = AttributeParser::read($text, $i, $length, new Attrs(), false);
                if ($end <= $i) {
                    continue;
                }
                $glued = $last === $i;
                if ($glued && $this->slots !== []) {
                    $this->slots[count($this->slots) - 1]['glued'] = true;
                }
                $bare = $run->leaf === 'paragraph'
                    && preg_match('/^\{[a-zA-Z_][a-zA-Z0-9_-]*\}$/D', substr($text, $i, $end - $i)) === 1;
                $this->slots[] = ['run' => $run, 'at' => $i, 'bare' => $bare, 'glued' => $glued];
                $last = $end;
                $i = $end - 1;
            }
        }
    }

    private function close(): void
    {
        $from = array_pop($this->opens);
        if ($from !== null) {
            foreach (array_splice($this->slots, $from) as $slot) {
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
