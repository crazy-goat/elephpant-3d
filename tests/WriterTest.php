<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d\Tests;

use CrazyGoat\Elephpant3d\Writer;
use PHPUnit\Framework\TestCase;

final class WriterTest extends TestCase
{
    public function testCrcOfTwoStringsPutTogether(): void
    {
        foreach ([['', ''], ['a', ''], ['', 'b'], ['elePHPant', '3D'], [str_repeat('x', 70000), str_repeat("\0y", 33333)]] as [$a, $b]) {
            self::assertSame(crc32($a . $b), Writer::crcCombine(crc32($a), crc32($b), strlen($b)));
        }
    }
}
