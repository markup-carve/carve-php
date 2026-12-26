<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
use MarkupCarve\Carve\Option\Includes;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

/**
 * Connects a typed host resolver with the expanders, which pass requests and answers as arrays.
 *
 * @internal
 */
final class ResolverBridge
{
    /**
     * The expanders' resolver for a typed one.
     *
     * @param \MarkupCarve\Carve\Include\IncludeResolver|\Closure $resolver A closure takes an `IncludeRequest` and returns an
     *   `IncludeResponse`, as `IncludeResolver::resolve()`.
     *
     * @return \Closure The resolver `ArrayResolver::resolve()` describes.
     */
    public function arrayClosure(IncludeResolver|Closure $resolver): Closure
    {
        $call = $resolver instanceof IncludeResolver ? $resolver->resolve(...) : $resolver;

        return (new ArrayResolver($call, $this))->resolve(...);
    }

    /**
     * The typed `includes` option of the expanders' form: an array resolver alone, or with its `file` and limits.
     *
     * @param \Closure|array<mixed> $config
     */
    public function typedIncludes(Closure|array $config): ?Includes
    {
        $config = $config instanceof Closure ? ['resolver' => $config] : $config;
        $resolver = $config['resolver'] ?? null;
        if (!$resolver instanceof Closure) {
            return null;
        }
        $count = static fn (string $key): ?int => is_int($config[$key] ?? null) ? $config[$key] : null;
        $answer = function (IncludeRequest $request) use ($resolver): IncludeResponse {
            $fields = [];
            foreach ((array)$resolver($this->requestArray($request)) as $key => $field) {
                if (is_string($field)) {
                    $fields[(string)$key] = $field;
                }
            }

            return $this->response($fields);
        };

        return new Includes(
            $answer,
            is_string($config['file'] ?? null) ? $config['file'] : null,
            $count('depth'),
            $count('bytes'),
            $count('maxDiagnostics'),
            $count('count'),
        );
    }

    /**
     * @param array<string, mixed> $request
     */
    public function request(array $request): IncludeRequest
    {
        $section = $request['section'] ?? null;
        $from = $request['from'] ?? null;
        $budget = $request['budget'] ?? null;

        return new IncludeRequest(
            is_string($request['path'] ?? null) ? $request['path'] : '',
            is_int($budget) ? $budget : 0,
            $this->options($request['options'] ?? null),
            is_string($section) ? $section : null,
            is_string($from) ? $from : null,
        );
    }

    /**
     * @return array<string, string|int|array<string, string|int|bool|array<int, string>>>
     */
    public function requestArray(IncludeRequest $request): array
    {
        $options = [];
        $fields = [
            'lines' => $request->options?->lines,
            'region' => $request->options?->region,
            'rows' => $request->options?->rows,
            'cols' => $request->options?->cols,
            'shift' => $request->options?->shift,
            'code' => $request->options?->code,
        ];
        foreach ($fields as $key => $value) {
            if ($value !== null) {
                $options[$key] = $value;
            }
        }
        $out = ['path' => $request->path, 'options' => $options];
        if ($request->section !== null) {
            $out['section'] = $request->section;
        }
        if ($request->from !== null) {
            $out['from'] = $request->from;
        }
        $out['budget'] = $request->budget;

        return $out;
    }

    /**
     * @return array<string, string>
     */
    public function answer(IncludeResponse $response): array
    {
        if ($response->failure !== null) {
            return $response->id === null
                ? ['error' => $response->failure->value]
                : ['error' => $response->failure->value, 'id' => $response->id];
        }
        if ($response->text === null || $response->id === null) {
            return ['error' => IncludeFailure::Unreadable->value];
        }

        return ['text' => $response->text, 'id' => $response->id];
    }

    /**
     * @param array<string, string> $answer
     */
    public function response(array $answer): IncludeResponse
    {
        if (isset($answer['error'])) {
            $failure = IncludeFailure::tryFrom($answer['error']) ?? IncludeFailure::Unreadable;

            return new IncludeResponse(id: $answer['id'] ?? null, failure: $failure);
        }

        return new IncludeResponse($answer['text'] ?? null, $answer['id'] ?? null);
    }

    private function options(mixed $options): ?IncludeNodeOptions
    {
        if (!is_array($options) || $options === []) {
            return null;
        }
        $string = static fn (string $key): ?string => is_string($options[$key] ?? null) ? $options[$key] : null;
        $rawCols = $options['cols'] ?? null;
        $cols = is_string($rawCols) ? $rawCols : null;
        if (is_array($rawCols)) {
            $cols = [];
            foreach ($rawCols as $col) {
                if (!is_string($col)) {
                    $cols = null;

                    break;
                }
                $cols[] = $col;
            }
        }
        $shift = $options['shift'] ?? null;
        $code = $options['code'] ?? null;
        try {
            return new IncludeNodeOptions(
                $string('lines'),
                $string('region'),
                $string('rows'),
                $cols,
                is_string($shift) || is_int($shift) ? $shift : null,
                is_string($code) || is_bool($code) ? $code : null,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
