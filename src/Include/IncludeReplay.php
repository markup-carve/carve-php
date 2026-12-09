<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;
use Throwable;

/**
 * The include resolver answers of a typed parse that fell back, for the engine expansion that takes over, so a host
 * resolver is not asked twice for one render. Each recorded answer serves one request equal to its own, once.
 *
 * @internal
 */
final class IncludeReplay
{
    /**
     * The replay for the next engine expansion. The caller that sets it clears it when its engine call returns.
     */
    public static ?self $pending = null;

    /**
     * @var array<int, array{array<string, mixed>, array<mixed>}>
     */
    private array $answers = [];

    /**
     * The resolver that records each answer of `$resolver`; a resolver that throws is recorded as unreadable, which
     * is what both expanders make of it.
     *
     * @param \Closure $resolver
     */
    public function recording(Closure $resolver): Closure
    {
        return function (array $request) use ($resolver): mixed {
            try {
                $answer = $resolver($request);
            } catch (Throwable $thrown) {
                $this->answers[] = [$request, ['error' => IncludeFailure::Unreadable->value]];

                throw $thrown;
            }
            if (is_array($answer)) {
                $this->answers[] = [$request, $answer];
            }

            return $answer;
        };
    }

    /**
     * The recorded answer to `$request`, or null for a call to make.
     *
     * @param array<string, mixed> $request
     *
     * @return array<mixed>|null
     */
    public function answer(array $request): ?array
    {
        foreach ($this->answers as $at => [$recorded, $answer]) {
            if ($recorded === $request) {
                unset($this->answers[$at]);

                return $answer;
            }
        }

        return null;
    }
}
