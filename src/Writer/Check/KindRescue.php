<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * What the kind rescue of C2-W-088 starts from: the bulk candidate and what the failed parses reported or asked for
 * (carve-js `KindRescue`).
 *
 * @internal
 */
final class KindRescue
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $bulk
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $reported Escaped everywhere in their leaf block, by kind.
     * @param list<list<\MarkupCarve\Carve\Writer\Check\ReportedKind>> $kinds Their kinds, each read from its parse.
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $repairs The C2-W-125 repairs the failed parses asked for.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $forms The braced forms those parses asked for.
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $heads The backslashes before the signs that a run of text
     *   joins, which no parse reports.
     */
    public function __construct(
        public readonly Node $document,
        public readonly GroupSnapshot $bulk,
        public readonly array $reported,
        public readonly array $kinds,
        public readonly array $repairs,
        public readonly array $forms,
        public readonly array $heads,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->reported === [] && $this->repairs === [] && $this->forms === [] && $this->heads === [];
    }
}
