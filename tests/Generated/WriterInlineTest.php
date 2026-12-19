<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterTables;
use MarkupCarve\Carve\Writer\PlanCharacterClasses;
use PHPUnit\Framework\TestCase;
use WriterSyntaxGenerator;

final class WriterInlineTest extends TestCase
{
    public function testWriterAtomsShareParserData(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/WriterSyntaxGenerator.php';
        $syntax = new WriterSyntaxGenerator($root . '/spec/data');
        self::assertSame($syntax->inline(), file_get_contents($root . '/src/Generated/WriterInline.php'));
        self::assertSame(count_chars(WriterTables::ESCAPE_TRIGGERS . Tables::SMART_TRIGGERS, 3), Atom::DECIDED);
        self::assertSame(Atom::OPEN, Atom::EXTENSION_TAIL);
        self::assertSame(Atom::OPEN . Atom::CARET, Atom::REFERENCE);
        self::assertSame(Atom::CARET . Atom::OPEN, Atom::NOTE);
        self::assertSame(Atom::CLOSE, chr(Atom::CLOSE_CODE));
        self::assertSame(Atom::XREF, implode('', array_map('chr', Atom::XREF_CODES)));
        foreach (mb_str_split(Tables::SMART_QUOTE_OPENS_AFTER) as $char) {
            self::assertArrayHasKey(mb_ord($char), Atom::QUOTE_AFTER);
        }
        foreach (str_split(Atom::RUN_CHARS) as $char) {
            self::assertArrayHasKey(ord($char), Atom::RUN_CODES);
        }
    }

    public function testOnlyAsciiCodeUnitsParticipateInNameRuns(): void
    {
        foreach ([Tables::AUTOLINK_EMAIL_CHARS, Tables::SIGIL_MENTION_CHARS, Tables::SIGIL_SYMBOL_REST] as $set) {
            self::assertTrue(PlanCharacterClasses::contains(65, $set));
            foreach ([-1, 0x141, 0xD841, 0x110000] as $code) {
                self::assertFalse(PlanCharacterClasses::contains($code, $set));
            }
        }
    }
}
