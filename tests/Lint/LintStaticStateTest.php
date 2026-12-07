<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * D1 (typed-api plan v2): lint keeps static state only for input-independent compiled data, on this allowlist.
 */
final class LintStaticStateTest extends TestCase
{
    /**
     * @var array
     */
    private const ALLOWLIST = [
        'DataRuleSet::$shared',
        'RegexDialect::$shared',
    ];

    public function testLintHoldsStaticStateOnlyOnTheAllowlist(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $finder = new NodeFinder();
        $found = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Lint/*.php') ?: [] as $file) {
            $ast = $parser->parse((string)file_get_contents($file)) ?? [];
            foreach ($finder->findInstanceOf($ast, ClassLike::class) as $class) {
                foreach ($finder->findInstanceOf($class->stmts, Property::class) as $property) {
                    if ($property->isStatic()) {
                        foreach ($property->props as $prop) {
                            $found[] = $class->name . '::$' . $prop->name;
                        }
                    }
                }
            }
            foreach ($finder->findInstanceOf($ast, Static_::class) as $static) {
                $found[] = basename($file) . ':' . $static->getStartLine() . ' function static';
            }
        }
        sort($found);

        self::assertSame(self::ALLOWLIST, $found);
    }
}
