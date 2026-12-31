<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Node;

/**
 * One ordered render loss. The array form exists only at the legacy facade boundary.
 *
 * @internal
 */
final class RenderLoss
{
    /**
     * Set when the loss was held back until a later node reported.
     */
    public bool $released = false;

    /**
     * The definition that the reference `$at` with a denied destination resolved to.
     */
    public ?LinkReferenceDefinition $definition = null;

    /**
     * @param string $code
     * @param string $severity
     * @param string $message
     * @param string|null $file
     * @param \MarkupCarve\Carve\Node|null $node
     * @param array<string, string|int> $slots
     * @param string|null $field
     * @param \MarkupCarve\Carve\Ast\Node|null $at The readonly node of a render of readonly nodes.
     */
    public function __construct(
        public readonly string $code,
        public readonly string $severity,
        public string $message,
        public readonly ?string $file,
        public readonly ?Node $node,
        public readonly array $slots,
        public readonly ?string $field,
        public readonly ?TypedNode $at = null,
    ) {
    }

    /**
     * The same loss on `$at`.
     */
    public function locatedAt(TypedNode $at): self
    {
        if ($at === $this->at) {
            return $this;
        }

        $loss = new self($this->code, $this->severity, $this->message, $this->file, $this->node, $this->slots, $this->field, $at);
        $loss->definition = $this->definition;

        return $loss;
    }
}
