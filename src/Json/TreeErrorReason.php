<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * The reason codes of `CarveTreeError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum TreeErrorReason: string
{
    case InvalidAnnotations = 'invalid-annotations';
    case InvalidEnvelope = 'invalid-envelope';
    case InvalidExtension = 'invalid-extension';
    case InvalidValue = 'invalid-value';
    case JsonNumber = 'json-number';
    case JsonSyntax = 'json-syntax';
    case MisplacedNode = 'misplaced-node';
    case NotATree = 'not-a-tree';
    case ReaderCheck = 'reader-check';
    case TooDeep = 'too-deep';
    case UnknownField = 'unknown-field';
    case UnknownNodeType = 'unknown-node-type';
    case UnknownRequiredExtension = 'unknown-required-extension';
    case UnsupportedVersion = 'unsupported-version';
}
