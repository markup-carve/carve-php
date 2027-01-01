<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;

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
     * A label in brackets, and what tells its kind: a plain target, a parenthesis, a brace or a key.
     *
     * @var string
     */
    private const BRACKETS = '/\G\[([^\\\\\]]*+(?:\\\\.[^\\\\\]]*+)*+)\]'
        . '(\((?:[^()<>\\\\\s]*+\))?+|\{|\[([^\\\\\]]*+(?:\\\\.[^\\\\\]]*+)*+)\])?+/s';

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

    private readonly bool $hasLostMarker;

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

    private bool $hasEscapedCitation = false;

    private readonly LiveConstructs $constructs;

    private readonly CopiedExtensions $copied;

    private readonly CopiedCitations $citations;

    /**
     * @var array<string, int> How many references the tree holds of each key.
     */
    private array $references = [];

    /**
     * @var array{array<string, int>, array<string, int>} The counts of constructs and of references without those of the
     *     copied sources.
     */
    private readonly array $own;

    /**
     * @var array<\MarkupCarve\Carve\Writer\CopiedSource> The sources with a report, until the first read tells which stand.
     */
    private array $doubtful = [];

    private readonly LentDefinitions $definitions;

    /**
     * @var array<string, true> The keys of the definitions as a reference is compared with them.
     */
    private readonly array $defined;

    private readonly LiveOrder $order;

    private readonly LiveKeys $keys;

    /**
     * The values of the tree that the write reports. What they read as is part of that report.
     */
    private readonly string $lost;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param bool $escapesCitations Whether a copied citation can take a backslash before it, which keeps a link behind it.
     */
    public function __construct(Document $tree, array $diagnostics, private readonly bool $escapesCitations = true)
    {
        $this->hasLostMarker = $this->losesMarker($tree, $diagnostics);
        $lost = array_map(fn (Diagnostic $entry): string => $this->lostText($tree, (string)$entry->path), $diagnostics);
        $this->lost = implode("\n", $lost);
        $this->keys = new LiveKeys();
        $this->constructs = new LiveConstructs($this->keys);
        $copied = [];
        $this->copied = new CopiedExtensions();
        $walk = $this->add($tree, $copied, new LiveLosses($tree, $diagnostics));
        $this->order = $walk->order;
        $this->own = [$this->counts, $this->references];
        $this->citations = new CopiedCitations($walk->constructs);
        if ($copied !== []) {
            $this->copied->addCore($walk->constructs);
        }
        $this->definitions = new LentDefinitions($tree);
        $defined = array_map(static fn ($key): string => Chars::fold((string)$key), array_keys($this->definitions->targets));
        $this->defined = array_fill_keys($defined, true);
        foreach ($copied as $source) {
            if ($source->isLost) {
                $this->doubtful[] = $source;
            } else {
                $this->citations->addCopied($source->source);
                $this->copied->addCopied($this->addSource($source->source, true), $source->source);
            }
        }
    }

    /**
     * Adds what a copied source holds. It is read with the definitions it names, which are no part of it.
     *
     * @param string $source
     * @param bool $isSetAside Whether `$this->copied` takes the extensions in it.
     * @param array<string, true> $citations The citations that are set aside.
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    private function addSource(string $source, bool $isSetAside, array $citations = []): array
    {
        $lent = $this->definitions->named($source);
        $read = (new ReadbackParse())->tree($source . $this->definitions->links($source), true);
        $copied = [];
        $walk = $this->constructs->in($read, $this->quote(...), $copied);
        $this->addWalk($walk, $isSetAside, $this->citations->in($walk->constructs, $source, $citations));
        if (str_ends_with($source, ']')) {
            $this->copiedTails[substr($source, (int)strrpos($source, '['))] = true;
        }
        // A line that reads as something else added no definition to take back.
        foreach (array_intersect_key($lent, (new LentDefinitions($read))->targets) as $target) {
            foreach (['target' => $target, NodeType::LinkReferenceDefinition->value => mb_strtolower($target)] as $type => $value) {
                $key = $this->keys->verbatim($type, $value);
                $this->counts[$key] = max(0, $this->count($key) - 1);
            }
        }

        return $walk->constructs;
    }

    /**
     * Adds the sources with a report that can stand in `$source`: it holds an extension of theirs that no other one gives.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What `$source` reads as.
     * @param string $source
     */
    private function addDoubtful(array $constructs, string $source): void
    {
        $others = $this->doubtful === [] ? [] : $this->copied->others($constructs, $source);
        $standing = [];
        foreach ($this->doubtful as $copied) {
            $read = $this->constructs->in((new ReadbackParse())->tree($copied->source, true));
            $held = $this->copied->spellings($read->constructs, $copied->source);
            if ($held === [] || array_intersect_key($held, $others) !== []) {
                $this->citations->addCopied($copied->source);
                $standing[] = $copied->source;
            }
        }
        $citations = $standing === [] ? [] : $this->citations->standing($constructs, $source);
        foreach ($standing as $copied) {
            $this->addSource($copied, false, $citations);
        }
        $this->doubtful = [];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Writer\CopiedSource> $copied Takes the sources that the writer copies for nodes of `$tree`.
     * @param \MarkupCarve\Carve\Writer\LiveLosses $losses
     */
    private function add(Document $tree, array &$copied, LiveLosses $losses): LiveWalk
    {
        $walk = $this->constructs->in($tree, $this->quote(...), $copied, $losses);
        $this->addWalk($walk);

        return $walk;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\LiveWalk $walk
     * @param bool $isSetAside
     * @param array<int, true> $cited The ids of the constructs in the citations that are set aside.
     */
    private function addWalk(LiveWalk $walk, bool $isSetAside = false, array $cited = []): void
    {
        foreach ($walk->constructs as $construct) {
            // What is set aside was read alone. What stands behind it there tells no other link apart.
            $isApart = isset($cited[spl_object_id($construct)]) || ($isSetAside && $this->isInExtension($construct->place));
            if (!$isApart) {
                $this->contexts[$construct->contextKey()] = true;
            }
            $this->counts[$construct->key] = $this->count($construct->key) + 1;
            $this->typed[$construct->typedKey()] = true;
            $reference = $this->reference($construct);
            if ($reference !== null) {
                $this->references[$reference] = ($this->references[$reference] ?? 0) + 1;
            }
            $this->hasFootnote = $this->hasFootnote || $construct->type === NodeType::Footnote;
            if ($construct->part === LivePart::Code) {
                $this->codeEnds[$construct->trail] = true;
            }
            if ($construct->place->isSplit()) {
                $this->split[$construct->key] = true;
            }
        }
    }

    private function isInExtension(LivePlace $place): bool
    {
        for ($at = $place; $at !== null; $at = $at->above) {
            if ($at->node instanceof InlineExtension) {
                return true;
            }
        }

        return false;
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
     * Whether a citation before brackets of the tree took a backslash in one of the reads.
     */
    public function hasEscapedCitation(): bool
    {
        return $this->hasEscapedCitation;
    }

    /**
     * How many citations of the tree stand in `$source` as the tree holds them.
     */
    public function wholeCitations(string $source): int
    {
        return $this->citations->whole($source);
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
        $read = (new ReadbackParse())->tree($source, true);
        $walk = $this->constructs->in($read);
        $orders = new LiveOrderPair($this->order, $walk->order);
        $this->addDoubtful($walk->constructs, $source);
        $citations = $this->citations->standing($walk->constructs, $source);
        $standing = $this->copied->in($walk->constructs, $source) + $this->citations->in($walk->constructs, $source, $citations);
        $joined = $this->citations->joined($walk->constructs, $source, $standing);
        if (!$this->escapesCitations) {
            // Only a backslash in such a citation keeps the link behind it then.
            $ends = array_filter($joined, fn (int $end): bool => $this->holdsBrackets($source, $end));
            $citations = $this->citations->withoutEnds($citations, $source, $ends);
            $standing = $this->copied->in($walk->constructs, $source) + $this->citations->in($walk->constructs, $source, $citations);
        }
        $live = [];
        foreach ($walk->constructs as $construct) {
            $copiedEnd = $joined[spl_object_id($construct)] ?? null;
            if ($copiedEnd !== null && !$this->isLostShortcut($source, $copiedEnd)) {
                $isText = !$this->holdsBrackets($source, $copiedEnd);
                $this->hasEscapedCitation = $this->hasEscapedCitation || !$isText;
                if ($isText || $this->escapesCitations) {
                    $live[] = $construct->behindCopied($copiedEnd);

                    continue;
                }
            }
            if (!$this->isReferenceTarget($construct)) {
                $byKey[$construct->key][] = $construct;
            }
        }
        $this->codeBlocks ??= count($byKey[NodeType::CodeBlock->value] ?? []);
        $missing = 0;
        foreach ($this->counts as $key => $wanted) {
            $missing += max(0, $wanted - count($byKey[$key] ?? []));
        }
        foreach ($byKey as $key => $same) {
            foreach ($this->surplus((string)$key, $same, $standing, $orders) as $construct) {
                if ($this->comesFromText($construct, $source) && ($construct->isActive || !$this->isReported($construct, $source))) {
                    $live[] = $construct;
                }
            }
        }
        // Only where nothing else is new: the escapes of the others mostly give the label back.
        if ($live === [] && $citations !== []) {
            $live = $this->takenLabels($walk->constructs, $source, $joined);
        }

        return new LiveReading($source, $live, $missing, $read);
    }

    /**
     * The references that took the label of the link behind them. The count of links does not show them, but there are more
     * references of their key than in the tree. One that starts with a copied citation stays.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What `$source` reads as.
     * @param string $source
     * @param array<int, int> $joined Those that start with a citation, by the id of the construct.
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    private function takenLabels(array $constructs, string $source, array $joined): array
    {
        $counts = [];
        $taken = [];
        foreach ($constructs as $construct) {
            $key = $this->reference($construct);
            if ($key === null) {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($construct->range !== null && $construct->hasOwnRange && ($source[$construct->range[1]] ?? '') === '(') {
                $taken[] = [$key, $construct];
            }
        }
        $new = [];
        foreach ($taken as [$key, $construct]) {
            if ($counts[$key] > ($this->references[$key] ?? 0) && !isset($joined[spl_object_id($construct)])) {
                $new[] = $construct;
            }
        }

        return $new;
    }

    /**
     * Whether a node of the tree can have given the brackets at `$at` of `$source`. A target, a key or a span that no node
     * of the tree holds stands in a text.
     */
    public function holdsBrackets(string $source, int $at): bool
    {
        if (preg_match(self::BRACKETS, $source, $match, 0, $at) !== 1) {
            return false;
        }
        if (preg_match('/^(?:[^\\\\[]|\\\\.)*+\[/s', $match[1]) === 1) {
            // Brackets in brackets: the pattern found an inner end. A backslash before the citation keeps either kind.
            return true;
        }
        [$counts, $references] = $this->own;
        $behind = $match[2] ?? '';
        if ($behind === '(') {
            // Not a plain target.
            return true;
        }
        if (str_starts_with($behind, '(')) {
            return isset($counts[$this->keys->verbatim('target', substr($behind, 1, -1))]);
        }
        if ($behind === '{') {
            return isset($counts[NodeType::Span->value]);
        }
        $key = Chars::fold(($match[3] ?? '') === '' ? $match[1] : $match[3]);

        return isset($references[$key]) || (str_starts_with($key, '^') && isset($counts[NodeType::FootnoteRef->value]));
    }

    /**
     * Whether the brackets at `$at` of `$source` can be a shortcut reference of the tree that has no definition. It is lost
     * with a report, so nothing keeps it.
     */
    private function isLostShortcut(string $source, int $at): bool
    {
        if (preg_match(self::BRACKETS, $source, $match, 0, $at) !== 1) {
            return false;
        }
        $key = Chars::fold($match[1]);
        $isShortcut = ($match[2] ?? '') === '' || (isset($match[3]) && !isset($this->own[1][Chars::fold($match[3] ?: $match[1])]));

        return $isShortcut && isset($this->own[1][$key]) && !isset($this->defined[$key]);
    }

    /**
     * The key of the reference that `$construct` is, or null.
     */
    private function reference(LiveConstruct $construct): ?string
    {
        $node = $construct->place->node;
        $isReference = $construct->part === LivePart::Node && ($node instanceof Link || $node instanceof Image) && $node->key !== null;

        return $isReference ? (new NodeRead())->foldedKey($node) : null;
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
        $keeps = $host instanceof Text;

        return is_string($at) && !$keeps && $isNamed ? $this->unescaped($at) : '';
    }

    /**
     * @param string $key
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $same
     * @param array<int, true> $standing The ids of the constructs in the copied sources. None of them is new.
     * @param \MarkupCarve\Carve\Writer\LiveOrderPair $orders
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    private function surplus(string $key, array $same, array $standing, LiveOrderPair $orders): array
    {
        $wanted = $this->allowed($key);
        if ($standing !== []) {
            $all = count($same);
            $same = array_filter($same, static fn (LiveConstruct $construct): bool => !isset($standing[spl_object_id($construct)]));
            $wanted = max(0, $wanted - $all + count($same));
        }
        if ($wanted === 0) {
            return $same;
        }
        // The node of the tree that holds the same one can be lost.
        $spelled = array_filter($same, $orders->isAtText(...));
        if (count($same) <= $wanted || $spelled !== []) {
            return $spelled;
        }
        // The same construct stands in the tree too: the one at another type of node is the new one, else the one before
        // other letters, else the last one. An unclosed citation is not set aside, so there a key that the tree does not
        // hold tells a new one too.
        $elsewhere = array_filter($same, function (LiveConstruct $construct): bool {
            $reference = $this->citations->hasUnclosed ? $this->reference($construct) : null;

            return !isset($this->typed[$construct->typedKey()]) || ($reference !== null && !isset($this->references[$reference]));
        });

        if ($elsewhere !== []) {
            return $elsewhere;
        }
        $known = array_filter($same, fn (LiveConstruct $construct): bool => isset($this->contexts[$construct->contextKey()]));

        return array_slice([...$known, ...array_diff_key($same, $known)], $wanted);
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
    private function comesFromText(LiveConstruct $construct, string $source): bool
    {
        if ($construct->place->inCell && isset($this->split[$construct->key])) {
            return false;
        }

        return match ($construct->part) {
            // A span that ends where one of the tree ends is that one, or one that the writer joined.
            LivePart::Code => ($this->hasLostMarker || isset($this->quoted[$construct->key]))
                && !isset($this->codeEnds[$construct->trail]),
            LivePart::Node => match ($construct->type) {
                NodeType::Div => $this->isFenced,
                NodeType::DefinitionTerm => $this->count($construct->key) === 0,
                NodeType::Comment => $this->cutsComment($construct, $source),
                NodeType::FootnoteRef => $this->isNoted || !$this->hasFootnote,
                default => true,
            },
            default => true,
        };
    }

    /**
     * Whether what stands behind a braced comment on its line, closing marks aside, is the rest of a comment of the tree. The
     * line comment in front of any other text would take that text in without the brace.
     */
    private function cutsComment(LiveConstruct $construct, string $source): bool
    {
        $end = $construct->range[1] ?? strlen($source);
        $rest = substr($source, $end, strcspn($source, "\r\n", $end));
        $rest = $this->unescaped((string)preg_replace('~(?:[-+*/_\~=^,]?\})+$~D', '', $rest));

        return $rest !== '' && str_contains($this->lost, $rest);
    }

    /**
     * C2-W-124: whether a list marker loses its text. The items behind it are lines of one paragraph then, where the
     * backticks of two texts pair.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private function losesMarker(Document $tree, array $diagnostics): bool
    {
        $read = new NodeRead();
        foreach ($diagnostics as $entry) {
            $node = $entry->knownCode() === DiagnosticCode::StructureUnspellable ? $read->at($tree, (string)$entry->path) : null;
            if ($node instanceof Text && trim($node->value, " \t") === "\r") {
                return true;
            }
        }

        return false;
    }
}
