<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use RuntimeException;

/**
 * The file `--output` names (C2-T-053). The product of the run is collected first, so a run that fails before it has one
 * leaves the file as it was.
 *
 * @internal
 */
final class OutputFile
{
    /**
     * @var resource
     */
    public $product;

    public function __construct(public readonly string $path)
    {
        $product = fopen('php://temp', 'w+b');
        if ($product === false) {
            throw new RuntimeException('no temporary stream');
        }
        $this->product = $product;
    }

    /**
     * Write in place, which keeps a link, the permissions and a device such as `/dev/stdout`.
     *
     * @param bool $failed The run did not end with status 0. What earlier files gave is written then too.
     */
    public function write(bool $failed): bool
    {
        $text = (string)stream_get_contents($this->product, null, 0);
        if ($failed && $text === '') {
            return true;
        }

        return @file_put_contents($this->path, $text) === strlen($text);
    }
}
