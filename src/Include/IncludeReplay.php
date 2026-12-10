<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;
use Throwable;
use function is_array;
use function is_string;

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
     * The answers in call order, each with its request serialized.
     *
     * @var array<int, array{string, array<string, string>}>
     */
    private array $answers = [];

    /**
     * @param \Closure $resolver The expanders' resolver (`ArrayResolver::resolve()`).
     */
    public function __construct(private readonly Closure $resolver)
    {
    }

    /**
     * Asks the resolver and records its answer. A resolver that throws, or answers with no string map, reads as
     * unreadable in both expanders, so that is what is recorded.
     *
     * @param array<string, string|int|array<string, string|int|bool|array<string>>> $request
     *
     * @throws \Throwable What the resolver threw.
     *
     * @return array<string, string>
     */
    public function resolve(array $request): array
    {
        $unreadable = ['error' => IncludeFailure::Unreadable->value];
        try {
            $answer = ($this->resolver)($request);
        } catch (Throwable $thrown) {
            $this->answers[] = [serialize($request), $unreadable];

            throw $thrown;
        }
        $recorded = is_array($answer) ? [] : $unreadable;
        foreach (is_array($answer) ? $answer : [] as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                $recorded = $unreadable;

                break;
            }
            $recorded[$key] = $value;
        }
        $this->answers[] = [serialize($request), $recorded];

        return $recorded;
    }

    /**
     * The recorded answer to a request, given serialized, or null for a call to make.
     *
     * @return array<string, string>|null
     */
    public function answer(string $request): ?array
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
