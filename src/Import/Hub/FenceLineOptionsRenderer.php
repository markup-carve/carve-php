<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use InvalidArgumentException;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Renderer\Block\FencedCodeRenderer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\Xml;
use MarkupCarve\Carve\LineOptions\FenceLineOptionsParser;
use Stringable;

/**
 * @internal
 */
final class FenceLineOptionsRenderer implements NodeRendererInterface
{
    private FencedCodeRenderer $ordinary;

    public function __construct()
    {
        $this->ordinary = new FencedCodeRenderer();
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): Stringable
    {
        if (!$node instanceof FencedCode) {
            throw new InvalidArgumentException('Expected a fenced code block');
        }
        $options = (new FenceLineOptionsParser())->fromInfo((string)$node->getInfo());
        if ($options === null || $options->language === null) {
            return $this->ordinary->render($node, $childRenderer);
        }
        $pre = [];
        if ($options->lineNumbers) {
            $pre['class'] = 'line-numbers';
        }
        if ($options->highlight !== null) {
            $pre['data-highlight'] = $options->highlight;
        }
        if ($options->start !== null) {
            $pre['data-line-start'] = $options->start;
        }
        $code = $node->data->getData('attributes');
        $language = $options->language;
        $code->append('class', str_starts_with($language, 'language-') ? $language : 'language-' . $language);

        /** @var array<string, array<string>|bool|string> $codeAttrs */
        $codeAttrs = $code->export();

        return new HtmlElement('pre', $pre, new HtmlElement('code', $codeAttrs, Xml::escape($node->getLiteral())));
    }
}
