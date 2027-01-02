<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use Closure;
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
     * @phpstan-var (\Closure(array<string, string|int|array<string, string|int|bool|array<int, string>>>): array<string, string>)|null
     */
    private ?Closure $resolver = null;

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

    /**
     * The resolver of the command line, which notes here each file it reads.
     *
     * @phpstan-param \Closure(array<string, string|int|array<string, string|int|bool|array<int, string>>>): array<string, string> $resolver
     *
     * @param \Closure $resolver As `ArrayFileResolver::closure()` returns it.
     */
    public function recording(Closure $resolver): Closure
    {
        $this->resolver = $resolver;

        return $this->record(...);
    }

    /**
     * @param array<string, string|int|array<string, string|int|bool|array<int, string>>> $request
     *
     * @return array<string, string>
     */
    private function record(array $request): array
    {
        $answer = $this->resolver === null ? [] : ($this->resolver)($request);
        $path = $request['path'] ?? null;
        $from = $request['from'] ?? null;
        if (isset($answer['id'])) {
            $this->paths[] = $this->root . '/' . $answer['id'];
        } elseif (($answer['error'] ?? null) === 'non-text' && is_string($path)) {
            $this->paths[] = $this->named($path, is_string($from) ? $from : '');
        }

        return $answer;
    }

    /**
     * @return array<string>
     */
    public function paths(): array
    {
        return $this->paths;
    }

    public function resolve(IncludeRequest $request): IncludeResponse
    {
        $answer = FileResolver::forRoot((string)$this->root)->resolve($request);
        // A file that is too large or no text was read as well.
        $read = $answer->text !== null || in_array($answer->failure, [IncludeFailure::SizeExceeded, IncludeFailure::NonText], true);
        if ($read) {
            $this->paths[] = $answer->id !== null ? $this->root . '/' . $answer->id : $this->named($request->path, (string)$request->from);
        }

        return $answer;
    }

    private function named(string $path, string $from): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        $directory = str_starts_with($from, '/') ? dirname($from) : $this->root . '/' . dirname($from);

        return $directory . '/' . $path;
    }
}
