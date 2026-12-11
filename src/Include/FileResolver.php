<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;

final class FileResolver
{
    /**
     * The file resolver of C2-N-012 for an absolute root, as an `IncludeResolver`. `allowAbsolute` defaults to true;
     * false rejects an absolute include path before reading it.
     *
     * @param string $root
     * @param bool $allowAbsolute
     *
     * @return \MarkupCarve\Carve\Include\IncludeResolver
     */
    public static function forRoot(string $root, bool $allowAbsolute = true): IncludeResolver
    {
        $read = ArrayFileResolver::closure($root, $allowAbsolute);

        return new class ($read) implements IncludeResolver {
            private ResolverBridge $bridge;

            /**
             * @param \Closure(array<string, string|int|array<string, string|int|bool|array<int, string>>>): array<string, string> $read
             */
            public function __construct(private Closure $read)
            {
                $this->bridge = new ResolverBridge();
            }

            public function resolve(IncludeRequest $request): IncludeResponse
            {
                $answer = ($this->read)($this->bridge->requestArray($request));

                return $this->bridge->response($answer);
            }
        };
    }
}
