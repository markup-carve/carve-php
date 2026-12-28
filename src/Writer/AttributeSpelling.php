<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;

/**
 * C2-W-050, C2-W-117: an attribute block is one line, and a `}` behind the language ends it. A value that breaks the block
 * would turn it into text, or into other attributes, so the block is written from the nearest values it can hold.
 *
 * @internal
 */
final readonly class AttributeSpelling
{
    /**
     * C2-I-030.
     *
     * @var string
     */
    private const LANGUAGE_TAG = '/^(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?$/D';

    /**
     * @var string The characters that part one class from the next.
     */
    private const CLASS_BREAKS = " \t\n";

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\CoreSources|null $sources Tells the extensions with a registered matcher.
     */
    public function __construct(private NodeRead $read, private ?CoreSources $sources)
    {
    }

    /**
     * The fields of `$node` that hold a value `of()` changes, except for a key value, which has a path of its own.
     *
     * @return array<string>
     */
    public function changedFields(Node $node): array
    {
        $attrs = $node->attrs ?? null;
        $lost = ($attrs instanceof Attributes || $attrs instanceof SnippetDefinitionAttrs) && $this->breaksLine($attrs)
            ? ['attrs'] : [];
        $language = $node->lang ?? null;
        if (is_string($language) && !$this->isTag($language)) {
            $lost[] = 'lang';
        }

        return $lost === [] || $this->isHost($node) ? $lost : [];
    }

    /**
     * Whether a class of `$node` reads back as another set of classes.
     */
    public function splitsClass(Node $node): bool
    {
        $attrs = $node->attrs ?? null;
        if (!$attrs instanceof Attributes && !$attrs instanceof SnippetDefinitionAttrs) {
            return false;
        }
        foreach ($attrs->classes ?? [] as $class) {
            if ($class === '' || strpbrk($class, self::CLASS_BREAKS) !== false) {
                return $this->isHost($node);
            }
        }

        return false;
    }

    private function breaksLine(Attributes|SnippetDefinitionAttrs $attrs): bool
    {
        if ($attrs instanceof Attributes && $attrs->id !== null && str_contains($attrs->id, "\n")) {
            return true;
        }
        foreach ($attrs->classes ?? [] as $class) {
            if (str_contains($class, "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$node` with a space for each line feed of its attributes, and without a language that is no language tag. Null where
     * nothing changes.
     */
    public function of(Node $node): ?Node
    {
        $changes = [];
        $attrs = $node->attrs ?? null;
        if ($attrs instanceof Attributes || $attrs instanceof SnippetDefinitionAttrs) {
            $spelled = $this->attributes($attrs, $this->isHost($node));
            if ($spelled !== $attrs) {
                $changes['attrs'] = $spelled;
            }
        }
        if ($this->isHost($node) && !$this->isTag($this->read->lang($node))) {
            $changes['lang'] = null;
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    private function attributes(
        Attributes|SnippetDefinitionAttrs $attrs,
        bool $isHost,
    ): Attributes|SnippetDefinitionAttrs {
        $pairs = $attrs->keyValues ?? [];
        foreach ($pairs as $at => [$key, $value]) {
            if (BraceBlock::isKey($key)) {
                $pairs[$at][1] = $this->oneLine($value);
            }
        }
        if ($pairs !== ($attrs->keyValues ?? [])) {
            $attrs = $attrs->withKeyValues($pairs);
        }
        if (!$isHost) {
            return $attrs;
        }
        $classes = array_map($this->oneLine(...), $attrs->classes ?? []);
        if ($classes !== ($attrs->classes ?? [])) {
            $attrs = $attrs->withClasses($classes);
        }

        return $attrs instanceof Attributes && $attrs->id !== null && str_contains($attrs->id, "\n")
            ? $attrs->withId($this->oneLine($attrs->id)) : $attrs;
    }

    private function oneLine(string $value): string
    {
        return str_replace("\n", ' ', $value);
    }

    private function isTag(?string $language): bool
    {
        return $language === null || preg_match(self::LANGUAGE_TAG, $language) === 1;
    }

    /**
     * Whether the attributes and the language of `$node` are written. C2-X-049: the source of a registered extension has to
     * read back as an equal node, so such a value refuses it.
     */
    private function isHost(Node $node): bool
    {
        return (!isset(Inline::NO_HOSTS[$node->type()->value]) || ($node instanceof Comment && $node->form === CommentForm::Block))
            && $this->sources?->isRegistered($node) !== true;
    }
}
