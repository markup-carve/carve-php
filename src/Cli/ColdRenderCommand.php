<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use Closure;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineReplay;
use MarkupCarve\Carve\Html\RenderFacts;
use MarkupCarve\Carve\Html\SourceRoute;
use MarkupCarve\Carve\Include\ArrayFileResolver;
use MarkupCarve\Carve\RenderResult;

/**
 * A single default file render can start without compiling the general command and its option handlers.
 * The general command remains responsible for flags, reports, input errors, and diagnostic output.
 *
 * @internal
 */
final class ColdRenderCommand
{
    private bool $unsafeInclude = false;

    /**
     * @var \Closure(array<string, string|int|array<string, string|int|bool|array<int, string>>>): array<string, string>
     */
    private Closure $resolver;

    public function __construct(private readonly RenderFacts $facts = new RenderFacts())
    {
    }

    /**
     * @param string $path
     * @param string $source
     * @param resource $out
     * @param resource $err
     */
    public function tryFile(string $path, string $source, $out, $err): ?int
    {
        $route = new SourceRoute();
        if (str_contains($source, '+') && !$route->internal($source)) {
            return null;
        }
        $plain = $route->cliPlain($source, false);
        if ($plain !== null) {
            return (new StandardOutput($out))->finish($err, $plain . "\n");
        }
        if (!str_contains($source, '{{')) {
            try {
                $result = Engine::renderWithDiagnostics($source, parseEntries: false, replay: new EngineReplay(facts: $this->facts));
            } catch (CarveInputError|CarveOptionError) {
                return null;
            }

            return $this->output($result, $out, $err);
        }

        return $this->included($path, $source, $out, $err);
    }

    /**
     * @param string $path
     * @param string $source
     * @param resource $out
     * @param resource $err
     */
    private function included(string $path, string $source, $out, $err): ?int
    {
        $root = realpath(dirname($path));
        $entry = realpath($path);
        if ($root === false) {
            return null;
        }
        $inside = $entry !== false && ($entry === $root || str_starts_with($entry, $root . '/'));
        $id = $entry === false ? null : ($inside ? ltrim(substr($entry, strlen($root)), '/') : $entry);
        $this->resolver = ArrayFileResolver::closure($root);
        $options = ['includes' => ['resolver' => $this->resolve(...), 'file' => $id]];
        try {
            $result = Engine::renderWithDiagnostics($source, $options, parseEntries: false, replay: new EngineReplay(facts: $this->facts));
        } catch (CarveInputError|CarveOptionError) {
            return null;
        }

        return $this->unsafeInclude ? null : $this->output($result, $out, $err);
    }

    /**
     * @param \MarkupCarve\Carve\RenderResult $result
     * @param resource $out
     * @param resource $err
     */
    private function output(RenderResult $result, $out, $err): ?int
    {
        if ($result->diagnostics !== [] || $result->suppressedDiagnostics !== 0) {
            return null;
        }
        $status = (new StandardOutput($out))->finish($err, $result->html . "\n");
        if ($status === 0 && $this->facts->escapedRawHtml) {
            @fwrite($err, ErrorOutput::RAW_HTML_NOTE);
        }

        return $status;
    }

    /**
     * @param array<string, string|int|array<string, string|int|bool|array<int, string>>> $request
     *
     * @return array<string, string>
     */
    private function resolve(array $request): array
    {
        $answer = ($this->resolver)($request);
        if (str_contains($answer['text'] ?? '', '+')) {
            $this->unsafeInclude = true;
        }

        return $answer;
    }
}
