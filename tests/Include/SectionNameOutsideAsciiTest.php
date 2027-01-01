<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-203: a section name holds every character at or above U+0080.
 */
final class SectionNameOutsideAsciiTest extends TestCase
{
    public function testFlattenSelectsTheSection(): void
    {
        $dir = sys_get_temp_dir() . '/carve-section-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/project.crv', "= Project\n\n== Übersicht\n\nText.\n");
        file_put_contents($dir . '/main.crv', "{{ project.crv #Übersicht }}\n");
        try {
            $streams = [];
            for ($at = 0; $at < 3; $at++) {
                $stream = fopen('php://memory', 'r+');
                $this->assertNotFalse($stream);
                $streams[] = $stream;
            }
            $status = Command::main(['flatten', '--include-root=' . $dir, $dir . '/main.crv'], ...$streams);
            rewind($streams[1]);
            $this->assertSame([0, "== Übersicht\n\nText.\n"], [$status, stream_get_contents($streams[1])]);
        } finally {
            unlink($dir . '/project.crv');
            unlink($dir . '/main.crv');
            rmdir($dir);
        }
    }

    public function testTextInTheShapeOfSuchAnIncludeIsEscaped(): void
    {
        $line = '{{ a.crv #日本語 }}';
        $source = Carve::write(Carve::parse('\\' . $line . "\n"));
        $this->assertSame('\\' . $line . "\n", $source);
        $paragraph = Carve::parse($source)->children[0];
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $text = $paragraph->children[0];
        $this->assertInstanceOf(Text::class, $text);
        $this->assertSame($line, $text->value);

        $include = Carve::parse($line . "\n");
        $this->assertInstanceOf(IncludeNode::class, $include->children[0]);
        $this->assertSame('日本語', $include->children[0]->section);
        $this->assertSame($line . "\n", Carve::write($include));
    }
}
