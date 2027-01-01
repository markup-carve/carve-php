<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;

/**
 * The files that the includes of an input read, also where the include does not expand afterwards (C2-T-015).
 *
 * @internal
 */
final class IncludedFiles implements IncludeResolver
{
    /**
     * @var array<string>
     */
    private array $paths = [];

    /**
     * @param string|null $root The include root, null where the run expands no includes.
     */
    public function __construct(private readonly ?string $root)
    {
    }

    /**
     * @return array<string>
     */
    public function of(string $source, Options $options): array
    {
        if ($this->root === null || !$options->includes instanceof Includes) {
            return [];
        }
        $includes = new Includes($this, $options->includes->file);
        Carve::parse($source, new Options(extensions: $options->extensions, headingIds: $options->headingIds, includes: $includes));

        return $this->paths;
    }

    public function resolve(IncludeRequest $request): IncludeResponse
    {
        $answer = FileResolver::forRoot((string)$this->root)->resolve($request);
        // A file that is too large or no text was read as well.
        $read = $answer->text !== null || in_array($answer->failure, [IncludeFailure::SizeExceeded, IncludeFailure::NonText], true);
        if ($read) {
            $this->paths[] = $answer->id !== null ? $this->root . '/' . $answer->id : $this->named($request);
        }

        return $answer;
    }

    private function named(IncludeRequest $request): string
    {
        if (str_starts_with($request->path, '/')) {
            return $request->path;
        }
        $from = (string)$request->from;
        $directory = str_starts_with($from, '/') ? dirname($from) : $this->root . '/' . dirname($from);

        return $directory . '/' . $request->path;
    }
}
