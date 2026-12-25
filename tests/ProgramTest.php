<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs the program as a user does. Set ELEPHPANT to a phar or to a Linux executable to test that file. */
final class ProgramTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        ini_set('memory_limit', '-1');
        $this->dir = sys_get_temp_dir() . '/elephpant-3d-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $php options of PHP
     * @return array{int,string} exit code; output and errors
     */
    private function run3d(array $arguments, array $php = []): array
    {
        file_put_contents("$this->dir/log", '');
        $program = getenv('ELEPHPANT') ?: __DIR__ . '/../start.php';
        $process = proc_open(
            [...(self::isExecutable() ? [] : [PHP_BINARY, '-d', 'xdebug.mode=off', ...$php]), (string) realpath($program), ...$arguments],
            [['file', '/dev/null', 'r'], ['file', "$this->dir/log", 'a'], ['file', "$this->dir/log", 'a']],
            $pipes,
            $this->dir,
        );
        self::assertIsResource($process);
        return [proc_close($process), (string) file_get_contents("$this->dir/log")];
    }

    /** Is the tested program one executable file with PHP inside? */
    private static function isExecutable(): bool
    {
        $program = getenv('ELEPHPANT');
        return $program && file_get_contents($program, length: 4) === "\x7fELF";
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $php
     */
    private function make(string $file, array $arguments, array $php = []): string
    {
        [$code, $log] = $this->run3d([...$arguments, '-o', $file], $php);
        self::assertSame(0, $code, $log);
        return "$this->dir/$file";
    }

    /** @return iterable<string,array{list<string>,float,array<string,int>}> options, height, filament of each part */
    public static function models(): iterable
    {
        yield 'one color' => [['-H', '60'], 60, ['elephpant' => 1]];
        yield 'one color, base and text' => [['-H', '80', '-t', 'PHP'], 80, ['elephpant' => 1]];
        yield 'three colors' => [['-H', '25', '-c'], 25, ['blue' => 2, 'white' => 1, 'black' => 4]];
        yield 'three colors, base and text' => [
            ['-H', '100', '-c', '-t', 'Hello\nPHP'],
            100,
            ['blue' => 2, 'white' => 1, 'black' => 4, 'base' => 4, 'text' => 1],
        ];
        yield 'white base' => [
            ['-H', '60', '-c', '-t', 'PHP', '--base-color', 'white', '--filaments', '5,6,7'],
            60,
            ['blue' => 5, 'white' => 6, 'black' => 7, 'base' => 6, 'text' => 7],
        ];
        yield 'filament numbers' => [
            ['-H', '60', '-c', '-t', 'PHP', '--base-color=3', '--text-color=8'],
            60,
            ['blue' => 2, 'white' => 1, 'black' => 4, 'base' => 3, 'text' => 8],
        ];
    }

    /**
     * @param list<string> $options
     * @param array<string,int> $filaments
     */
    #[DataProvider('models')]
    public function testMeshesAreClosedAndHaveTheRightSize(array $options, float $height, array $filaments): void
    {
        $meshes = MeshReader::threeMf($this->make('a.3mf', [...$options, '--step', '0.7']));

        self::assertSame($filaments, array_map(static fn (array $mesh): int => $mesh['filament'], $meshes));
        $z = [];
        foreach ($meshes as $name => ['vertices' => $vertices, 'triangles' => $triangles]) {
            self::assertSame(0, MeshReader::openEdges($triangles), "$name is not closed");
            self::assertGreaterThan(0.0, MeshReader::volume($vertices, $triangles), "$name is inside out");
            array_push($z, ...array_column($vertices, 2));
        }
        self::assertEqualsWithDelta(0.0, min($z), 0.001);
        self::assertEqualsWithDelta($height, max($z), 0.001);
    }

    /**
     * The worker processes run with other PHP settings than the main process. On x86-64, the JIT compiler
     * gave meshes with missing pieces, so this test uses the default grid step and the parts that were wrong.
     */
    public function testWorkersMakeTheSameModelAsOneProcess(): void
    {
        $options = ['-H', '60', '-b', '-c'];
        $one = $this->make('one.3mf', [...$options, '--workers', '1']);
        $many = $this->make('many.3mf', [...$options, '--workers', '4']);
        self::assertSame(MeshReader::fingerprint($one), MeshReader::fingerprint($many));
    }

    public function testItWorksWithoutProcOpenAndZlib(): void
    {
        if (self::isExecutable()) {
            self::markTestSkipped('The PHP settings of the executable are fixed.');
        }
        $options = ['-H', '40', '-c', '--step', '0.7'];
        $expected = MeshReader::fingerprint($this->make('a.3mf', [...$options, '--workers', '2']));
        $noProcess = $this->make('b.3mf', $options, ['-d', 'disable_functions=proc_open']);
        $noZlib = $this->make('c.3mf', [...$options, '--workers', '1'], ['-d', 'disable_functions=gzencode,deflate_init']);
        self::assertSame($expected, MeshReader::fingerprint($noProcess));
        self::assertSame($expected, MeshReader::fingerprint($noZlib));
    }

    public function testStlHasOneFileForEachPart(): void
    {
        $this->make('a.stl', ['-H', '40', '-c', '-t', 'PHP', '--step', '0.7']);
        foreach (['blue', 'white', 'black', 'base', 'text'] as $part) {
            $stl = (string) file_get_contents("$this->dir/a-$part.stl");
            $count = unpack('V', $stl, 80)[1];
            self::assertGreaterThan(100, $count);
            self::assertSame(84 + 50 * $count, strlen($stl));
        }
    }

    /** @return iterable<string,array{list<string>,string}> */
    public static function mistakes(): iterable
    {
        yield 'height' => [['-H', '10'], '--height must be a number from 25 to 250'];
        yield 'height is not a number' => [['-H', 'big'], '--height must be a number'];
        yield 'unknown option' => [['--heigth', '60'], 'Unknown option: --heigth'];
        yield 'no value' => [['-H'], 'Option -H needs a value'];
        yield 'value of a switch' => [['--color=yes'], 'does not take a value'];
        yield 'base color without color' => [['-b', '--base-color', 'white'], 'works only with --color'];
        yield 'base color without a base' => [['-c', '--base-color', 'white'], 'needs --base or --text'];
        yield 'color name' => [['-c', '-b', '--base-color', 'green'], 'use blue, white, black or a filament number'];
        yield 'filaments' => [['-c', '--filaments', '1,2'], 'needs three numbers'];
        yield 'file type' => [['-o', 'a.obj'], 'must have the extension .3mf or .stl'];
        yield 'directory' => [['-o', 'missing/a.3mf'], 'The directory does not exist: missing'];
        yield 'font' => [['-t', 'PHP', '--font', 'missing.ttf'], 'Cannot read the font'];
        yield 'text' => [['-t', "\xff"], 'must be valid UTF-8'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('mistakes')]
    public function testMistakesGiveAClearMessage(array $arguments, string $message): void
    {
        [$code, $log] = $this->run3d($arguments);
        self::assertSame(1, $code);
        self::assertStringStartsWith('Error: ', $log);
        self::assertStringContainsString($message, $log);
    }

    public function testItOverwritesAFileOnlyWithForce(): void
    {
        file_put_contents("$this->dir/a.3mf", 'old');
        [$code, $log] = $this->run3d(['-H', '25', '--step', '1', '-o', 'a.3mf']);
        self::assertSame(1, $code);
        self::assertStringContainsString('already exists', $log);
        self::assertSame('old', file_get_contents("$this->dir/a.3mf"));
        $this->make('a.3mf', ['-H', '25', '--step', '1', '--force']);
        self::assertNotSame('old', file_get_contents("$this->dir/a.3mf"));
    }

    public function testHelp(): void
    {
        foreach ([[], ['--help']] as $arguments) {
            [$code, $log] = $this->run3d($arguments);
            self::assertSame(0, $code);
            self::assertStringContainsString('Usage:', $log);
        }
    }
}
