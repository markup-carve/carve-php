<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ViewTransform;
use function is_string;

/**
 * `Navigation::externalLinks()`: `target` and `rel` on each link and autolink to an `http` or `https` URL.
 *
 * @internal
 */
final readonly class ExternalLinks implements ViewTransform
{
    private ViewEdit $edit;

    /**
     * @param string $target
     * @param list<string> $rels
     * @param array<string, true> $hosts Internal host names, lowercased.
     */
    public function __construct(private string $target, private array $rels, private array $hosts)
    {
        $this->edit = new ViewEdit();
    }

    public function transform(Document $view): Document
    {
        return ViewRewrite::document($view, function (Node $node): ?array {
            if (!$node instanceof Link && !$node instanceof Autolink) {
                return null;
            }
            $href = $node->href;
            if (!is_string($href) || preg_match('~^https?://~iu', $href) !== 1) {
                return null;
            }
            $host = $this->hosts === [] ? null : parse_url($href, PHP_URL_HOST);
            if ($this->hosts !== [] && (!is_string($host) || isset($this->hosts[strtolower($host)]))) {
                return null;
            }
            $link = $node instanceof Autolink ? $this->edit->asLink($node) : $node;
            $link = $this->target === ''
                ? $this->edit->withoutPair($link, 'target')
                : $this->edit->withPair($link, 'target', $this->target);

            return [$this->edit->withPair($link, 'rel', implode(' ', $this->rels))];
        }, true);
    }
}
