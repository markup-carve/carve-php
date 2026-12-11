<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * The export targets of the engine (carve-js `ExportTarget`): an extension registers an exporter for one with
 * `ExtensionDefinition::withExporter()`, and `ExportHost::$target` names the one being written.
 */
enum ExportTarget: string
{
    case Markdown = 'markdown';
    case Plain = 'plain';
    case Ansi = 'ansi';
}
