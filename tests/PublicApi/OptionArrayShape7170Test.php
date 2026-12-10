<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * carve-php#7170: the option value objects keep the internal option array to themselves.
 */
final class OptionArrayShape7170Test extends TestCase
{
    /**
     * @return array<string, array{0: class-string}>
     */
    public static function valueObjects(): array
    {
        return [
            'Includes' => [Includes::class],
            'PhpImport' => [PhpImport::class],
            'PhpRender' => [PhpRender::class],
            'Renderers' => [Renderers::class],
            'Social' => [Social::class],
            'StandardRenderer' => [StandardRenderer::class],
            'UrlPolicy' => [UrlPolicy::class],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('valueObjects')]
    public function testNoPublicMethodReturnsTheArrayShape(string $class): void
    {
        $methods = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );

        self::assertNotContains('toArray', $methods);
        self::assertNotContains('toLegacy', $methods);
    }
}
