<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Utf8;

/**
 * @internal
 */
trait BlocksRules4
{
    use BareFenceRuns;

    /**
     * C2-W-037, C2-W-038, C2-W-040: a code block, and a raw block as the fence with `=` and its format.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param bool $withCaption
     *
     * @return void
     */
    private function codeBlock(AstNode $node, string $path, string $prefix, bool $withCaption): void
    {
        $this->attributeLine($node, $path, $prefix);
        if ((new RawFence())->isText($node)) {
            $this->rawText($node, $path, $prefix);

            return;
        }
        $lines = $this->valueLines($node, $path);
        // C2-B-116: the format name ends at the first blank.
        if ($node instanceof RawBlock && strpbrk($node->format, " \t") !== false) {
            $this->w->lose($path, 'raw_block', 'format');
        }
        $info = $this->fenceInfo($node, $path);
        $run = $this->codeRun($info, $lines);
        $inner = $this->bodyPrefix($prefix, $lines);
        $this->w->emitLines($prefix, '', $run . $info);
        $this->verbatim($lines, $inner);
        if (!isset($this->w->openFences[$path])) {
            $this->w->emit($inner, $run);
        } elseif ($this->endsInBlankLine($lines)) {
            $this->w->lose($path, Kinds::name($node), 'value');
        }
        $read = $this->w->read;
        if ($withCaption && $node instanceof CodeBlock) {
            $this->caption($read->node($node, 'caption'), $path . '/caption', $prefix);
        }
    }

    /**
     * C2-W-117: a raw block without a fence as text. A bare fence in it would take in the blocks behind it.
     */
    private function rawText(AstNode $node, string $path, string $prefix): void
    {
        $this->w->lose($path, Kinds::name($node), null);
        $value = $this->w->read->value($node);
        $info = $this->fenceInfo($node, $path);
        $lines = $value === '' ? [] : explode("\n", str_ends_with($value, "\n") ? substr($value, 0, -1) : $value);
        $run = $this->codeRun($info, $lines);
        foreach ((new RawFence())->textLines(implode("\n", [$run . $info, ...$lines, $run])) as $line) {
            $this->w->emit($prefix, $line);
        }
    }

    /**
     * The fence of a block with `$lines`. The lines of a format below its first one read as lines of the block.
     *
     * @param string $info
     * @param array<string> $lines
     */
    private function codeRun(string $info, array $lines): string
    {
        $body = [...array_slice(explode("\n", $info), 1), ...$lines];

        return str_repeat(Shape::TICK, max(Shape::CODE_MIN, $this->longestBareRun($body, Shape::TICK) + 1));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function fenceInfo(AstNode $node, string $path): string
    {
        $read = $this->w->read;
        if ($node instanceof RawBlock) {
            return Shape::RAW_FORMAT . ($read->string($node, 'format') ?? '');
        }
        $syntax = $read->string($node, 'syntax') ?? '';
        // C2-B-122: the parser reads only a run of language-word characters as the syntax.
        if (strspn($syntax, Tables::CHARS_LANGUAGE_WORD) !== strlen($syntax)) {
            $this->w->lose($path, 'code_block', 'syntax');
            $syntax = '';
        }
        $title = null;
        $parts = $read->nodes($node, 'title');
        if ($parts !== null) {
            $title = '';
            foreach ($parts as $part) {
                if (!$part instanceof ReadonlyText) {
                    $this->w->lose($path, 'code_block', 'title');
                }
                $title .= $part instanceof ReadonlyText ? $part->value : Carve::plainText($part);
            }
            // C2-W-040: a title with a line break is left out.
            if ($read->holdsBreak($parts)) {
                $title = null;
            } elseif (str_contains($title, Atom::TICK)) {
                $this->w->lose($path, 'code_block', 'title');
                $title = null;
            }
        }

        $spelled = $title === null ? '' : $this->fenceTitle($title, $path, $node);

        return $syntax . $this->openerTail($node, $path, $title, $spelled);
    }

    /**
     * A quoted title has a writable range only when the spelling identifies its single text node directly.
     */
    private function fenceTitle(string $title, string $path, AstNode $node): string
    {
        $trace = $this->w->repairTrace;
        $quoted = substr(BraceBlock::quoted($title), 1, -1);
        if ($trace !== null && $quoted === $title) {
            $parts = $this->w->read->nodes($node, 'title') ?? [];
            if (count($parts) === 1 && $parts[0] instanceof ReadonlyText && $parts[0]->value === $title) {
                return $trace->bareText($title, $path . '/title/0', ord('"'), quoted: true);
            }
        }

        return $quoted;
    }

    /**
     * C2-B-029: an opener behind a lead strips up to its indent from each line. Where a line starts with whitespace, the
     * lines and the closer stand at the opener's column (C2-W-033); otherwise at the content column (C2-W-024).
     *
     * @param string $prefix
     * @param array<string> $lines
     *
     * @return string
     */
    private function bodyPrefix(string $prefix, array $lines): string
    {
        $indent = $this->leadColumns($prefix);
        if ($indent === 0) {
            return $prefix;
        }
        foreach ($lines as $line) {
            if (str_starts_with($line, ' ') || str_starts_with($line, "\t")) {
                return $prefix . str_repeat(' ', $indent);
            }
        }

        return $prefix;
    }

    /**
     * C2-W-040: the quoted title and the label of an opener; a field the opener cannot hold is left out.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string|null $title
     * @param string $spelled
     *
     * @return string
     */
    private function openerTail(AstNode $node, string $path, ?string $title, string $spelled): string
    {
        $out = '';
        $type = Kinds::name($node);
        if ($title !== null && str_contains($title, "\n")) {
            $this->w->lose($path, $type, 'title');
        } elseif ($title !== null) {
            $out .= ' ' . Position::OUTPUT_QUOTE . $spelled . Position::OUTPUT_QUOTE;
        }
        $label = $this->w->read->string($node, 'groupLabel');
        if ($label === null) {
            return $out;
        }
        if (str_contains($label, Atom::CLOSE) || str_contains($label, "\n")) {
            $this->w->lose($path, $type, 'groupLabel');

            return $out;
        }

        return $out . ' [' . $label . ']';
    }

    /**
     * C2-W-059: a line comment, and a comment block with the shortest percent run its body allows.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function comment(AstNode $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $value = $read->value($node);
        $this->attributeLine($node, $path, $prefix);
        $form = $read->form($node) ?? 'line';
        if ($form !== 'block') {
            if (str_contains($value, "\n")) {
                $this->w->lose($path, 'comment', 'value');
                $value = str_replace("\n", ' ', $value);
            }
            if ($form === 'braced') {
                $body = $value === '' ? '' : ' ' . $value . ' ';
                $this->w->emit($prefix, Marks::COMMENT_OPEN . $body . Marks::COMMENT_CLOSE);

                return;
            }
            $kept = rtrim($value, " \t");
            if ($kept !== $value) {
                $this->w->lose($path, 'comment', 'value');
            }
            $this->w->emit($prefix, $kept === '' ? Shape::LINE_COMMENT : Shape::LINE_COMMENT . ' ' . $kept);

            return;
        }
        $lines = $value === '' ? [] : explode("\n", $value);
        $run = str_repeat(Shape::PERCENT, max(Shape::COMMENT_MIN, $this->longestBareRun($lines, Shape::PERCENT) + 1));
        $inner = $this->bodyPrefix($prefix, $lines);
        $this->w->emit($prefix, $run);
        $this->verbatim($lines, $inner);
        if (!isset($this->w->openFences[$path])) {
            $this->w->emit($inner, $run);
        } elseif ($this->endsInBlankLine($lines)) {
            $this->w->lose($path, 'comment', 'value');
        }
    }

    /**
     * C2-B-113: an open fence drops the blank lines at the end of its body, so its value cannot end in one (C2-W-123).
     *
     * @param array<string> $lines
     *
     * @return bool
     */
    private function endsInBlankLine(array $lines): bool
    {
        return $lines !== [] && trim((string)end($lines), " \t") === '';
    }

    /**
     * C2-W-052: the bare opener for YAML, and the format name glued to it for every other format.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function frontmatter(AstNode $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $format = $read->string($node, 'format') ?? '';
        if ($format !== 'yaml' && preg_match('/^[A-Za-z0-9]+$/', $format) !== 1) {
            // C2-W-124: the node would read back as another type.
            $this->w->lose($path, 'frontmatter', null);
        }
        $lines = $this->valueLines($node, $path);
        if (in_array(Shape::FRONT, $lines, true)) {
            $this->w->lose($path, 'frontmatter', 'value');
        }
        // C2-B-232: only the first child of the document may use the bare opener; a later block names its format.
        $leading = !$this->w->laterGroup && $path === '/children/0'
            && !$read->has($node, 'attrs') && !$read->has($node, 'lang');
        $this->attributeLine($node, $path, $prefix);
        $this->w->emit($prefix, $format === 'yaml' && $leading ? Shape::FRONT : Shape::FRONT . $format);
        foreach ($lines as $line) {
            $this->w->lines[] = $prefix . $line;
        }
        $this->w->emit($prefix, Shape::FRONT);
    }

    /**
     * C2-W-058: an include directive in the spelling the renderer shows too (C2-H-171).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function includeBlock(AstNode $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $fields = (new ReadonlyInput(kinds: true))->fields($node);
        $includePath = $read->string($node, 'path') ?? '';
        // C2-W-124: it reads back as a paragraph.
        if ($includePath === '' || str_contains($includePath, "\n")) {
            $this->w->lose($path, 'include', null);
        }
        $spellings = $this->w->entry($path)?->optionSpelling?->spellings;
        $this->w->emit($prefix, (new IncludeDirective())->text($fields, $spellings === [] ? null : $spellings));
        $this->caption($read->node($node, 'caption'), $path . '/caption', $prefix);
    }

    /**
     * C2-W-056: a link definition.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function linkDefinition(AstNode $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $lost = $this->blankKey($node, $path);
        $href = $read->string($node, 'href') ?? '';
        $written = '';
        $n = strlen($href);
        for ($i = 0; $i < $n; $i++) {
            if ($href[$i] === Atom::ESCAPE && $i + 1 < $n && str_contains(Atom::TAIL . Atom::TAIL_END . Atom::ESCAPE, $href[$i + 1])) {
                $written .= '\\';
            }
            $written .= $href[$i];
        }
        if ($href === '') {
            $lost = true;
            $this->w->lose($path, 'link_reference_definition', 'href');
        }
        $tooltipText = $read->string($node, 'tooltip');
        $title = $tooltipText !== null ? ' ' . BraceBlock::quoted($tooltipText) : '';
        $sep = $written === '' && $title === '' ? '' : ' ';
        $key = $read->string($node, 'key') ?? '';
        // C2-I-078: a label that starts with a caret opens a footnote definition; the space folds away.
        $label = (isset(Position::DEFINITION_PADDING[$key[0] ?? '']) ? ' ' : '') . Inline::definitionLabel($key);
        $line = Atom::OPEN . $label . Shape::DEFINITION_SUFFIX . $sep . $written . $title;
        $plain = preg_match(self::PLAIN_KEY, $key) === 1
            && preg_match('~^[A-Za-z0-9/._:?#@!$&+,;=-]+$~', $href) === 1
            && (!$read->has($node, 'tooltip') || ($tooltipText !== null && preg_match(self::PLAIN_TEXT, $tooltipText) === 1));
        if (!$lost && !$plain) {
            $this->readDefinitionBack($node, $path, $line);
        }
        $this->w->emit($prefix, $line);
    }

    /**
     * C2-W-011, C2-W-117: a definition line that reads back as another tree is reported as the read-back of carve-js
     * reports it: at the first differing field, or at the node where the line is no such definition.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $line The definition line; a footnote's has a stand-in body.
     *
     * @return void
     */
    private function readDefinitionBack(AstNode $node, string $path, string $line): void
    {
        $nodeRead = $this->w->read;
        $type = $nodeRead->kind($node);
        $kind = $type === null ? $nodeRead->string($node, 'type') ?? '' : $type->value;
        $read = $nodeRead->childList($this->w->compare->read($line . "\n"));
        $readNode = count($read) === 1 ? $read[0] ?? null : null;
        if ($readNode === null || $type === null || !$nodeRead->is($readNode, $type)) {
            $this->w->lose($path, $kind, null);

            return;
        }
        $block = (new ReadonlyInput(kinds: true, readBack: true, nodeIds: false))->fields($readNode);
        $skip = ['type' => true, 'attrs' => true, 'pos' => true, 'children' => true];
        $fields = (new ReadonlyInput(kinds: true))->fields($node);
        foreach ($fields as $name => $value) {
            if (!isset($skip[$name]) && ($block[$name] ?? null) !== $value) {
                $this->w->lose($path, $kind, (string)$name);

                return;
            }
        }
        foreach (array_keys($block) as $name) {
            if (!isset($skip[$name]) && !array_key_exists($name, $fields)) {
                $this->w->lose($path, $kind, (string)$name);

                return;
            }
        }
    }

    /**
     * C2-I-079: a key of only spaces, tabs and line feeds folds to nothing.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return bool Whether the key is lost.
     */
    private function blankKey(AstNode $node, string $path): bool
    {
        if (trim($this->w->read->string($node, 'key') ?? '', " \t\n") !== '') {
            return false;
        }
        $this->w->lose($path, Kinds::name($node), 'key');

        return true;
    }

    /**
     * C2-W-055: `*[key]:`, one space and the expansion.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function abbreviationDefinition(AstNode $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $raw = $read->string($node, 'expansion') ?? '';
        $expansion = rtrim(str_replace("\n", ' ', $raw), " \t");
        $key = $read->string($node, 'key') ?? '';
        $line = Shape::ABBREVIATION . $key . Shape::DEFINITION_SUFFIX . ' ' . $expansion;
        if ($expansion !== $raw || $expansion === '') {
            $this->w->lose($path, 'abbreviation_def', 'expansion');
        } elseif (preg_match('/^[A-Za-z0-9]+$/', $key) !== 1 || preg_match(self::PLAIN_TEXT, $expansion) !== 1) {
            $this->readDefinitionBack($node, $path, $line);
        }
        $this->w->emit($prefix, $line);
    }

    /**
     * C2-W-159: `{$`, the name, the attributes as the parts of one block, `}: ` and the value on one line, whose line
     * breaks `SnippetLines` replaced.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function snippetDefinition(AstNode $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $block = BraceBlock::of($node);
        $marker = Position::SNIPPET_OPEN . ($read->name($node) ?? '') . ($block === '' ? '' : ' ' . substr($block, 1, -1)) . '}: ';
        $node = $read->without($node, 'attrs', 'lang', 'dir');
        if ($this->onlyBlankText($read->leafChildren($node))) {
            $this->w->lose($path, 'snippet_definition', null);
            $this->w->emit($prefix, rtrim($marker));

            return;
        }
        $value = $this->textLeaf($node, $path, $prefix, $marker, '');
        if ($value !== null && trim($value, " \t") === '') {
            // C2-B-236: a marker with no value is text.
            $this->w->lose($path, 'snippet_definition', null);
            $this->w->lines[] = rtrim((string)array_pop($this->w->lines), " \t");
        }
    }

    /**
     * C2-W-024, C2-W-027: the blocks of a body behind its marker, the first on the marker line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param string $mark
     * @param int $width
     * @param bool $tight
     *
     * @return void
     */
    private function body(AstNode $node, string $path, string $prefix, string $mark, int $width, bool $tight): void
    {
        // C2-B-229: a body opened on the marker line of another body has its content column behind its own marker.
        $behind = $this->leadColumns($prefix);
        $this->w->lead = ($this->w->lead ?? $prefix) . $mark;
        $read = $this->w->read;
        $children = $read->childList($node);
        $first = $children[0] ?? null;
        // A footnote still takes its first description list behind its full marker-line lead.
        if (!$node instanceof ListItem && $first instanceof DefinitionList) {
            $width = Utf8::columnBehind($mark, 0, strlen($mark), 0);
        }
        $priorOwner = $this->bodyOwner;
        $this->bodyOwner = $node instanceof DefinitionDescription ? 'description' : 'body';
        try {
            $this->blocks(
                $children,
                $path . '/children',
                $prefix . str_repeat(' ', $behind + $width),
                $tight,
                $behind === 0 || !$node instanceof ListItem || !$read->has($node, 'task')
                    ? null : $prefix . str_repeat(' ', $behind + $width),
            );
        } finally {
            $this->bodyOwner = $priorOwner;
        }
        if ($this->w->lead === null) {
            return;
        }
        // C2-W-057: an empty body is its marker and a comment, also where an extension gave way to a fallback without content.
        $this->w->lose($path, Kinds::name($node), null);
        $this->w->emit($prefix, $node instanceof Footnote ? '' : Shape::LINE_COMMENT);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function footnote(AstNode $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $key = $this->w->read->string($node, 'key') ?? '';
        $mark = Atom::REFERENCE . Inline::definitionLabel($key) . Shape::DEFINITION_SUFFIX . ' ';
        if (!$this->blankKey($node, $path) && preg_match(self::PLAIN_KEY, $key) !== 1) {
            $this->readDefinitionBack($node, $path, $mark . 'x');
        }
        $this->body($node, $path, $prefix, $mark, 2, false);
    }

    /**
     * The brace block above a list: its attributes, and the start value no marker carries (C2-W-044).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string|null $start
     *
     * @return string
     */
    private function listAttributes(AstNode $node, ?string $start): string
    {
        return BraceBlock::of($node, $start === null ? [] : ['keys' => [['start', $start]]]);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function listBlock(AstNode $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $items = $read->childList($node);
        if ($items === []) {
            $this->w->lose($path, 'list', null);

            return;
        }
        [$markers, $start] = $this->lists()->markers($node, $path);
        if ($this->w->prewritten === $path) {
            $this->w->prewritten = null;
        } else {
            $this->checkAttrs($node, $path);
            $block = $this->listAttributes($node, $start);
            if ($block !== '') {
                $this->w->emit($this->attributePrefix($path, $prefix), $block);
            }
        }
        $tight = ($read->string($node, 'spacing') ?? 'tight') !== 'loose';
        $firstBlocks = $read->childList($items[0] ?? null);
        $unspellableLead = !$tight && $read->isPlainEmptyParagraph($firstBlocks[0] ?? null);
        if ($unspellableLead) {
            $this->w->lose($path, 'list', null);
        } elseif (!$tight && count($items) === 1) {
            $this->w->lose($path, 'list', 'spacing');
        }
        $this->untrackedDepth++;
        $this->unspellableListLeadDepth += (int)$unspellableLead;
        try {
            foreach ($items as $at => $item) {
                if ($at > 0 && !$tight) {
                    $this->w->emit($prefix, '');
                }
                $this->listItem($item, $path . '/children/' . $at, $prefix, $markers[$at] ?? Shape::HYPHEN, $tight);
            }
        } finally {
            $this->untrackedDepth--;
            $this->unspellableListLeadDepth -= (int)$unspellableLead;
        }
    }
}
