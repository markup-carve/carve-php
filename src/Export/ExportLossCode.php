<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * The loss codes only the Markdown, plain-text and ANSI exports report; they are outside the catalog (C2-W-106), and
 * `allowLosses` takes them for an export only.
 */
enum ExportLossCode: string
{
    case MarkdownContainerFlattened = 'markdown-container-flattened';
    case MarkdownCaptionFlattened = 'markdown-caption-flattened';
    case MarkdownAttributesDropped = 'markdown-attributes-dropped';
    case MarkdownAbbreviationDropped = 'markdown-abbreviation-dropped';
    case MarkdownMetadataDropped = 'markdown-metadata-dropped';
    case FenceTitleDropped = 'fence-title-dropped';
    case RawHtmlEscaped = 'raw-html-escaped';
    case TableHeaderRowDemoted = 'table-header-row-demoted';
    case TableHeaderCellDemoted = 'table-header-cell-demoted';
    case ListStyleDropped = 'list-style-dropped';
    case TableSpanFlattened = 'table-span-flattened';
    case RubyFlattened = 'ruby-flattened';
    case EditorialCommentFlattened = 'editorial-comment-flattened';
}
