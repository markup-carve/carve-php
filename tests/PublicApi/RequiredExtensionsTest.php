<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The parser and renderers call these extensions without a check, so an install without them must fail in Composer.
 */
final class RequiredExtensionsTest extends TestCase
{
    public function testComposerRequiresTheExtensionsTheSourceCalls(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string)file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['require']);

        $called = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            if (preg_match_all('/\b(mb|ctype)_[a-z_]+\(/', (string)file_get_contents($file->getPathname()), $found) > 0) {
                $called += array_fill_keys($found[1], true);
            }
        }

        foreach (['mb' => 'ext-mbstring', 'ctype' => 'ext-ctype'] as $prefix => $extension) {
            self::assertArrayHasKey($prefix, $called);
            self::assertArrayHasKey($extension, $composer['require']);
        }
    }
}
