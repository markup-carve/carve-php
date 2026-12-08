<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Node;

/**
 * @internal
 */
trait BlocksRules4
{
    /**
     * The longest run of `$char` that stands alone on a line, at any indent (C2-W-038, C2-B-110).
     *
     * @param array<string> $lines
     * @param string $char
     *
     * @return int
     */
    private function longestBareRun(array $lines, string $char): int
    {
        $longest = 0;
        foreach ($lines as $line) {
            $body = ltrim($line, " \t");
            $run = strspn($body, $char);
            if ($run > 0 && trim(substr($body, $run), " \t") === '') {
                $longest = max($longest, $run);
            }
        }

        return $longest;
    }

    /**
     * C2-W-037, C2-W-038, C2-W-040: a code block, and a raw block as the fence with `=` and its format.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param bool $withCaption
     *
     * @return void
     */
    private function codeBlock(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix, bool $withCaption): void
    {
        $this->attributeLine($node, $path, $prefix);
        $lines = $this->valueLines($node, $path);
        $run = str_repeat('`', max(3, $this->longestBareRun($lines, '`') + 1));
        $info = $this->fenceInfo($node, $path);
        $inner = $this->bodyPrefix($prefix, $lines);
        $this->w->emit($prefix, $run . $info);
        $this->verbatim($lines, $inner);
        if (!isset($this->w->openFences[$path])) {
            $this->w->emit($inner, $run);
        } elseif ($this->endsInBlankLine($lines)) {
            $this->w->lose($path, Kinds::name($node), 'value');
        }
        $read = $this->w->read;
        if ($withCaption && $read->is($node, NodeType::CodeBlock)) {
            $this->caption($read->node($node, 'caption'), $path . '/caption', $prefix);
        }
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function fenceInfo(\MarkupCarve\Carve\Ast\Node|array $node, string $path): string
    {
        $read = $this->w->read;
        if ($read->is($node, NodeType::RawBlock)) {
            return '=' . ($read->string($node, 'format') ?? '');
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
                if ((!$part instanceof \MarkupCarve\Carve\Ast\Node && !is_array($part)) || !$read->is($part, NodeType::Text)) {
                    $this->w->lose($path, 'code_block', 'title');
                }
                $title .= $part instanceof \MarkupCarve\Carve\Ast\Node || is_array($part) ? $read->value($part) : '';
            }
            if (str_contains($title, '`')) {
                $this->w->lose($path, 'code_block', 'title');
                $title = null;
            }
        }

        return $syntax . $this->openerTail($node, $path, $title, $title === null ? '' : substr(BraceBlock::quoted($title), 1, -1));
    }

    /**
     * How far the lead of the current line reaches past `prefix`: a task box, a label or attributes on a marker line.
     *
     * @param string $prefix
     *
     * @return int
     */
    private function leadIndent(string $prefix): int
    {
        return $this->w->lead === null ? 0 : max(0, strlen($this->w->lead) - $this->w->leadSkip - strlen($prefix));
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
        $indent = $this->leadIndent($prefix);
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
     * @param array<mixed> $node
     * @param string $path
     * @param string|null $title
     * @param string $spelled
     *
     * @return string
     */
    private function openerTail(\MarkupCarve\Carve\Ast\Node|array $node, string $path, ?string $title, string $spelled): string
    {
        $out = '';
        $type = Kinds::name($node);
        if ($title !== null && str_contains($title, "\n")) {
            $this->w->lose($path, $type, 'title');
        } elseif ($title !== null) {
            $out .= ' "' . $spelled . '"';
        }
        $label = $this->w->read->string($node, 'groupLabel');
        if ($label === null) {
            return $out;
        }
        if (str_contains($label, ']') || str_contains($label, "\n")) {
            $this->w->lose($path, $type, 'groupLabel');

            return $out;
        }

        return $out . ' [' . $label . ']';
    }

    /**
     * C2-W-059: a line comment, and a comment block with the shortest percent run its body allows.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function comment(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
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
                $this->w->emit($prefix, $value === '' ? '{%%}' : '{% ' . $value . ' %}');

                return;
            }
            $kept = rtrim($value, " \t");
            if ($kept !== $value) {
                $this->w->lose($path, 'comment', 'value');
            }
            $this->w->emit($prefix, $kept === '' ? '%%' : '%% ' . $kept);

            return;
        }
        $lines = $value === '' ? [] : explode("\n", $value);
        $run = str_repeat('%', max(3, $this->longestBareRun($lines, '%') + 1));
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
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function frontmatter(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $format = $read->string($node, 'format') ?? '';
        if ($format !== 'yaml' && preg_match('/^[A-Za-z0-9]+$/', $format) !== 1) {
            // C2-W-124: the node would read back as another type.
            $this->w->lose($path, 'frontmatter', null);
        }
        $lines = $this->valueLines($node, $path);
        if (in_array('---', $lines, true)) {
            $this->w->lose($path, 'frontmatter', 'value');
        }
        // C2-B-232: only the first child of the document may use the bare opener; a later block names its format.
        $leading = $path === '/children/0' && !$read->has($node, 'attrs');
        $this->attributeLine($node, $path, $prefix);
        $this->w->emit($prefix, $format === 'yaml' && $leading ? '---' : '---' . $format);
        foreach ($lines as $line) {
            $this->w->lines[] = $prefix . $line;
        }
        $this->w->emit($prefix, '---');
    }

    /**
     * C2-W-058: an include directive in the spelling the renderer shows too (C2-H-171).
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function includeBlock(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $include = new Node('include');
        $include->f = $node instanceof \MarkupCarve\Carve\Ast\Node ? (new ReadonlyInput(kinds: true))->fields($node) : $node;
        $includePath = $read->string($node, 'path') ?? '';
        if ($includePath === '' || str_contains($includePath, "\n")) {
            $this->w->lose($path, 'include', 'path');
        }
        $spellings = $this->w->entry($path)?->optionSpelling?->spellings;
        $this->w->emit($prefix, HtmlRenderer::includeText($include, $spellings === [] ? null : $spellings));
        $this->caption($read->node($node, 'caption'), $path . '/caption', $prefix);
    }

    /**
     * C2-W-056: a link definition.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function linkDefinition(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $lost = $this->blankKey($node, $path);
        $href = $read->string($node, 'href') ?? '';
        $written = '';
        $n = strlen($href);
        for ($i = 0; $i < $n; $i++) {
            if ($href[$i] === '\\' && $i + 1 < $n && str_contains('()\\', $href[$i + 1])) {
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
        $label = (str_starts_with($key, '^') ? ' ' : '') . Inline::definitionLabel($key);
        $line = '[' . $label . ']:' . $sep . $written . $title;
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
     * @param array<mixed> $node
     * @param string $path
     * @param string $line The definition line; a footnote's has a stand-in body.
     *
     * @return void
     */
    private function readDefinitionBack(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $line): void
    {
        $nodeRead = $this->w->read;
        $type = $nodeRead->kind($node);
        $kind = $type === null ? $nodeRead->string($node, 'type') ?? '' : $type->value;
        $tree = $this->w->compare->tree($this->w->compare->read($line . "\n"));
        $read = $nodeRead->children($tree) ?? [];
        $block = count($read) === 1 && is_array($read[0] ?? null) ? $read[0] : null;
        if ($block === null || $type === null || !$nodeRead->is($block, $type)) {
            $this->w->lose($path, $kind, null);

            return;
        }
        $skip = ['type' => true, 'attrs' => true, 'pos' => true, 'children' => true];
        $fields = $node instanceof \MarkupCarve\Carve\Ast\Node ? (new ReadonlyInput(kinds: true))->fields($node) : $node;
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
     * @param array<mixed> $node
     * @param string $path
     *
     * @return bool Whether the key is lost.
     */
    private function blankKey(\MarkupCarve\Carve\Ast\Node|array $node, string $path): bool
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
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function abbreviationDefinition(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $raw = $read->string($node, 'expansion') ?? '';
        $expansion = rtrim(str_replace("\n", ' ', $raw), " \t");
        $key = $read->string($node, 'key') ?? '';
        $line = '*[' . $key . ']: ' . $expansion;
        if ($expansion !== $raw || $expansion === '') {
            $this->w->lose($path, 'abbreviation_def', 'expansion');
        } elseif (preg_match('/^[A-Za-z0-9]+$/', $key) !== 1 || preg_match(self::PLAIN_TEXT, $expansion) !== 1) {
            $this->readDefinitionBack($node, $path, $line);
        }
        $this->w->emit($prefix, $line);
    }

    /**
     * C2-W-159: `{$`, the name, the attributes as the parts of one block, `}: ` and the value on one line. A line break
     * of a supplied value is written as one space and reported.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function snippetDefinition(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $block = BraceBlock::of($node);
        $marker = '{$' . ($read->name($node) ?? '') . ($block === '' ? '' : ' ' . substr($block, 1, -1)) . '}: ';
        $children = $read->childList($node);
        $broken = false;
        $node = $read->withChildren($node, $this->spacedBreaks($children, $broken));
        if ($broken) {
            $this->w->lose($path, 'snippet_definition', null);
        }
        $node = $read->without($node, 'attrs', 'lang', 'dir');
        // C2-B-236: the value keeps the spaces behind the one space of the marker, which go on the marker line as written.
        $spaced = $read->childList($node);
        $first = $spaced[0] ?? null;
        $value = $read->is($first, NodeType::Text) ? $read->value($first) : '';
        $lead = strspn($value, " \t");
        if ($first !== null && $lead > 0 && ($lead < strlen($value) || count($spaced) > 1)) {
            $marker .= substr($value, 0, $lead);
            if ($lead < strlen($value)) {
                $spaced[0] = $read->withValue($first, substr($value, $lead));
            } else {
                array_shift($spaced);
            }
            $node = $read->withChildren($node, $spaced);
        }
        $this->textLeaf($node, $path, $prefix, $marker, '');
    }

    /**
     * The inline nodes with every line break, in any slot, as one space.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node|array<mixed>> $nodes
     * @param bool $broken Set when a break was replaced.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|array<mixed>>
     */
    private function spacedBreaks(array $nodes, bool &$broken): array
    {
        $read = $this->w->read;
        foreach ($nodes as $at => $node) {
            if ($read->isAny($node, [NodeType::SoftBreak, NodeType::HardBreak])) {
                $nodes[$at] = $read->text(' ');
                $broken = true;

                continue;
            }
            foreach ($read->nodeLists($node) as $key => $value) {
                if ($value !== []) {
                    $node = $read->with($node, [$key => $this->spacedBreaks($value, $broken)]);
                }
            }
            $nodes[$at] = $node;
        }

        return $nodes;
    }

    /**
     * C2-W-024, C2-W-027: the blocks of a body behind its marker, the first on the marker line.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param string $mark
     * @param int $width
     * @param bool $tight
     *
     * @return void
     */
    private function body(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix, string $mark, int $width, bool $tight): void
    {
        // C2-B-229: a body opened on the marker line of another body has its content column behind its own marker.
        $behind = $this->leadIndent($prefix);
        $this->w->lead = ($this->w->lead ?? $prefix) . $mark;
        $read = $this->w->read;
        $children = $read->childList($node);
        $first = $children[0] ?? null;
        // A footnote still takes its first description list behind its full marker-line lead.
        if (!$read->is($node, NodeType::ListItem) && $read->is($first, NodeType::DefinitionList)) {
            $width = mb_strlen($mark, 'UTF-8');
        }
        $priorOwner = $this->bodyOwner;
        $this->bodyOwner = $read->is($node, NodeType::DefinitionDescription) ? 'description' : 'body';
        try {
            $this->blocks(
                $children,
                $path . '/children',
                $prefix . str_repeat(' ', $behind + $width),
                $tight,
                $behind === 0 || !$read->is($node, NodeType::ListItem) || !$read->has($node, 'task')
                    ? null : $prefix . str_repeat(' ', $behind + $width),
            );
        } finally {
            $this->bodyOwner = $priorOwner;
        }
        if ($this->w->lead === null) {
            return;
        }
        // C2-W-057: an empty body has no spelling.
        $this->w->lose($path, Kinds::name($node), null);
        $this->w->emit($prefix, '');
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function footnote(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $key = $this->w->read->string($node, 'key') ?? '';
        $mark = '[^' . Inline::definitionLabel($key) . ']: ';
        if (!$this->blankKey($node, $path) && preg_match(self::PLAIN_KEY, $key) !== 1) {
            $this->readDefinitionBack($node, $path, $mark . 'x');
        }
        $this->body($node, $path, $prefix, $mark, 2, false);
    }

    /**
     * The brace block above a list: its attributes, and the start value no marker carries (C2-W-044).
     *
     * @param array<mixed> $node
     * @param string|null $start
     *
     * @return string
     */
    private function listAttributes(\MarkupCarve\Carve\Ast\Node|array $node, ?string $start): string
    {
        return BraceBlock::of($node, $start === null ? [] : ['keys' => [['start', $start]]]);
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function listBlock(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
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
        if (!$tight && count($items) === 1) {
            $this->w->lose($path, 'list', 'spacing');
        }
        $this->untrackedDepth++;
        try {
            foreach ($items as $at => $item) {
                if ($at > 0 && !$tight) {
                    $this->w->emit($prefix, '');
                }
                if ($item instanceof \MarkupCarve\Carve\Ast\Node || is_array($item)) {
                    $this->listItem($item, $path . '/children/' . $at, $prefix, $markers[$at] ?? '-', $tight);
                }
            }
        } finally {
            $this->untrackedDepth--;
        }
    }
}
