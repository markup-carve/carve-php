<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Tag groups of the HTML Standard's tree construction, as far as the source scan follows it.
 *
 * @internal
 */
final class HtmlTagSets
{
    /**
     * HTML start tags that close an open paragraph in the tree builder.
     *
     * @var array<string, true>
     */
    public const PARAGRAPH_BREAKOUT = [
        'address' => true,
        'article' => true,
        'aside' => true,
        'blockquote' => true,
        'center' => true,
        'dd' => true,
        'details' => true,
        'dialog' => true,
        'dir' => true,
        'div' => true,
        'dl' => true,
        'dt' => true,
        'fieldset' => true,
        'figcaption' => true,
        'figure' => true,
        'footer' => true,
        'form' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'header' => true,
        'hgroup' => true,
        'hr' => true,
        'li' => true,
        'listing' => true,
        'main' => true,
        'menu' => true,
        'nav' => true,
        'ol' => true,
        'p' => true,
        'plaintext' => true,
        'pre' => true,
        'search' => true,
        'section' => true,
        'summary' => true,
        'table' => true,
        'ul' => true,
        'xmp' => true,
    ];

    /**
     * Open elements that hide an outer paragraph from a tag that would close it.
     *
     * @var array<string, true>
     */
    public const PARAGRAPH_SCOPE = [
        'applet' => true,
        'button' => true,
        'caption' => true,
        'marquee' => true,
        'object' => true,
        'table' => true,
        'td' => true,
        'template' => true,
        'th' => true,
    ];

    /**
     * @var array<string, true>
     */
    public const FORMATTING = [
        'a' => true,
        'b' => true,
        'big' => true,
        'code' => true,
        'em' => true,
        'font' => true,
        'i' => true,
        'nobr' => true,
        's' => true,
        'small' => true,
        'strike' => true,
        'strong' => true,
        'tt' => true,
        'u' => true,
    ];

    /**
     * Table children ignored by the HTML5 tree builder outside a table.
     *
     * @var array<string, true>
     */
    public const TABLE_CHILD = [
        'caption' => true,
        'col' => true,
        'colgroup' => true,
        'tbody' => true,
        'td' => true,
        'tfoot' => true,
        'th' => true,
        'thead' => true,
        'tr' => true,
    ];

    /**
     * Open elements whose other children the tree builder puts before the table.
     *
     * @var array<string, true>
     */
    public const TABLE_CONTEXT = [
        'colgroup' => true,
        'table' => true,
        'tbody' => true,
        'tfoot' => true,
        'thead' => true,
        'tr' => true,
    ];

    /**
     * The open elements in which a start tag may be fostered: TABLE_CONTEXT, and a form there.
     *
     * @var array<string, true>
     */
    public const FOSTERING = self::TABLE_CONTEXT + ['form' => true];

    /**
     * Start tags that a table changes, or that change a table.
     *
     * @var array<string, true>
     */
    public const TABLE_PLACED = self::TABLE_CHILD + ['head' => true, 'table' => true];

    /**
     * The elements a table tag leaves open: the tree builder pops everything above the nearest one.
     *
     * @var array<string, array<string, true>>
     */
    public const TABLE_PARENT = [
        'caption' => ['table' => true],
        'col' => ['table' => true, 'colgroup' => true],
        'colgroup' => ['table' => true],
        'tbody' => ['table' => true],
        'td' => ['table' => true, 'tbody' => true, 'tfoot' => true, 'thead' => true, 'tr' => true],
        'tfoot' => ['table' => true],
        'th' => ['table' => true, 'tbody' => true, 'tfoot' => true, 'thead' => true, 'tr' => true],
        'thead' => ['table' => true],
        'tr' => ['table' => true, 'tbody' => true, 'tfoot' => true, 'thead' => true],
    ];

    /**
     * Start tags besides TABLE_CHILD that stay where they are in table context.
     *
     * @var array<string, true>
     */
    public const TABLE_KEEPS = ['form' => true, 'script' => true, 'style' => true, 'template' => true];

    /**
     * HTML start tags that leave SVG or MathML foreign-content mode.
     *
     * @var array<string, true>
     */
    public const FOREIGN_BREAKOUT = [
        'b' => true,
        'big' => true,
        'blockquote' => true,
        'body' => true,
        'br' => true,
        'center' => true,
        'code' => true,
        'dd' => true,
        'div' => true,
        'dl' => true,
        'dt' => true,
        'em' => true,
        'embed' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'head' => true,
        'hr' => true,
        'i' => true,
        'img' => true,
        'li' => true,
        'listing' => true,
        'menu' => true,
        'meta' => true,
        'nobr' => true,
        'ol' => true,
        'p' => true,
        'pre' => true,
        'ruby' => true,
        's' => true,
        'small' => true,
        'span' => true,
        'strong' => true,
        'strike' => true,
        'sub' => true,
        'sup' => true,
        'table' => true,
        'tt' => true,
        'u' => true,
        'ul' => true,
        'var' => true,
    ];

    /**
     * Elements whose content is text up to their own end tag.
     *
     * @var array<string, true>
     */
    public const RAW_TEXT = [
        'iframe' => true,
        'noembed' => true,
        'noframes' => true,
        'plaintext' => true,
        'script' => true,
        'style' => true,
        'textarea' => true,
        'title' => true,
        'xmp' => true,
    ];

    /**
     * Open elements that an end tag without a rule of its own, such as `</span>`, cannot close over.
     *
     * @var array<string, true>
     */
    public const SPECIAL = self::PARAGRAPH_SCOPE + self::TABLE_CHILD + self::RAW_TEXT + [
        'address' => true,
        'article' => true,
        'aside' => true,
        'blockquote' => true,
        'center' => true,
        'dd' => true,
        'details' => true,
        'dir' => true,
        'div' => true,
        'dl' => true,
        'dt' => true,
        'fieldset' => true,
        'figcaption' => true,
        'figure' => true,
        'footer' => true,
        'form' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'header' => true,
        'hgroup' => true,
        'li' => true,
        'listing' => true,
        'main' => true,
        'menu' => true,
        'nav' => true,
        'ol' => true,
        'p' => true,
        'pre' => true,
        'search' => true,
        'section' => true,
        'select' => true,
        'summary' => true,
        'ul' => true,
    ];
}
