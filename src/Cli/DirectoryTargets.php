<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\FragmentTargets;
use MarkupCarve\Carve\Import\HeadingAnchors;
use MarkupCarve\Carve\Import\HeadingTargets;
use MarkupCarve\Carve\Options;
use RuntimeException;

/**
 * The fragment targets of the converted files of a directory import, read when a link first names the file.
 *
 * @internal
 */
final class DirectoryTargets
{
    /**
     * @var array<string, \MarkupCarve\Carve\Import\FragmentTargets>
     */
    private array $read = [];

    /**
     * @var array<string, true>
     */
    private readonly array $files;

    /**
     * @param string $stage The directory of the converted tree.
     * @param list<string> $files The converted files in it, without the assets.
     */
    public function __construct(private readonly string $stage, array $files)
    {
        $this->files = array_fill_keys($files, true);
    }

    public function of(string $file): ?FragmentTargets
    {
        if (!isset($this->files[$file])) {
            return null;
        }

        return $this->read[$file] ??= $this->targets($file);
    }

    private function targets(string $file): FragmentTargets
    {
        $source = file_get_contents($this->stage . '/' . $file);
        if ($source === false) {
            throw new RuntimeException('cannot read converted output');
        }
        $document = Carve::parse($source);
        [$ids, $aliases] = HeadingTargets::fromHtml(Carve::render($document, new Options(rawHtml: true)));

        // The text and not the tree stays in memory for each file that links name.
        return new FragmentTargets($ids, $aliases, (new HeadingAnchors($document))->ids(), static fn (): Document => Carve::parse($source));
    }
}
