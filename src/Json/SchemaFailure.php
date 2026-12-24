<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\NodeType;
use stdClass;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;

/**
 * The reason code of the first AST schema failure (C2-T-080): the schema check reports a pointer and a keyword, and
 * the code follows from the value the pointer names.
 *
 * @internal
 */
final class SchemaFailure
{
    private readonly string $root;

    /**
     * @param \stdClass $decoded The decoded tree or envelope.
     * @param \stdClass $schema The AST schema.
     */
    public function __construct(private readonly stdClass $decoded, private readonly stdClass $schema)
    {
        $this->root = isset($decoded->document) && !isset($decoded->type) ? '/document' : '';
    }

    /**
     * The root `oneOf` of an envelope around a document fails as a whole at `$`: the document branch, then the envelope
     * branch, name the member that is wrong.
     *
     * @param string $first The validator's first error, `path: keyword`.
     */
    public function error(string $first): string
    {
        $branches = $this->schema->oneOf ?? null;
        $document = $this->node('/document');
        if ($this->root === '' || !$this->isDocument($document) || !is_array($branches)) {
            return $first;
        }
        $checks = [[$document, $branches[0] ?? null, '$.document'], [$this->decoded, $branches[1] ?? null, '$']];
        foreach ($checks as [$value, $branch, $path]) {
            $validator = new SchemaValidator($this->schema);
            if (($branch instanceof stdClass || is_bool($branch)) && !$validator->valid($value, $branch, $path)) {
                return $validator->errors[0] ?? $path;
            }
        }

        return $first;
    }

    /**
     * @param string $pointer The RFC 6901 pointer of the failure.
     * @param string $error The validator's error, `path: keyword`.
     */
    public function reason(string $pointer, string $error): TreeErrorReason
    {
        $keyword = explode(': ', $error, 2)[1] ?? '';
        if ($pointer === '/astVersion' || $pointer === $this->root . '/astVersion') {
            return TreeErrorReason::UnsupportedVersion;
        }
        if ($this->root !== '' && !$this->isDocument($this->node($this->root))) {
            return TreeErrorReason::NotATree;
        }
        if (str_starts_with($pointer, '/extensions/') || str_starts_with($pointer, $this->root . '/extensions/')) {
            return TreeErrorReason::InvalidExtension;
        }
        if ($this->root !== '' && $pointer !== $this->root && !str_starts_with($pointer, $this->root . '/')) {
            return TreeErrorReason::InvalidEnvelope;
        }
        if ($this->isEmptyExtensionField($pointer)) {
            return TreeErrorReason::InvalidExtension;
        }
        $value = $this->node($pointer);
        if ($pointer === $this->root && !$this->isDocument($value)) {
            return TreeErrorReason::NotATree;
        }
        if (str_starts_with($keyword, 'additional property') || ($keyword === 'false schema' && $this->inObject($pointer))) {
            return TreeErrorReason::UnknownField;
        }
        $type = $value === null ? null : ($value->type ?? null);
        $type = is_string($type) ? $type : null;
        if ($type === null || str_contains($type, '.') || str_starts_with($keyword, 'required')) {
            return TreeErrorReason::InvalidValue;
        }

        return NodeType::tryFrom($type) === null ? TreeErrorReason::UnknownNodeType : TreeErrorReason::MisplacedNode;
    }

    /**
     * C2-X-046: the pointer of the extension node that lacks a slot the schema requires, or null for another failure.
     * An empty `slots` stays a failure of that field (C2-A-058).
     *
     * @param string $pointer The RFC 6901 pointer of the failure.
     * @param string $error The validator's error, `path: keyword`.
     */
    public function missingSlot(string $pointer, string $error): ?string
    {
        $keyword = explode(': ', $error, 2)[1] ?? '';
        if (!str_starts_with($keyword, 'required ')) {
            return null;
        }
        $owner = $pointer;
        if ($keyword !== 'required slots') {
            $slots = $this->node($pointer);
            if (!str_ends_with($pointer, '/slots') || $slots === null || get_object_vars($slots) === []) {
                return null;
            }
            $owner = substr($pointer, 0, -strlen('/slots'));
        }

        return ($this->node($owner)->type ?? null) === 'block_extension' ? $owner : null;
    }

    /**
     * C2-A-058: an empty `slots`, `props`, `payload` or `resourceIds` of an extension node, or an empty `tabs` slot,
     * breaks a rule of extension nodes.
     */
    private function isEmptyExtensionField(string $pointer): bool
    {
        if (preg_match('~^(.*)(/slots(?=/tabs$))?/(slots|props|payload|resourceIds|(?<=/slots/)tabs)$~sUD', $pointer, $match) !== 1) {
            return false;
        }
        [, $owner, $slots, $field] = $match;
        $node = $this->node($owner);
        $value = $this->node($owner . $slots)->{$field} ?? null;
        // An empty object of a tree given as PHP arrays is an empty list.
        $empty = $value instanceof stdClass ? get_object_vars($value) === [] : $value === [];

        return $empty && in_array($node->type ?? null, ['block_extension', 'inline_extension'], true);
    }

    private function isDocument(?stdClass $value): bool
    {
        return ($value->type ?? null) === 'document' && isset($value->children, $value->astVersion);
    }

    /**
     * Whether the pointer names a member of an object: a field the schema closes with `false`.
     */
    private function inObject(string $pointer): bool
    {
        $cut = strrpos($pointer, '/');

        return $cut !== false && $this->node(substr($pointer, 0, $cut)) !== null;
    }

    /**
     * The object the pointer names, or null where it names no object.
     */
    private function node(string $pointer): ?stdClass
    {
        $value = $this->decoded;
        foreach ($pointer === '' ? [] : explode('/', substr($pointer, 1)) as $segment) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if ($value instanceof stdClass && property_exists($value, $key)) {
                $value = $value->{$key};
            } elseif (is_array($value) && array_key_exists((int)$key, $value)) {
                $value = $value[(int)$key];
            } else {
                return null;
            }
        }

        return $value instanceof stdClass ? $value : null;
    }
}
