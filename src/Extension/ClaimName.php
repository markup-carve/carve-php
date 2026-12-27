<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The claim names of the standard extensions, the keys of `Option\Renderers` and of a host renderer that replaces a
 * standard one (C2-T-010, `data/extensions.json`). `Name` lists the catalog factories under their configuration names.
 */
final class ClaimName
{
    /**
     * @var string
     */
    public const AUTOLINK = 'carve.autolink';

    /**
     * @var string
     */
    public const CITE = 'carve.cite';

    /**
     * @var string
     */
    public const CODE_CALLOUTS = 'carve.codeCallouts';

    /**
     * @var string
     */
    public const CODE_CALLOUTS_CODE = 'carve.codeCallouts.code';

    /**
     * @var string
     */
    public const CODE_CALLOUTS_LIST = 'carve.codeCallouts.list';

    /**
     * @var string
     */
    public const CODE_GROUP = 'carve.codeGroup';

    /**
     * @var string
     */
    public const COLOR_SWATCH = 'carve.colorSwatch';

    /**
     * @var string
     */
    public const DETAILS = 'carve.details';

    /**
     * @var string
     */
    public const EXTERNAL_LINKS = 'carve.externalLinks';

    /**
     * @var string
     */
    public const FENCED_ABC = 'carve.fencedRender.abc';

    /**
     * @var string
     */
    public const FENCED_CHART = 'carve.fencedRender.chart';

    /**
     * @var string
     */
    public const FENCED_D2 = 'carve.fencedRender.d2';

    /**
     * @var string
     */
    public const FENCED_DOT = 'carve.fencedRender.dot';

    /**
     * @var string
     */
    public const FENCED_GRAPHVIZ = 'carve.fencedRender.graphviz';

    /**
     * @var string
     */
    public const FENCED_MERMAID = 'carve.fencedRender.mermaid';

    /**
     * @var string
     */
    public const FENCED_PLANTUML = 'carve.fencedRender.plantuml';

    /**
     * @var string
     */
    public const FENCED_PUML = 'carve.fencedRender.puml';

    /**
     * @var string
     */
    public const FENCED_VEGA_LITE = 'carve.fencedRender.vega-lite';

    /**
     * @var string
     */
    public const FENCED_WAVEDROM = 'carve.fencedRender.wavedrom';

    /**
     * @var string
     */
    public const GLOSSARY = 'carve.glossary';

    /**
     * @var string
     */
    public const HEADING_NUMBERS = 'carve.headingNumbers';

    /**
     * @var string
     */
    public const HEADING_PERMALINKS = 'carve.headingPermalinks';

    /**
     * @var string
     */
    public const HEADING_REFERENCE = 'carve.headingReference';

    /**
     * @var string
     */
    public const IMG_FENCE_IMAGE = 'carve.imgFence.image';

    /**
     * @var string
     */
    public const IMG_FENCE_IMG = 'carve.imgFence.img';

    /**
     * @var string
     */
    public const INDEX = 'carve.index';

    /**
     * @var string
     */
    public const INDEX_TERM = 'carve.indexTerm';

    /**
     * @var string
     */
    public const LIST_TABLE = 'carve.listTable';

    /**
     * @var string
     */
    public const MATH_BLOCK = 'carve.mathBlock';

    /**
     * @var string
     */
    public const REFERENCES = 'carve.references';

    /**
     * @var string
     */
    public const SEMANTIC_SPAN = 'carve.semanticSpan';

    /**
     * @var string
     */
    public const SMART_QUOTES = 'carve.smartQuotes';

    /**
     * @var string
     */
    public const SPOILER = 'carve.spoiler';

    /**
     * @var string
     */
    public const SPOILER_BLOCK = 'carve.spoilerBlock';

    /**
     * @var string
     */
    public const TAB = 'carve.tab';

    /**
     * @var string
     */
    public const TAB_NORMALIZE = 'carve.tabNormalize';

    /**
     * @var string
     */
    public const TABLE_CHART = 'carve.tableChart';

    /**
     * @var string
     */
    public const TABS = 'carve.tabs';

    /**
     * @var string
     */
    public const TERM = 'carve.term';

    /**
     * @var string
     */
    public const TOC = 'carve.toc';

    /**
     * @var string
     */
    public const TOC_PLACEMENT = 'carve.tocPlacement';

    /**
     * @var string
     */
    public const WIKI = 'carve.wiki';
}
