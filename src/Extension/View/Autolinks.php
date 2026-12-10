<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ViewTransform;
use function strlen;

/**
 * `Navigation::autolink()`: bare URLs and email addresses in the text of the view become autolinks, except inside
 * links, images, cross-references and code.
 *
 * @internal
 */
final readonly class Autolinks implements ViewTransform
{
    private ViewEdit $edit;

    public function __construct(private ?string $pattern)
    {
        $this->edit = new ViewEdit();
    }

    public function transform(Document $view): Document
    {
        if ($this->pattern === null) {
            return $view;
        }

        return ViewRewrite::document(
            $view,
            fn (Node $node): ?array => $node instanceof Text ? $this->linked($node->value, $this->pattern) : null,
            true,
            enter: static fn (Node $node): bool => !$node instanceof Link && !$node instanceof Autolink && !$node instanceof Image
                && !$node instanceof Xref && !$node instanceof Code && !$node instanceof RawInline && !$node instanceof Math
                && !$node instanceof LiteralInline,
        );
    }

    /**
     * @return list<object>|null
     */
    private function linked(string $text, string $pattern): ?array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }
        $out = [];
        $last = 0;
        foreach ($matches[0] as [$found, $at]) {
            if ($at > $last) {
                $out[] = $this->edit->text(substr($text, $last, $at - $last));
            }
            $bare = !str_contains($found, '://') && !str_starts_with($found, 'mailto:');
            $out[] = $bare ? new Autolink('mailto:' . $found, $found) : new Autolink($found);
            $last = $at + strlen($found);
        }
        if ($last < strlen($text)) {
            $out[] = $this->edit->text(substr($text, $last));
        }

        return $out;
    }
}
