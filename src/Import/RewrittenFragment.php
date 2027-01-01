<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * The diagnostic of a link fragment that an import rewrote to the id of a heading.
 *
 * @internal
 */
final class RewrittenFragment
{
    /**
     * @param string $fragment The decoded fragment.
     * @param string $id
     * @param bool $isAlias Whether the id matches the fragment in another case.
     * @param string $path
     */
    public function diagnostic(string $fragment, string $id, bool $isAlias, string $path): Diagnostic
    {
        $reason = $isAlias ? 'the one heading id it matches without regard to case' : 'the id of the heading with that GitHub anchor';

        return new Diagnostic(
            new RecordCode('link-fragment-case-rewritten'),
            Severity::Hint,
            Channel::Parse,
            'Rewrote link fragment #' . $fragment . ' to #' . HeadingFragmentRewrite::encoded($id) . ', ' . $reason . '.',
            $path,
        );
    }
}
