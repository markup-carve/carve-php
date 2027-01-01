<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `ext-dom` is suggested, not required: an import that reads HTML names it, whatever the input holds.
 */
final class HubWithoutDomTest extends TestCase
{
    #[DataProvider('formats')]
    public function testTheRefusalNamesTheExtension(string $host): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'use MarkupCarve\Carve\Carve; use MarkupCarve\Carve\Option\ImportFormat; use MarkupCarve\Carve\Option\PhpImport;'
            . 'if (class_exists("DOMDocument")) { echo "has dom"; exit; }'
            . 'try { Carve::importDocument("![^[]]()", null, ' . $host . '); echo "imported"; }'
            . 'catch (Throwable $error) { echo $error->getMessage(); }';
        $command = [PHP_BINARY, '-n'];
        foreach (['mbstring', 'ctype', 'tokenizer'] as $name) {
            if (is_file(ini_get('extension_dir') . '/' . $name . '.so')) {
                array_push($command, '-d', 'extension=' . $name);
            }
        }
        $process = proc_open([...$command, '-r', $code], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        proc_close($process);

        // A PHP with `ext-dom` compiled in cannot run without it.
        self::assertContains($output, ['HTML import requires the PHP DOM extension (ext-dom)', 'has dom']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formats(): array
    {
        return [
            'Markdown' => ['new PhpImport(ImportFormat::Markdown, inlineFootnotes: true)'],
            'GFM' => ['new PhpImport(ImportFormat::Gfm, inlineFootnotes: true)'],
            'Djot' => ['new PhpImport(ImportFormat::Djot)'],
            'HTML' => ['new PhpImport(ImportFormat::Html)'],
        ];
    }
}
