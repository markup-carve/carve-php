<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Node;

/**
 * One ordered render loss. The array form exists only at the legacy facade boundary.
 *
 * @internal
 */
final class RenderLoss
{
    /**
     * @param string $code
     * @param string $severity
     * @param string $message
     * @param string|null $file
     * @param \MarkupCarve\Carve\Node|null $node
     * @param array<string, string|int> $slots
     * @param string|null $field
     */
    public function __construct(
        public readonly string $code,
        public readonly string $severity,
        public string $message,
        public readonly ?string $file,
        public readonly ?Node $node,
        public readonly array $slots,
        public readonly ?string $field,
    ) {
    }

    /**
     * @return array{code: string, severity: string, message: string, channel: string, file: string|null,
     *     node: \MarkupCarve\Carve\Node|null, slots: array<string, string|int>, field: string|null}
     */
    public function toLegacyEntry(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity,
            'message' => $this->message,
            'channel' => 'render-loss',
            'file' => $this->file,
            'node' => $this->node,
            'slots' => $this->slots,
            'field' => $this->field,
        ];
    }
}
