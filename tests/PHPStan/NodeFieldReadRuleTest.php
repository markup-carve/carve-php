<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends \PHPStan\Testing\RuleTestCase<\MarkupCarve\Carve\Test\PHPStan\NodeFieldReadRule>
 */
final class NodeFieldReadRuleTest extends RuleTestCase
{
    public function testRawReadsOfNodeFieldsAreReported(): void
    {
        $message = static fn (string $what): string => sprintf(
            'Writer and import code %s; read it through Writer\NodeRead, which maps enum fields to their schema strings.',
            $what,
        );

        $this->analyse([__DIR__ . '/fixtures/src/Writer/RawNodeReads.php'], [
            [$message('reads a node field by a computed name'), 13],
            [$message('casts a node to an array'), 20],
            [$message('iterates the fields of a node'), 26],
            [$message('lists the fields of a node'), 30],
            [$message('checks the type of a node field'), 35],
        ]);
    }

    protected function getRule(): Rule
    {
        return new NodeFieldReadRule();
    }
}
