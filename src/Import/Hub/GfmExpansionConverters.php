<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;

/**
 * The converters that read abbreviation expansions, each built once.
 *
 * @internal
 */
final class GfmExpansionConverters
{
    public readonly GfmAuthoredHtmlRenderer $authored;

    public readonly GfmExpansionReferences $references;

    private ?FormFeedConverter $plain = null;

    private ?FormFeedConverter $referring = null;

    public function __construct()
    {
        $this->authored = new GfmAuthoredHtmlRenderer();
        $this->references = new GfmExpansionReferences();
    }

    public function plain(): FormFeedConverter
    {
        return $this->plain ??= new FormFeedConverter($this->environment());
    }

    /**
     * The converter whose documents hold the definitions `$references` selected.
     */
    public function referring(): FormFeedConverter
    {
        if ($this->referring === null) {
            $environment = $this->environment();
            $this->references->register($environment);
            $this->referring = new FormFeedConverter($environment);
        }

        return $this->referring;
    }

    private function environment(): Environment
    {
        $environment = new Environment(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addRenderer(HtmlInline::class, $this->authored, 10);

        return $environment;
    }
}
