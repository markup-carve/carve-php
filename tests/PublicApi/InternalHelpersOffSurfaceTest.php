<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ImgFence;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * carve#8042 F18: no public method of a public class is internal; the bundles are the way in.
 */
final class InternalHelpersOffSurfaceTest extends TestCase
{
    /**
     * Left to the lanes that own these classes (options, errors, ProseMirror and the tabs and citations bundles).
     *
     * @var list<string>
     */
    private const PENDING = [
        'MarkupCarve\Carve\Option\PhpImport::assertTypedOptions',
        'MarkupCarve\Carve\Option\PhpImport::usesSimpleGfm',
        'MarkupCarve\Carve\Option\PhpRender::apply',
        'MarkupCarve\Carve\Import\ImportInputError::withFrom',
        'MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve::savedTree',
        'MarkupCarve\Carve\Extension\Citations::claim',
        'MarkupCarve\Carve\Extension\Citations::standardDefinitions',
        'MarkupCarve\Carve\Extension\Tabs::transform',
    ];

    public function testNoPublicMethodOfAPublicClassIsInternal(): void
    {
        $internal = [];
        foreach (array_keys(PublicSurface::CLASSES) as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $name = $method->getDeclaringClass()->getName() . '::' . $method->getName();
                if ($method->getName() !== '__construct' && str_contains((string)$method->getDocComment(), '@internal')) {
                    $internal[$name] = $name;
                }
            }
        }

        self::assertSame([], array_values(array_diff($internal, self::PENDING)));
    }

    public function testTheImageFenceBundleTakesItsLanguages(): void
    {
        $names = array_map(
            static fn (ExtensionDefinition $definition): string => $definition->name,
            ImgFence::bundle('svg')->definitions(),
        );

        self::assertSame(['carve.imgFence.svg'], $names);
        self::assertCount(2, ImgFence::bundle()->definitions());
    }
}
