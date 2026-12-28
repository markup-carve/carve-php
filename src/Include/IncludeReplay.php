<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;
use Throwable;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/**
 * The include resolver answers of a typed parse that fell back, for the engine expansion that takes over, so a host
 * resolver is not asked twice for one render. Each recorded answer serves one request equal to its own, once.
 *
 * @internal
 */
final class IncludeReplay
{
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
            $this->answers[] = [$this->key($request), $unreadable];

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
        $recorded = $this->compact($recorded, $request['budget'] ?? null);
        $this->answers[] = [$this->key($request), $recorded];

        return $recorded;
    }

    /**
     * The recorded answer to a request, or null for a call to make.
     *
     * @template TValue
     *
     * @param array<string, TValue> $request
     *
     * @return array<string, string>|null
     */
    public function answer(array $request): ?array
    {
        $request = $this->key($request);
        foreach ($this->answers as $at => [$recorded, $answer]) {
            if ($recorded === $request) {
                unset($this->answers[$at]);

                return $answer;
            }
        }

        return null;
    }

    /**
     * Both expanders write the options of a request, each in its own order.
     *
     * @template TValue
     *
     * @param array<string, TValue> $request
     */
    private function key(array $request): string
    {
        $options = $request['options'] ?? null;
        if (is_array($options)) {
            ksort($options);
            $request['options'] = $options;
        }

        return serialize($request);
    }

    /**
     * An answer over the budget as the failure that both expanders read from it, so its text is not kept.
     *
     * @param array<string, string> $answer
     * @param array<string, string|int|bool|array<string>>|string|int|null $budget
     *
     * @return array<string, string>
     */
    private function compact(array $answer, array|string|int|null $budget): array
    {
        if (isset($answer['error']) || !isset($answer['text'], $answer['id']) || !is_int($budget) || strlen($answer['text']) <= $budget) {
            return $answer;
        }

        return mb_check_encoding($answer['text'], 'UTF-8') && !str_contains($answer['text'], "\0")
            ? ['error' => IncludeFailure::SizeExceeded->value, 'id' => $answer['id']]
            : ['error' => IncludeFailure::NonText->value];
    }
}
