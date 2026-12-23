<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-X-023, C2-X-027, C2-X-049: whether the source form of an extension node's record reads back as the node. This is
 * the one place the writer parses what it writes, once per extension node, because the clauses define the spelling by
 * that parse.
 *
 * @internal
 */
final class ExtensionSource
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LINK_REFERENCE_DEFINITION_ABBREVIATION_DEF = [NodeType::LinkReferenceDefinition, NodeType::AbbreviationDef];

    public static function isPlainTitle(string $title): bool
    {
        return preg_match(Position::PLAIN_TITLE, $title) === 1;
    }

    /**
     * The title between the quotes and the body of one written `::: "..."` div.
     *
     * @param string $written
     *
     * @return array{string, string}
     */
    public static function divParts(string $written): array
    {
        $run = strspn($written, Shape::COLON);
        $end = (int)strpos($written, "\n");
        $body = substr($written, $end + 1, -$run - 1);

        return [$end > $run ? substr($written, $run + 2, $end - $run - 3) : '', $body === "\n" ? '' : $body];
    }

    /**
     * C2-B-120: the title part of the opener of a source form: inline content of a div, recorded as it stands between
     * the quotes, and text of a fence. Null where no opener reads the recorded title whole.
     *
     * @param string $form
     * @param mixed $title
     *
     * @return string|null
     */
    public static function titlePart(string $form, mixed $title): ?string
    {
        if (!is_string($title)) {
            return '';
        }
        if ($form !== 'div') {
            return ' ' . BraceBlock::quoted($title);
        }
        $opener = Shape::DIV_FENCE . ' ' . Position::OUTPUT_QUOTE . $title . Position::OUTPUT_QUOTE;
        $end = strlen($opener);
        $read = str_contains($title, "\n") ? null : LineShapes::div($opener, 0, $end);

        return $read?->title === [5, $end - 1] ? substr($opener, 3) : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $text The opener, `source.body` and the closer, or `:name[body]`.
     * @param array<mixed> $extensions The registrations of the caller, `[]` for a writer without the extension.
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State|null $state
     *
     * @return bool
     */
    public static function readsBack(Node $node, string $text, array $extensions, ?State $state = null, string $path = ''): bool
    {
        // The state fixes registrations and link keys for this write. The complete
        // node and spelling distinguish source records with different read-backs.
        $fields = (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->subtree($node);
        $cacheKey = $state === null || $extensions !== $state->extensions ? '' : serialize([$fields, $text]);
        if ($cacheKey !== '' && strlen($cacheKey) <= 4096) {
            $cached = $state->cachedExtensionReadBack($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        } else {
            $cacheKey = '';
        }

        $result = self::checkReadBack($fields, $text, BraceBlock::of($node), $extensions, $state, $path);
        if ($cacheKey !== '') {
            $state->rememberExtensionReadBack($cacheKey, $result);
        }

        return $result;
    }

    /**
     * The read-back of the inline source `$text` of `$node` under the registered `$extensions`, null where its body is
     * not the canonical one (C2-X-026).
     *
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param string $text
     * @param array<object|string> $extensions
     * @param \MarkupCarve\Carve\Writer\State $state
     */
    public static function coreReading(InlineExtension $node, string $text, array $extensions, State $state): ?Document
    {
        $probe = self::withDefinitions($text, $state->labels, $state) . $state->abbreviationLines($text);
        $state->chargeRepair('', 'extension-core', $probe);
        $read = $state->compare->unpositioned($probe);
        $claimed = self::onlyInline($state->compare->tree($read));
        $source = (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->subtree($node)['source'] ?? null;
        if ($claimed === null || !is_array($source) || !self::isClaimed($claimed, $source, $state->labels)) {
            return null;
        }
        if ($extensions === []) {
            return $read;
        }
        $state->chargeRepair('', 'extension-registered', $probe);

        return $state->compare->unpositioned($probe, ['extensions' => $extensions]);
    }

    /**
     * @param array<string, mixed> $node The array form of the node.
     * @param string $text
     * @param string $block The attribute block of the node, which the text of a leaf holds already.
     * @param array<mixed> $extensions
     * @param \MarkupCarve\Carve\Writer\State|null $state
     * @param string $path
     *
     * @return bool
     */
    private static function checkReadBack(
        array $node,
        string $text,
        string $block,
        array $extensions,
        ?State $state,
        string $path,
    ): bool {
        $source = is_array($node['source'] ?? null) ? $node['source'] : [];
        $form = self::str($source, 'form');
        $keys = $state === null ? [] : $state->labels;
        $probe = self::withDefinitions($text, $keys, $state) . ($state?->abbreviationLines($text) ?? '');
        $state?->chargeRepair($path, 'extension-core', $probe);
        $core = self::parse($probe, [], $state);
        $claimed = $form === 'inline' ? self::onlyInline($core) : self::only($core);
        if ($claimed === null || !self::isClaimed($claimed, $source, $keys)) {
            return false;
        }
        $registered = array_filter($extensions, static fn ($extension): bool => is_object($extension) || is_string($extension));
        if (!(new RegisteredMatchers($registered))->has(self::str($node, 'name'))) {
            return true;
        }
        $written = self::asWritten($node, $form, $text, $block, $keys);
        if ($written !== $text) {
            $probe = self::withDefinitions($written, $keys, $state) . ($state?->abbreviationLines($written) ?? '');
        }
        $state?->chargeRepair($path, 'extension-registered', $probe);
        $extended = self::parse($probe, $extensions, $state);
        $back = $form === 'inline' ? self::onlyInline($extended) : self::only($extended);

        return $back !== null && TreeEquality::equal(self::bare($back), self::bare($node));
    }

    /**
     * C2-X-049: a transform is asked with everything the writer writes, as it can read the attributes and the caption.
     *
     * @param array<string, mixed> $node
     * @param string $form
     * @param string $text
     * @param string $block
     * @param array<string, true> $keys
     */
    private static function asWritten(array $node, string $form, string $text, string $block, array $keys): string
    {
        return match ($form) {
            'inline' => $text . $block,
            'leaf' => $text,
            default => ($block === '' ? '' : $block . "\n") . $text . ($form === 'fence' ? self::captionLines($node, $keys) : ''),
        };
    }

    /**
     * The caption that the writer puts below the closer of a claimed fence, which its fallback holds.
     *
     * @param array<string, mixed> $node
     * @param array<string, true> $keys
     */
    private static function captionLines(array $node, array $keys): string
    {
        $fallback = is_array($node['fallback'] ?? null) ? $node['fallback'] : [];
        $code = count($fallback) === 1 && is_array($fallback[0] ?? null) ? $fallback[0] : [];
        $caption = $node['caption'] ?? (($code['type'] ?? null) === NodeType::CodeBlock ? $code['caption'] ?? null : null);
        if ($caption === null) {
            return '';
        }
        $core = ['type' => NodeType::CodeBlock, 'value' => ''];
        $options = ['linkKeys' => $keys];
        $bare = rtrim(Writer::writeBlocks([$core], $options), "\n");

        return substr(Writer::writeBlocks([[...$core, 'caption' => $caption]], $options), strlen($bare) + 1);
    }

    /**
     * @param array<mixed> $node
     * @param array<mixed> $source
     * @param array<string, true> $keys
     *
     * @return bool
     */
    private static function isClaimed(array $node, array $source, array $keys): bool
    {
        $name = self::str($source, 'name');
        $body = self::str($source, 'body');
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];

        return match (self::str($source, 'form')) {
            'fence' => ($node['type'] ?? null) === NodeType::CodeBlock && ($node['syntax'] ?? '') === $name
                && ($node['value'] ?? '') === $body,
            'div' => self::divName($node) === $name && self::isCanonicalDiv($node, self::str($source, 'title'), $body, $keys),
            'inline' => ($node['type'] ?? null) === NodeType::InlineExtension && ($node['name'] ?? '') === $name
                && self::inlineBody($name, $children, $keys) === $body,
            'leaf' => ($node['type'] ?? null) === NodeType::LeafExtension && ($node['name'] ?? '') === $name
                && self::leafBody($name, $children) === $body,
            default => false,
        };
    }

    /**
     * C2-X-026: whether the writer gives the recorded title and body of a div back unchanged.
     *
     * @param array<mixed> $node
     * @param string $title
     * @param string $body
     * @param array<string, true> $keys
     *
     * @return bool
     */
    private static function isCanonicalDiv(array $node, string $title, string $body, array $keys): bool
    {
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        if ($title === '' || self::isPlainTitle($title)) {
            $core = ['type' => NodeType::Div, 'children' => $children];

            return self::divParts(Writer::writeBlocks([$core], ['linkKeys' => $keys]))[1] === $body;
        }
        $core = ['type' => NodeType::Div, 'title' => $node['title'] ?? [], 'children' => $children];

        return self::divParts(Writer::writeBlocks([$core], ['linkKeys' => $keys])) === [$title, $body];
    }

    /**
     * @param array<mixed> $node
     *
     * @return string|null
     */
    private static function divName(array $node): ?string
    {
        $type = $node['type'] ?? null;
        if ($type === NodeType::Admonition || $type === NodeType::Directive) {
            return self::str($node, 'kind');
        }
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $classes = is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [];

        return $type === NodeType::Div && is_string($classes[0] ?? null) ? $classes[0] : null;
    }

    /**
     * C2-X-026: the content as spelled between the brackets of `:name[...]`.
     *
     * @param string $name
     * @param array<mixed> $children
     * @param array<string, true> $keys
     *
     * @return string
     */
    private static function inlineBody(string $name, array $children, array $keys): string
    {
        $core = ['type' => NodeType::InlineExtension, 'name' => $name, 'children' => $children];

        $written = Writer::writeBlocks([['type' => NodeType::Paragraph, 'children' => [$core]]], ['linkKeys' => $keys]);

        return substr(rtrim($written, "\n"), strlen($name) + 2, -1);
    }

    /**
     * C2-B-238: the label as spelled between the brackets of `::name[...]`.
     *
     * @param string $name
     * @param array<mixed> $children
     *
     * @return string
     */
    private static function leafBody(string $name, array $children): string
    {
        $core = ['type' => NodeType::LeafExtension, 'name' => $name, 'children' => $children];

        return substr(rtrim(Writer::writeBlocks([$core]), "\n"), strlen($name) + 3, -1);
    }

    /**
     * @param string $text
     * @param array<mixed> $extensions
     * @param \MarkupCarve\Carve\Writer\State|null $state
     *
     * @return array<mixed>
     */
    private static function parse(string $text, array $extensions, ?State $state): array
    {
        if ($state !== null) {
            ++$state->extensionReadBackParses;
        }
        $compare = $state->compare ?? new CompareSession(new TextWriteContext());

        return $compare->tree($compare->unpositioned($text, $extensions === [] ? [] : ['extensions' => $extensions]));
    }

    /**
     * A string field of a decoded value, empty where it holds none.
     *
     * @param array<mixed> $value
     * @param string $field
     */
    private static function str(array $value, string $field): string
    {
        return (new NodeRead())->stringOf($value[$field] ?? null) ?? '';
    }

    /**
     * The probe needs only definitions whose bracket labels occur in this source form.
     *
     * @param string $text
     * @param array<string, true> $keys
     * @param \MarkupCarve\Carve\Writer\State|null $state
     *
     * @return string
     */
    private static function withDefinitions(string $text, array $keys, ?State $state): string
    {
        if ($keys === [] || !str_contains($text, Atom::OPEN)) {
            return $text;
        }
        $needed = [];
        $start = null;
        $length = strlen($text);
        for ($at = 0; $at < $length; $at++) {
            $quoted = $text[$at] === Atom::ESCAPE;
            if ($quoted && ++$at === $length) {
                break;
            }
            if ($text[$at] === Atom::OPEN && (!$quoted || $start === null)) {
                $start = $at + 1;
            } elseif (!$quoted && $text[$at] === Atom::CLOSE && $start !== null) {
                $key = Chars::fold(substr($text, $start, $at - $start));
                if (isset($keys[$key])) {
                    $needed[$key] = true;
                }
                $start = null;
            }
        }
        // Literal brackets also need the key that keeps them escaped in the canonical spelling.
        preg_match_all('/\[([^\[\]]+)\]/', $text, $matches);
        foreach ($matches[1] as $label) {
            $key = Chars::fold(rtrim($label, Atom::ESCAPE));
            if (isset($keys[$key])) {
                $needed[$key] = true;
            }
        }
        if ($needed === []) {
            return $text;
        }
        $text .= "\n";
        foreach (array_keys($needed) as $key) {
            $text .= "\n" . ($state?->definitionLine((string)$key) ?? Atom::OPEN . $key . "]: /\n");
        }

        return $text;
    }

    /**
     * @param array<mixed> $tree
     *
     * @return array<mixed>|null
     */
    private static function only(array $tree): ?array
    {
        $children = is_array($tree['children'] ?? null) ? $tree['children'] : [];

        $content = array_values(array_filter(
            $children,
            static fn ($node): bool => !is_array($node)
                || !in_array($node['type'] ?? null, self::KINDS_LINK_REFERENCE_DEFINITION_ABBREVIATION_DEF, true),
        ));

        return count($content) === 1 && is_array($content[0]) ? $content[0] : null;
    }

    /**
     * @param array<mixed> $tree
     *
     * @return array<mixed>|null
     */
    private static function onlyInline(array $tree): ?array
    {
        $paragraph = self::only($tree);
        if ($paragraph === null || ($paragraph['type'] ?? null) !== NodeType::Paragraph) {
            return null;
        }

        return self::only($paragraph);
    }

    /**
     * The node without the attributes, which the writer spells apart from the source form (C2-X-027).
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function bare(array $node): array
    {
        unset($node['attrs']);
        $fallback = $node['fallback'] ?? null;
        $source = is_array($node['source'] ?? null) ? $node['source'] : [];
        if (
            ($source['form'] ?? null) === 'fence' && is_array($fallback) && count($fallback) === 1
            && is_array($fallback[0] ?? null)
            && ($fallback[0]['type'] ?? null) === NodeType::CodeBlock && isset($fallback[0]['caption'])
        ) {
            unset($fallback[0]['caption']);
            $node['fallback'] = $fallback;
        }

        return $node;
    }
}
