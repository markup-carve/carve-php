<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\FileResolver;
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
        if ($answer->text !== null && $answer->id !== null) {
            $this->paths[] = $this->root . '/' . $answer->id;
        }

        return $answer;
    }
}
