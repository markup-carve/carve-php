<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-H-187, C2-H-217 and C2-H-227. Read the source of each template with the ordinary block reader.
 *
 * @internal
 */
final class Templates
{
    /**
     * @var array<string, class-string>
     */
    private const TYPES = [
        'data-carve-abbreviations' => AbbreviationDef::class,
        'data-carve-snippets' => SnippetDefinition::class,
        'data-carve-frontmatter' => Frontmatter::class,
    ];

    /**
     * Reads every template that stands where a render writes one: among the children of the document, or of a section
     * it opened at a heading.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    public static function collect(array $nodes, ImportContext $context): void
    {
        foreach ($nodes as $node) {
            if (!$node->isElement() || $node->foreign) {
                continue;
            }
            $carrier = $node->name === 'template' ? self::carrierOf($node) : null;
            if ($carrier !== null) {
                $found = self::read($node, $context, $carrier) ?? [];
                $context->templates[$node] = $found;
                foreach ($found as $definition) {
                    if ($definition['type'] === 'abbreviation_def') {
                        $context->abbreviations[J::str($definition, 'key')] ??= $definition;
                    }
                }
            } elseif (
                in_array($node->name, ['html', 'body'], true)
                || ($node->name === 'section' && !Notes::isSection($node) && self::opensAtHeading($node))
            ) {
                self::collect($node->children, $context);
            }
        }
    }

    private static function opensAtHeading(HtmlNode $section): bool
    {
        foreach ($section->children as $child) {
            if ($child->isBlank()) {
                continue;
            }

            return BlockReader::headingLevel($child) !== null;
        }

        return false;
    }

    /**
     * The first recognized template carrier.
     */
    public static function carrierOf(HtmlNode $node): ?string
    {
        foreach (self::TYPES as $name => $type) {
            if ($node->has($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return array<array<string, mixed>>|null
     */
    private static function read(HtmlNode $node, ImportContext $context, string $carrier): ?array
    {
        $names = array_intersect_key(self::TYPES, $node->attrs);
        if (count($names) > 1) {
            foreach ($names as $name => $type) {
                $context->ignoredCarrier($node, $name, 'the template has conflicting carriers');
            }

            return null;
        }
        $type = self::TYPES[$carrier];
        if ($type === Frontmatter::class) {
            foreach (array_keys($node->attrs) as $name) {
                if ($name !== $carrier && Attrs::isCarrier((string)$name)) {
                    $context->ignoredCarrier($node, (string)$name, 'not read on a frontmatter template');
                }
            }
        }
        $text = '';
        foreach ($node->content ?? [] as $child) {
            if (!$child->isText()) {
                $context->ignoredCarrier($node, $carrier, 'the template holds markup');

                return null;
            }
            $text .= $child->name;
        }
        $input = new ReadonlyInput(positions: false);
        $out = [];
        foreach (Carve::parse($text, positions: false)->children as $child) {
            if (!$child instanceof $type) {
                $out = [];

                break;
            }
            $out[] = $input->subtree($child);
        }
        if ($out === []) {
            $context->ignoredCarrier($node, $carrier, 'the template does not hold only the required blocks');

            return null;
        }
        if ($carrier === 'data-carve-snippets') {
            Snippets::scope($node, $context);
        }

        return $out;
    }
}
