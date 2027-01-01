<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * The bytes a tree gives in source order, each with its kind and the field it belongs to.
 *
 * @internal
 */
final class CharacterRun
{
    /**
     * @var int
     */
    public const TEXT = 0;

    /**
     * @var int
     */
    public const COMMENT = 1;

    /**
     * @var int
     */
    public const OTHER = 2;

    /**
     * Stands before the value of a comment, so that an empty comment has a code too.
     *
     * @var int
     */
    public const COMMENT_START = -1;

    /**
     * Stands before the content of a wrapper that is not lost, so that no byte aligns across its edge.
     *
     * @var int
     */
    public const WRAPPER_START = -2;

    /**
     * @var int
     */
    public const WRAPPER_END = -3;

    /**
     * Stands for the value of a verbatim block, which gives no text.
     *
     * @var int
     */
    private const VERBATIM = -4;

    /**
     * @var int
     */
    private const LINE_FEED = 10;

    /**
     * The codes of a group compared at most.
     *
     * @var int
     */
    public const MAX_LENGTH = 200_000;

    /**
     * The bytes added in one call, as each is an argument on the stack.
     *
     * @var int
     */
    private const CHUNK = 4096;

    /**
     * @var array<int, int>
     */
    public array $codes = [];

    /**
     * @var array<int, int>
     */
    public array $kinds = [];

    /**
     * The field of each code, an index of `$fields`, or -1.
     *
     * @var array<int, int>
     */
    public array $owners = [];

    /**
     * The path and the node of each text and comment.
     *
     * @var array<int, array{string, \MarkupCarve\Carve\Ast\Node}>
     */
    public array $fields = [];

    /**
     * The places of the blanks at the end of a line, which the writer drops without a report (C2-W-151).
     *
     * @var array<int, true>
     */
    public array $ends = [];

    /**
     * The fields in a lost heading, paragraph, line or snippet definition, which stands for what the end of its line took
     * (C2-W-124).
     *
     * @var array<int, true>
     */
    public array $covered = [];

    /**
     * The path and the node of each sign of smart punctuation. A path is null in the content that a source form gives.
     *
     * @var array<int, array{string|null, \MarkupCarve\Carve\Ast\Node\SmartPunctuation}>
     */
    public array $signs = [];

    /**
     * The sign that a code stands in, an index of `$signs`.
     *
     * @var array<int, int>
     */
    public array $signAt = [];

    /**
     * The names of the snippet definitions.
     *
     * @var array<string, true>
     */
    public array $snippets = [];

    /**
     * The run has more than `MAX_LENGTH` codes and stops there.
     */
    public bool $full = false;

    private bool $inLostHolder = false;

    private bool $inSource = false;

    /**
     * Whether the run stands in a lost cell, whose blocks are written as their text.
     */
    private bool $inFlatCell = false;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, true> $lost The paths of the nodes with a structural loss.
     * @param array<string, true> $omitted The paths of the fields the writer left out.
     * @param array<string, true> $readSnippets The names of the snippet definitions that read back.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly array $lost = [],
        private readonly array $omitted = [],
        private readonly array $readSnippets = [],
    ) {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path The path of the list.
     * @param bool $holder Whether the end of the list ends a line.
     */
    public function add(array $nodes, string $path, bool $holder = false): self
    {
        foreach ($nodes as $at => $node) {
            $this->node($node, $path . '/' . $at);
            $next = $nodes[$at + 1] ?? null;
            if ($node instanceof Text && ($next === null ? $holder : $next instanceof SoftBreak)) {
                $this->markEnd();
            }
        }

        return $this;
    }

    /**
     * The kinds of the signs of smart punctuation, in their order.
     *
     * @return list<string>
     */
    public function signKinds(): array
    {
        $kinds = [];
        foreach ($this->signs as [, $node]) {
            $kinds[] = $node->kind->value;
        }

        return $kinds;
    }

    /**
     * The codes outside the comments, by their places.
     *
     * @return array<int, int>
     */
    public function outsideComments(): array
    {
        return array_filter($this->codes, fn (int $at): bool => $this->kinds[$at] !== self::COMMENT, ARRAY_FILTER_USE_KEY);
    }

    /**
     * `code()` for each byte of `$value`, in bulk: a deep tree builds the run of the same text more than once.
     */
    private function text(string $value, int $kind, int $owner = -1): void
    {
        $room = self::MAX_LENGTH - count($this->codes);
        $added = $this->full ? '' : substr($value, 0, $room);
        $this->full = $this->full || strlen($value) > $room;
        if ($added === '') {
            return;
        }
        foreach (str_split($added, self::CHUNK) as $chunk) {
            /** @var array<int, int> $bytes */
            $bytes = unpack('C*', $chunk);
            array_push($this->codes, ...array_values($bytes));
            array_push($this->kinds, ...array_fill(0, strlen($chunk), $kind));
            array_push($this->owners, ...array_fill(0, strlen($chunk), $owner));
        }
        if ($this->inLostHolder && $owner >= 0) {
            $this->covered[$owner] = true;
        }
    }

    private function code(int $code, int $kind = self::OTHER, int $owner = -1): void
    {
        $this->full = $this->full || count($this->codes) === self::MAX_LENGTH;
        if ($this->full) {
            return;
        }
        $this->codes[] = $code;
        $this->kinds[] = $kind;
        $this->owners[] = $owner;
        if ($this->inLostHolder && $owner >= 0) {
            $this->covered[$owner] = true;
        }
    }

    private function field(Node $node, string $path): int
    {
        if ($this->inSource) {
            return -1;
        }
        $this->fields[] = [$path, $node];

        return count($this->fields) - 1;
    }

    /**
     * The blanks at the end of the texts so far stand at the end of a line.
     */
    private function markEnd(): void
    {
        for ($at = count($this->codes) - 1; $at >= 0 && $this->kinds[$at] === self::TEXT; $at--) {
            if ($this->codes[$at] !== 32 && $this->codes[$at] !== 9) {
                return;
            }
            $this->ends[$at] = true;
        }
    }

    private function node(Node $node, string $path): void
    {
        if ($node instanceof Text) {
            $this->text($node->value, self::TEXT, $this->field($node, $path));
        } elseif ($node instanceof Comment) {
            $owner = $this->field($node, $path);
            $this->code(self::COMMENT_START, self::COMMENT, $owner);
            // The writer reports and drops the spaces at the end of a line comment.
            $line = $this->read->string($node, 'form') === 'line';
            $this->text($line ? rtrim($node->value, " \t") : $node->value, self::COMMENT, $owner);
        } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
            $this->code(self::LINE_FEED);
        } elseif ($node instanceof SmartPunctuation) {
            $this->sign($node, $path);
        } elseif ($node instanceof Ruby) {
            $this->ruby($node, $path);
        } elseif ($node instanceof InlineExtension || $node instanceof BlockExtension) {
            $this->extension($node, $path);
        } elseif ($node instanceof CodeBlock || $node instanceof RawBlock) {
            if ($node instanceof CodeBlock && $this->inFlatCell) {
                $this->add($this->read->nodes($node, 'title') ?? [], $path . '/title');
            }
            $this->code(self::VERBATIM);
            $this->slots($node, $path);
        } else {
            $spelled = $this->atom($node);
            if ($spelled === null) {
                $this->slots($node, $path);
            } else {
                $this->text($spelled, self::OTHER);
            }
        }
    }

    private function sign(SmartPunctuation $node, string $path): void
    {
        $start = count($this->codes);
        $this->text($node->source, self::OTHER);
        for ($at = $start, $end = count($this->codes); $at < $end; $at++) {
            $this->signAt[$at] = count($this->signs);
        }
        $this->signs[] = [$this->inSource ? null : $path, $node];
    }

    /**
     * The characters of a node that hold no field, null for a node with content.
     */
    private function atom(Node $node): ?string
    {
        return match (true) {
            $node instanceof IncludeNode => '',
            $node instanceof CitationGroup => $node->raw,
            $node instanceof NonBreakingSpace => "\u{A0}",
            $node instanceof Abbreviation => $node->key,
            default => $this->read->string($node, 'value'),
        };
    }

    private function ruby(Ruby $node, string $path): void
    {
        foreach ($node->pairs as $at => $pair) {
            $this->add($this->read->nodes($pair, 'base') ?? [], $path . '/pairs/' . $at . '/base');
            $this->text('(', self::OTHER);
            $this->add($this->read->nodes($pair, 'annotation') ?? [], $path . '/pairs/' . $at . '/annotation');
            $this->text(')', self::OTHER);
        }
    }

    private function extension(InlineExtension|BlockExtension $node, string $path): void
    {
        $lost = isset($this->lost[$path]);
        $fallback = $this->read->nodes($node, 'fallback');
        if ($node->source === null || $lost) {
            $this->wrapped($lost, fn (): self => $fallback === null
                ? $this->add($this->read->childList($node), $path . '/children')
                : $this->add($fallback, $path . '/fallback'));

            return;
        }
        // The content a source form reads back as is no field of the supplied tree.
        $outer = $this->inSource;
        $this->inSource = true;
        if ($node instanceof BlockExtension && $node->source->form === BlockExtensionForm::Fence) {
            $this->code(self::VERBATIM);
        } else {
            $this->wrapped(false, fn (): self => $this->add($this->read->childList($node), $path . '/children'));
        }
        $this->inSource = $outer;
        // The caption of a claimed fence is written from its fallback, so its texts are fields.
        $caption = $this->read->node($fallback[0] ?? null, 'caption');
        if ($node instanceof BlockExtension && $caption !== null) {
            $this->node($caption, $path . '/fallback/0/caption');
        }
    }

    /**
     * @param bool $lost
     * @param \Closure(): self $content
     */
    private function wrapped(bool $lost, Closure $content): void
    {
        if (!$lost) {
            $this->code(self::WRAPPER_START);
        }
        $content();
        if (!$lost) {
            $this->code(self::WRAPPER_END);
        }
    }

    private function slots(Node $node, string $path): void
    {
        $lost = isset($this->lost[$path]);
        $outer = $this->inLostHolder;
        if (!$this->endsLine($node)) {
            if ($node instanceof SnippetDefinition) {
                $this->snippets[$node->name] = true;
                // A definition with a break written as a space is reported too, but reads back (C2-W-159).
                $this->inLostHolder = $lost && !isset($this->readSnippets[$node->name]);
            }
            $inFlatCell = $this->inFlatCell;
            $this->inFlatCell = $inFlatCell || ($lost && $node instanceof TableCell);
            $this->wrapped($lost, fn (): self => $this->content($node, $path, false));
            $this->inFlatCell = $inFlatCell;
            $this->inLostHolder = $outer;

            return;
        }
        $this->inLostHolder = $lost;
        $this->content($node, $path, true);
        $this->inLostHolder = $outer;
        // The end of a block ends its line.
        $this->code(self::LINE_FEED);
    }

    private function content(Node $node, string $path, bool $holder): self
    {
        // The title of a code block is written as text.
        $title = $node instanceof CodeBlock || isset($this->omitted[$path . '/title']) ? null : $this->read->nodes($node, 'title');
        $this->add($title ?? [], $path . '/title', $holder);
        $this->add($this->read->childList($node), $path . '/children', $holder);
        $caption = $this->read->node($node, 'caption');
        // A lost caption is left out and stands for its texts.
        if ($caption !== null && !isset($this->omitted[$path . '/caption']) && !isset($this->lost[$path . '/caption'])) {
            $this->node($caption, $path . '/caption');
        }

        return $this;
    }

    private function endsLine(Node $node): bool
    {
        return $node instanceof Paragraph || $node instanceof Heading || $node instanceof DefinitionTerm
            || $node instanceof Line || $node instanceof CitationDefinition || $node instanceof CellParagraph;
    }
}
