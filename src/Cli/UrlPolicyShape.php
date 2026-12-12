<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use stdClass;

/**
 * Validates the JSON object shape for CLI URL policy options.
 *
 * @internal
 */
final class UrlPolicyShape
{
    public function validate(string $value): void
    {
        $raw = json_decode($value);
        if (!$raw instanceof stdClass) {
            return;
        }
        foreach (['allow', 'deny'] as $field) {
            if (property_exists($raw, $field) && !is_array($raw->$field)) {
                throw new UsageError('option urlPolicy: not a list of strings');
            }
        }
    }
}
