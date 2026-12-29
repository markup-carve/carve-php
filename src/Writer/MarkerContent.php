<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * Compares blocks whose list markers lost their text with their read-back, where the lists around them can become text.
 *
 * @phpstan-type MarkerToken array{string, string}
 * @internal
 */
final readonly class MarkerContent
{
    /**
     * @var string The markers of lost lists on one line, a task box included.
     */
    private const MARKER_RUN = '/^(?:(?:[-*+]|::?|\(?[0-9A-Za-z]+[.)])(?:[ \t]+\[.\])?(?:[ \t]+|$))+$/uD';

    /**
     * @var string A marker that lost its text, behind which a task can still read back.
     */
    private const BARE_MARKER = '/^(?:[-*+]|::?|\(?[0-9A-Za-z]+[.)])[ \t]*$/uD';

    /**
     * @var array<string, true> The kinds that the text of a lost marker can add or take away.
     */
    private const MARKER_KINDS = [
        'document' => true,
        'list' => true,
        'list_item' => true,
        'definition_list' => true,
        'definition_term' => true,
        'definition_description' => true,
        'paragraph' => true,
        'text' => true,
        'soft_break' => true,
    ];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param string $markerText Stands in for the lost text of a marker.
     */
    public function __construct(private NodeRead $nodeRead, private string $markerText)
    {
    }

    /**
     * A private-use character that `$source` does not hold, null where it holds each of them.
     */
    public static function markerText(string $source): ?string
    {
        preg_match_all('/[\x{E000}-\x{F8FF}]/u', $source, $found);
        $used = array_fill_keys($found[0], true);
        for ($code = 0xE000; $code <= 0xF8FF; $code++) {
            $text = mb_chr($code, 'UTF-8');
            if (!isset($used[$text])) {
                return $text;
            }
        }

        return null;
    }

    /**
     * The blocks of `$read` that start in the byte range of each group. Both are in source order.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $read
     * @param array<int, array{int, int}> $spans By the first block of the group.
     *
     * @return array<int, list<\MarkupCarve\Carve\Ast\Node>>
     */
    public function blocksIn(Document $read, array $spans): array
    {
        $blocks = array_values($this->nodeRead->childList($read));
        $found = [];
        $at = 0;
        foreach ($spans as $first => [$start, $end]) {
            $found[$first] = [];
            while (isset($blocks[$at]) && ($this->nodeRead->offsets($blocks[$at])[0] ?? $end) < $end) {
                if (($this->nodeRead->offsets($blocks[$at])[0] ?? 0) >= $start) {
                    $found[$first][] = $blocks[$at];
                }
                $at++;
            }
        }

        return $found;
    }

    /**
     * The tasks that become literal text, by their order in `$marked`, where `$read` holds the same nodes, fields and
     * texts in the same order, but for the lists and breaks around them and for the markers. Null where it does not.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $marked
     * @param list<\MarkupCarve\Carve\Ast\Node> $read
     *
     * @return list<int>|null
     */
    public function lostTasks(array $marked, array $read): ?array
    {
        $wanted = $this->tokens($marked);
        $lost = [];
        $task = 0;
        $at = 0;
        foreach ([...$this->tokens($read), ['', '']] as $token) {
            $isPending = ($wanted[$at][0] ?? '') === 'task';
            if ($isPending && $token[0] === 'text' && preg_match(self::BARE_MARKER, $token[1]) === 1) {
                continue;
            }
            while (($wanted[$at][0] ?? '') === 'task' && $wanted[$at] !== $token) {
                $lost[] = $task++;
                $at++;
            }
            if ($token[0] === '') {
                break;
            }
            $next = $wanted[$at] ?? ['', ''];
            if ($token === $next) {
                $task += $token[0] === 'task' ? 1 : 0;
                $at++;

                continue;
            }
            $behind = $this->behindMarkers($token, $next);
            if ($behind === null) {
                return null;
            }
            $at += $behind;
        }

        return $at === count($wanted) ? $lost : null;
    }

    /**
     * How many tokens a text that starts with lost markers stands for, null where it is another text.
     *
     * @param array{string, string} $token
     * @param array{string, string} $next
     */
    private function behindMarkers(array $token, array $next): ?int
    {
        if ($token[0] !== 'text') {
            return null;
        }
        $ends = $next[0] === 'text' && str_ends_with($token[1], $next[1]);
        $markers = $ends ? substr($token[1], 0, -strlen($next[1])) : $token[1];

        return preg_match(self::MARKER_RUN, $markers) === 1 ? (int)$ends : null;
    }

    /**
     * The texts of the blocks without the CRs at their ends, the tasks, and the start with the fields and the end of each
     * other node. The kinds of `MARKER_KINDS` count only where they hold attributes, a language or a direction.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $blocks
     *
     * @return list<MarkerToken>
     */
    private function tokens(array $blocks): array
    {
        $input = new ReadonlyInput(kinds: false, positions: false, nodeIds: false);
        $tokens = [];
        $each = function (Node $node) use (&$each, &$tokens, $input): ?Node {
            $kind = $node->type()->value;
            $fields = $input->fields($node);
            if (isset(self::MARKER_KINDS[$kind])) {
                array_push($tokens, ...$this->ownTokens($node));
                $fields = array_intersect_key($fields, ['attrs' => true, 'lang' => true, 'dir' => true]);
                if ($fields === []) {
                    $this->nodeRead->withEachNode($node, $each);

                    return null;
                }
            }
            unset($fields['children']);
            ksort($fields);
            $tokens[] = ['node ' . $kind, serialize($fields)];
            $this->nodeRead->withEachNode($node, $each);
            $tokens[] = ['end ' . $kind, ''];

            return null;
        };
        array_walk($blocks, static function (Node $block) use ($each): void {
            $each($block);
        });

        return $tokens;
    }

    /**
     * @return list<MarkerToken>
     */
    private function ownTokens(Node $node): array
    {
        if ($node instanceof ListItem && $node->task !== null) {
            return [['task', serialize($node->task)]];
        }
        $value = $node instanceof Text ? rtrim($node->value, "\r") : '';

        return $value === '' || $value === $this->markerText ? [] : [['text', $value]];
    }
}
