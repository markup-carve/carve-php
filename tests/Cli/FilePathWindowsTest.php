<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\FilePath;
use MarkupCarve\Carve\Cli\PathSyntax;
use MarkupCarve\Carve\Cli\UsageError;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-015 and C2-T-053 for the paths of Windows, on any platform: no name here leads to a file.
 */
final class FilePathWindowsTest extends TestCase
{
    #[TestWith(['out.json', 'C:\work\out.json'])]
    #[TestWith(['out.json', 'C:/work/out.json'])]
    #[TestWith(['out.json', 'c:\WORK\Out.JSON'])]
    #[TestWith(['out.json', '.\out.json'])]
    #[TestWith(['out.json', '\work\out.json'])]
    #[TestWith(['out.json', '/work/out.json'])]
    #[TestWith(['out.json', 'C:work\out.json'])]
    #[TestWith(['out.json', 'missing\..\out.json'])]
    #[TestWith(['out.json', 'missing/x\..\../out.json'])]
    #[TestWith(['out.json', '\\\\?\C:\work\out.json'])]
    #[TestWith(['out.json', 'out.json. .'])]
    #[TestWith(['out.json', 'file:///C:/work/out.json'])]
    #[TestWith(['out.json', 'file://localhost/c:/work/out.json'])]
    #[TestWith(['out.json', 'file://C:\work\out.json'])]
    #[TestWith(['ÄÖ.json', 'äö.JSON'])]
    #[TestWith(['ΟΔΟΣ', 'οδοσ'])]
    #[TestWith(['οδος', 'οδοσ'])]
    #[TestWith(['C:\out.json', '..\..\..\out.json'])]
    #[TestWith(['C:\out.json', 'C:/../out.json'])]
    #[TestWith(['\\\\server\share\out.json', '//SERVER/share/x/../out.json'])]
    #[TestWith(['\\\\server\share\out.json', '\\\\server\share\..\..\out.json'])]
    #[TestWith(['\\\\server\share\out.json', '\\\\?\UNC\server\share\out.json'])]
    #[TestWith(['\\\\server\share\out.json', '\\\\server\\\share\\\out.json'])]
    public function testNamesOfOneFile(string $left, string $right): void
    {
        $this->assertSameFile(true, $left, $right, new PathSyntax(true, 'C:\work'));
    }

    #[TestWith(['out.json', 'D:\work\out.json'])]
    #[TestWith(['out.json', 'C:\work\sub\out.json'])]
    #[TestWith(['out.json', 'C:out.json'])]
    #[TestWith(['out.json', '\out.json'])]
    #[TestWith(['out.json', 'out..json'])]
    #[TestWith(['\\\\server\share\out.json', '\\\\server\other\out.json'])]
    #[TestWith(['\\\\server\share\out.json', '\server\share\out.json'])]
    public function testNamesOfTwoFiles(string $left, string $right): void
    {
        $this->assertSameFile(false, $left, $right, new PathSyntax(true, 'C:\work'));
    }

    #[TestWith(['out.json', '\\\\server\share\sub\out.json'])]
    #[TestWith(['..\..\out.json', '\\\\server\share\out.json'])]
    #[TestWith(['\out.json', '\\\\server\share\out.json'])]
    public function testAShareAsTheWorkingFolder(string $left, string $right): void
    {
        $this->assertSameFile(true, $left, $right, new PathSyntax(true, '\\\\server\share\sub'));
    }

    #[TestWith(['out.json', 'C:\work\out.json'])]
    #[TestWith(['out.json', 'OUT.json'])]
    #[TestWith(['out.json', 'out.json.'])]
    #[TestWith(['a/out.json', 'a\out.json'])]
    public function testOtherPlatformsReadTheseAsNames(string $left, string $right): void
    {
        $this->assertSameFile(false, $left, $right, new PathSyntax(false, '/work'));
    }

    public function testTheOpenedPathOfAFileUriHasNoSlashBeforeTheDrive(): void
    {
        self::assertSame('C:/x y/a.crv', (new FilePath('file:///C:/x y/a.crv', null, new PathSyntax(true)))->path);
        self::assertSame('/C:/a.crv', (new FilePath('file:///C:/a.crv', null, new PathSyntax(false)))->path);
    }

    public function testADriveIsNoStreamWrapper(): void
    {
        $syntax = new PathSyntax(true, 'C:\work');
        self::assertSame('C://a.crv', (new FilePath('C://a.crv', null, $syntax))->path);
        $this->expectException(UsageError::class);
        new FilePath('php://filter/resource=C:\a.crv', null, $syntax);
    }

    public function testAnAbsolutePathDependsOnThePlatform(): void
    {
        foreach (['C:\x', 'c:/x', '\x', '/x', '\\\\server\share'] as $path) {
            self::assertTrue((new PathSyntax(true))->isAbsolute($path), $path);
            self::assertSame($path[0] === '/', (new PathSyntax(false))->isAbsolute($path), $path);
        }
        self::assertFalse((new PathSyntax(true))->isAbsolute('x\C:'));
    }

    private function assertSameFile(bool $expected, string $left, string $right, PathSyntax $syntax): void
    {
        $files = [new FilePath($left, 'php://stdout', $syntax), new FilePath($right, 'php://stdout', $syntax)];
        foreach ([$files, array_reverse($files)] as [$one, $other]) {
            self::assertSame($expected, $one->collidesWith($other), 'collidesWith');
            self::assertSame($expected, $one->isFileOf($other), 'isFileOf');
        }
    }
}
