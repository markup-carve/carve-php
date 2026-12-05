<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * HTML importer adapter selected by the typed options API.
 *
 */
enum Adapter: string
{
    case Generic = 'generic';
    case Tiptap = 'tiptap';
    case Prosemirror = 'prosemirror';
    case Ckeditor = 'ckeditor';
    case Tinymce = 'tinymce';
    case Word = 'word';
    case GoogleDocs = 'google-docs';
}
