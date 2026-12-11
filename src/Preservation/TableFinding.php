<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use JsonSerializable;

/**
 * One degraded table field: a JSON pointer into the assessed tree, the field and the reason.
 */
final class TableFinding implements JsonSerializable
{
    /**
     * @var string
     */
    public const CODE = 'table-field-degraded';

    public function __construct(
        public readonly string $path,
        public readonly TableField $field,
        public readonly TableReason $reason,
    ) {
    }

    /**
     * @return array{code: string, path: string, field: string, reason: string}
     */
    public function jsonSerialize(): array
    {
        return ['code' => self::CODE, 'path' => $this->path, 'field' => $this->field->value, 'reason' => $this->reason->value];
    }
}
