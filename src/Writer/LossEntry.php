<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-117: the reports of a lost node and of a lost field.
 *
 * @internal
 */
final readonly class LossEntry
{
    public function node(Node $node, string $path): Diagnostic
    {
        return $this->entry('structure-unspellable', 'a ' . Kinds::name($node) . ' node here', $path);
    }

    public function field(Node $node, string $path, string $field): Diagnostic
    {
        return $this->entry('field-unspellable', "the $field field of a " . Kinds::name($node) . ' node here', $path . '/' . $field);
    }

    /**
     * `$entry` with another path.
     */
    public function at(Diagnostic $entry, string $path): Diagnostic
    {
        return $path === $entry->path ? $entry
            : new Diagnostic($entry->code, $entry->severity, $entry->channel, $entry->message, $path);
    }

    private function entry(string $code, string $what, string $path): Diagnostic
    {
        return new Diagnostic(new RecordCode($code), Severity::Warning, Channel::RenderLoss, "Carve source cannot spell $what", $path);
    }
}
