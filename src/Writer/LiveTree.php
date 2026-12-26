<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The constructs that a written tree holds, which a read-back of its source is compared with.
 *
 * @internal
 */
final class LiveTree
{
    /**
     * @var string
     */
    private const CODE_FENCE = '```';

    /**
     * @var array<string, int> How often the tree holds each construct.
     */
    private array $counts = [];

    /**
     * @var array<string, true> The type of the node at each construct.
     */
    private array $typed = [];

    /**
     * @var array<string, true>
     */
    private array $contexts = [];

    /**
     * @var array<string, int> How often the texts spell each attribute, raw format and target.
     */
    private array $spelled = [];

    /**
     * @var array<string, true> The last letters before each construct of a node.
     */
    private array $nodeTrails = [];

    /**
     * @var array<string, true> The last letters before each attribute, raw format and target that a text spells.
     */
    private array $textTrails = [];

    /**
     * @var array<string, true> The last brackets of the copied sources that end with one.
     */
    private array $copiedTails = [];

    /**
     * @var array<string, true> The code spans that the texts would read as.
     */
    private array $quoted = [];

    /**
     * @var array<string, true> The last letters up to the end of each code span of the tree.
     */
    private array $codeEnds = [];

    /**
     * Whether a text or value holds a div fence.
     */
    private bool $isFenced = false;

    private bool $hasCodeFenceInText = false;

    /**
     * Whether a value of several lines holds a code fence, as a math span or a data cell.
     */
    private bool $hasCodeFenceInValue = false;

    /**
     * Whether a text holds the mark of a footnote.
     */
    private bool $isNoted = false;

    private bool $hasFootnote = false;

    /**
     * How many code blocks the first source reads as.
     */
    private ?int $codeBlocks = null;

    /**
     * @var array<string, true> The constructs that the writer can write twice.
     */
    private array $split = [];

    /**
     * @var array<string, bool>
     */
    private array $reported = [];

    private readonly LiveConstructs $constructs;

    private readonly LiveKeys $keys;

    /**
     * The values of the tree that the write reports. What they read as is part of that report.
     */
    private readonly string $lost;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(Document $tree, array $diagnostics)
    {
        $lost = array_map(fn (Diagnostic $entry): string => $this->lostText($tree, (string)$entry->path), $diagnostics);
        $this->lost = implode("\n", $lost);
        $this->keys = new LiveKeys();
        $this->constructs = new LiveConstructs($this->keys);
        $copied = $this->add($tree);
        $targets = $copied === [] ? [] : $this->targets($tree);
        foreach ($copied as $source) {
            $this->addSource($source, $targets);
        }
    }

    /**
     * @return array<string, string> The target of each definition of `$tree`, by key.
     */
    private function targets(Document $tree): array
    {
        $targets = [];
        foreach ($tree->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $targets[$child->key] = $child->href;
            }
        }

        return $targets;
    }

    /**
     * Adds what a copied source holds. It is read with the definitions it names, which are no part of it.
     *
     * @param string $source
     * @param array<string, string> $targets
     */
    private function addSource(string $source, array $targets): void
    {
        preg_match_all('/\[([^\[\]^][^\[\]]*)\]/', $source, $names);
        $definitions = '';
        $lent = [];
        foreach (array_unique($names[1]) as $name) {
            if (isset($targets[$name])) {
                $definitions .= "\n\n[" . $name . ']: ' . $targets[$name];
                $lent[$name] = $targets[$name];
            }
        }
        $read = (new ReadbackParse())->tree($source . $definitions);
        $this->add($read);
        if (str_ends_with($source, ']')) {
            $this->copiedTails[substr($source, (int)strrpos($source, '['))] = true;
        }
        // A line that reads as something else added no definition to take back.
        foreach (array_intersect_key($lent, $this->targets($read)) as $target) {
            foreach (['target' => $target, NodeType::LinkReferenceDefinition->value => mb_strtolower($target)] as $type => $value) {
                $key = $this->keys->verbatim($type, $value);
                $this->counts[$key] = max(0, $this->count($key) - 1);
            }
        }
    }

    /**
     * @return array<string> The sources that the writer copies for nodes of `$tree`.
     */
    private function add(Document $tree): array
    {
        $copied = [];
        foreach ($this->constructs->in($tree, $this->quote(...), $this->spell(...), $copied) as $construct) {
            $this->counts[$construct->key] = $this->count($construct->key) + 1;
            $this->typed[$construct->typedKey()] = true;
            $this->hasFootnote = $this->hasFootnote || $construct->type === NodeType::Footnote;
            $this->contexts[$construct->contextKey()] = true;
            $this->nodeTrails[$construct->trailKey()] = true;
            if ($construct->part === LivePart::Code) {
                $this->codeEnds[$construct->trail] = true;
            }
            if ($construct->place->isSplit()) {
                $this->split[$construct->key] = true;
            }
        }

        return $copied;
    }

    /**
     * Notes what stands between two backtick runs of one length in the texts of `$nodes`, and which marks they hold.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function quote(array $nodes): void
    {
        $read = new NodeRead();
        $joined = '';
        foreach ($nodes as $node) {
            $value = $read->value($node);
            $this->isFenced = $this->isFenced || str_contains($value, Shape::DIV_FENCE);
            if ($node instanceof Text) {
                $joined .= $value;
            } else {
                $this->hasCodeFenceInValue = $this->hasCodeFenceInValue || str_contains($value, self::CODE_FENCE);
            }
        }
        $this->isFenced = $this->isFenced || str_contains($joined, Shape::DIV_FENCE);
        $this->hasCodeFenceInText = $this->hasCodeFenceInText || str_contains($joined, self::CODE_FENCE);
        $this->isNoted = $this->isNoted || str_contains($joined, '^');
        if (!str_contains($joined, Atom::TICK)) {
            return;
        }
        $parts = (array)preg_split('/(`+)/', $joined, -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($at = 1, $last = count($parts) - 2; $at < $last; $at += 2) {
            if ($parts[$at] === $parts[$at + 2]) {
                $this->quoted[$this->keys->verbatim('code', (string)$parts[$at + 1])] = true;
            }
        }
    }

    /**
     * Notes what `$value`, which stands behind the letters `$before`, can read as.
     */
    private function spell(string $value, string $before): void
    {
        $letters = new LiveLetters();
        $from = 0;
        foreach ((new LivePlaces($value, LinkMark::Open))->spelledKeys() as [$key, $at]) {
            $this->spelled[$key] = ($this->spelled[$key] ?? 0) + 1;
            $before = $letters->last($before . $letters->of(substr($value, $from, $at - $from)));
            $this->textTrails[$before . ' ' . $key] = true;
            $from = $at;
        }
    }

    /**
     * Whether a copied source ends with the brackets `$tail`.
     */
    public function isCopiedTail(string $tail): bool
    {
        return isset($this->copiedTails[$tail]);
    }

    public function count(string $key): int
    {
        return $this->counts[$key] ?? 0;
    }

    /**
     * What `$source` gives that the tree does not hold.
     */
    public function read(string $source): LiveReading
    {
        $byKey = [];
        $inTexts = [];
        $spell = static function (string $value) use (&$inTexts): void {
            foreach ((new LivePlaces($value, LinkMark::Open))->spelledKeys() as [$key]) {
                $inTexts[$key] = ($inTexts[$key] ?? 0) + 1;
            }
        };
        foreach ($this->constructs->in((new ReadbackParse())->tree($source, true), value: $spell) as $construct) {
            if (!$this->isReferenceTarget($construct)) {
                $byKey[$construct->key][] = $construct;
            }
        }
        $this->codeBlocks ??= count($byKey[NodeType::CodeBlock->value] ?? []);
        $missing = 0;
        foreach ($this->counts as $key => $wanted) {
            $missing += max(0, $wanted - count($byKey[$key] ?? []));
        }
        $live = [];
        foreach ($byKey as $key => $same) {
            foreach ($this->surplus((string)$key, $same, $inTexts) as $construct) {
                if ($this->comesFromText($construct) && ($construct->isActive || !$this->isReported($construct, $source))) {
                    $live[] = $construct;
                }
            }
        }

        return new LiveReading($source, $live, $missing);
    }

    /**
     * Whether `$construct` is the target of a reference, which its definition gives.
     */
    private function isReferenceTarget(LiveConstruct $construct): bool
    {
        $node = $construct->place->node;

        return $construct->part === LivePart::Target && ($node instanceof Link || $node instanceof Image) && $node->key !== null;
    }

    /**
     * Whether an element is known: it stands in a reported value, or in the place of a node with its attributes.
     */
    private function isReported(LiveConstruct $construct, string $source): bool
    {
        foreach ($this->keys->of($construct->place->node) as $key) {
            if (isset($this->counts[$key])) {
                return true;
            }
        }
        if ($construct->range === null) {
            return false;
        }
        $text = $this->unescaped(substr($source, $construct->range[0], $construct->range[1] - $construct->range[0]));

        return $this->reported[$text] ??= str_contains($this->lost, $text);
    }

    /**
     * `$value` without the backslashes and blanks that its spelling can add.
     */
    private function unescaped(string $value): string
    {
        return (string)preg_replace('/[\\\\\s]+/', '', $value);
    }

    /**
     * The value or the key of a node that `$path` reports as lost. Only a text that lost the blanks at its ends has none
     * of its escapes to keep.
     */
    private function lostText(Document $tree, string $path): string
    {
        $at = $tree;
        $host = null;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $host = $at;
            $at = is_array($at) ? $at[$step] ?? null : (is_object($at) ? $at->{$step} ?? null : null);
        }
        if ($at instanceof Node) {
            $at = (new NodeRead())->string($at, 'key');
        }

        $isNamed = !str_contains($path, '/') || preg_match('~/(?:value|\d+)$~', $path) === 1;
        $keeps = $host instanceof Text && is_string($at) && (str_contains($at, "\n") || trim($at) === $at);

        return is_string($at) && !$keeps && $isNamed ? $this->unescaped($at) : '';
    }

    /**
     * @param string $key
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $same
     * @param array<string, int> $inTexts How often the texts of the source spell each key.
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    private function surplus(string $key, array $same, array $inTexts): array
    {
        $wanted = $this->allowed($key);
        if ($wanted === 0) {
            return $same;
        }
        $spelled = $this->spelledOf($same, $inTexts);
        if (count($same) <= $wanted || $spelled !== []) {
            return $spelled;
        }
        // The same construct stands in the tree too: the one at another type of node is the new one, else the one before
        // other letters, else the last one.
        $elsewhere = array_filter($same, fn (LiveConstruct $construct): bool => !isset($this->typed[$construct->typedKey()]));

        if ($elsewhere !== []) {
            return $elsewhere;
        }
        $known = array_filter($same, fn (LiveConstruct $construct): bool => isset($this->contexts[$construct->contextKey()]));

        return array_slice([...$known, ...array_diff_key($same, $known)], $wanted);
    }

    /**
     * The constructs of `$same` that a text of the tree spells, where the texts of the source spell fewer: the node of the
     * tree that holds the same one can be lost. The letters before a construct tell which it is.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $same
     * @param array<string, int> $inTexts
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    private function spelledOf(array $same, array $inTexts): array
    {
        $first = $same[array_key_first($same) ?? 0] ?? null;
        $spelling = $first?->spelledKey() ?? '';
        $lacking = ($this->spelled[$spelling] ?? 0) - ($inTexts[$spelling] ?? 0);
        if ($lacking <= 0) {
            return [];
        }
        $unknown = array_filter($same, fn (LiveConstruct $construct): bool => !isset($this->nodeTrails[$construct->trailKey()]));
        $spelled = array_filter(
            $unknown,
            fn (LiveConstruct $construct): bool => isset($this->textTrails[$construct->trail . ' ' . $spelling]),
        );

        // A lost raw node leaves its format in the text, so other letters lead to the next one.
        return $spelled !== [] || $first?->part !== LivePart::Raw ? $spelled : array_slice($unknown, -$lacking);
    }

    /**
     * How many constructs of `$key` can stay. A fence in a math span gives a code block that stays; an escape gives none.
     */
    private function allowed(string $key): int
    {
        $isFenced = $key === NodeType::CodeBlock->value && $this->hasCodeFenceInValue && !$this->hasCodeFenceInText;

        return max($this->count($key), $isFenced ? (int)$this->codeBlocks : 0);
    }

    /**
     * Whether a backslash can take `$construct` back. A code span with another value is mostly one that the writer joined,
     * a div can stand at a fence of the writer, a term where the writer splits a list, and a reference where a footnote lost
     * its body.
     */
    private function comesFromText(LiveConstruct $construct): bool
    {
        if ($construct->place->inCell && isset($this->split[$construct->key])) {
            return false;
        }

        return match ($construct->part) {
            // A span that ends where one of the tree ends is that one, or one that the writer joined.
            LivePart::Code => isset($this->quoted[$construct->key]) && !isset($this->codeEnds[$construct->trail]),
            LivePart::Node => match ($construct->type) {
                NodeType::Div => $this->isFenced,
                NodeType::DefinitionTerm => $this->count($construct->key) === 0,
                NodeType::FootnoteRef => $this->isNoted || !$this->hasFootnote,
                default => true,
            },
            default => true,
        };
    }
}
