<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\EditorChange;
use MarkupCarve\Carve\Ast\EditorChangeError;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-006: every error a public call throws implements CarveException, the editor session's refusals included.
 */
final class EditorChangeErrorTest extends TestCase
{
    /**
     * @return array<string, array{array<mixed>}>
     */
    public static function refusedChanges(): array
    {
        return [
            'not a list' => [['a' => new EditorChange(0, 0, 'x')]],
            'range past the end' => [[new EditorChange(0, 9, '')]],
            'out of order' => [[new EditorChange(2, 2, 'x'), new EditorChange(0, 0, 'y')]],
            'splits a scalar' => [[new EditorChange(1, 1, 'x')]],
            'invalid UTF-8 insert' => [[new EditorChange(0, 0, "\xff")]],
            'an array instead of a change' => [[['from' => 0, 'to' => 0, 'insert' => 'x']]],
        ];
    }

    /**
     * @param array<mixed> $changes
     *
     * @return void
     */
    #[DataProvider('refusedChanges')]
    public function testRefusedChangeIsACarveException(array $changes): void
    {
        $session = Carve::createEditorSession("é\n");

        try {
            $session->update($changes);
            $this->fail('The change was accepted.');
        } catch (CarveException $e) {
            $this->assertInstanceOf(EditorChangeError::class, $e);
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
        }
    }

    public function testInvalidSourceIsACarveException(): void
    {
        $this->expectException(EditorChangeError::class);

        Carve::createEditorSession("a\xff\n");
    }
}
