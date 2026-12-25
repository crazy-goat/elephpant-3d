<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

/** Minimal TrueType reader: converts text to closed polylines. Does not need the gd extension. */
final class Font
{
    /** @var array<string,int> */
    private array $tables = [];
    /** @var array<int,int> */
    private array $cmap = [];
    private readonly int $em;
    private readonly bool $longLoca;
    private readonly int $metricCount;

    public function __construct(private readonly string $data)
    {
        $n = $this->u16(4);
        for ($i = 0; $i < $n; $i++) {
            $o = 12 + 16 * $i;
            $this->tables[substr($data, $o, 4)] = $this->u32($o + 8);
        }
        foreach (['head', 'hhea', 'hmtx', 'cmap', 'loca', 'glyf'] as $t) {
            if (!isset($this->tables[$t])) {
                throw new UserError("The font has no table $t. Use a TTF file with TrueType outlines.");
            }
        }
        $this->em = $this->u16($this->tables['head'] + 18);
        $this->longLoca = $this->u16($this->tables['head'] + 50) === 1;
        $this->metricCount = $this->u16($this->tables['hhea'] + 34);
        $this->loadCmap();
    }

    private function u16(int $o): int
    {
        return (ord($this->data[$o]) << 8) | ord($this->data[$o + 1]);
    }

    private function s16(int $o): int
    {
        $v = $this->u16($o);
        return $v > 32767 ? $v - 65536 : $v;
    }

    private function u32(int $o): int
    {
        return ($this->u16($o) << 16) | $this->u16($o + 2);
    }

    private function loadCmap(): void
    {
        $c = $this->tables['cmap'];
        $n = $this->u16($c + 2);
        for ($i = 0; $i < $n; $i++) {
            $o = $c + $this->u32($c + 4 + 8 * $i + 4);
            if ($this->u16($o) !== 4 || !in_array($this->u16($c + 4 + 8 * $i), [0, 3], true)) {
                continue;
            }
            $sx2 = $this->u16($o + 6);
            for ($s = 0; $s < $sx2; $s += 2) {
                $end = $this->u16($o + 14 + $s);
                $start = $this->u16($o + 16 + $sx2 + $s);
                $delta = $this->u16($o + 16 + 2 * $sx2 + $s);
                $ro = $o + 16 + 3 * $sx2 + $s;
                $r = $this->u16($ro);
                for ($k = $start; $k <= $end && $k < 0xFFFF; $k++) {
                    $g = $r === 0 ? $k : $this->u16($ro + $r + 2 * ($k - $start));
                    if ($g !== 0) {
                        $this->cmap[$k] = ($g + $delta) & 0xFFFF;
                    }
                }
            }
            return;
        }
        throw new UserError('The font has no Unicode character map (cmap, format 4).');
    }

    /** @return list<list<array{float,float}>> glyph contours in font units */
    private function glyph(int $g, int $depth = 0): array
    {
        $l = $this->tables['loca'];
        [$a, $b] = $this->longLoca
            ? [$this->u32($l + 4 * $g), $this->u32($l + 4 * $g + 4)]
            : [2 * $this->u16($l + 2 * $g), 2 * $this->u16($l + 2 * $g + 2)];
        if ($a === $b || $depth > 5) {
            return [];
        }
        $o = $this->tables['glyf'] + $a;
        $n = $this->s16($o);
        $p = $o + 10;
        if ($n < 0) {                                          // composite glyph, for example a letter with an accent
            $result = [];
            do {
                $fl = $this->u16($p);
                $part = $this->u16($p + 2);
                $p += 4;
                if ($fl & 1) {
                    [$dx, $dy] = [$this->s16($p), $this->s16($p + 2)];
                    $p += 4;
                } else {
                    [$dx, $dy] = [ord($this->data[$p]), ord($this->data[$p + 1])];
                    $dx = $dx > 127 ? $dx - 256 : $dx;
                    $dy = $dy > 127 ? $dy - 256 : $dy;
                    $p += 2;
                }
                [$xx, $xy, $yx, $yy] = [1.0, 0.0, 0.0, 1.0];
                if ($fl & 8) {
                    $xx = $yy = $this->s16($p) / 16384;
                    $p += 2;
                } elseif ($fl & 0x40) {
                    [$xx, $yy] = [$this->s16($p) / 16384, $this->s16($p + 2) / 16384];
                    $p += 4;
                } elseif ($fl & 0x80) {
                    $xx = $this->s16($p) / 16384;
                    $xy = $this->s16($p + 2) / 16384;
                    $yx = $this->s16($p + 4) / 16384;
                    $yy = $this->s16($p + 6) / 16384;
                    $p += 8;
                }
                if (!($fl & 2)) {
                    $dx = $dy = 0;
                }
                foreach ($this->glyph($part, $depth + 1) as $k) {
                    $result[] = array_map(
                        static fn (array $q): array => [$q[0] * $xx + $q[1] * $yx + $dx, $q[0] * $xy + $q[1] * $yy + $dy],
                        $k,
                    );
                }
            } while ($fl & 0x20);
            return $result;
        }
        $ends = [];
        for ($i = 0; $i < $n; $i++, $p += 2) {
            $ends[] = $this->u16($p);
        }
        $p += 2 + $this->u16($p);
        $count = $n ? $ends[$n - 1] + 1 : 0;
        $fl = [];
        while (count($fl) < $count) {
            $f = ord($this->data[$p++]);
            $r = $f & 8 ? ord($this->data[$p++]) : 0;
            for ($j = 0; $j <= $r; $j++) {
                $fl[] = $f;
            }
        }
        $coords = [];
        foreach ([[2, 16], [4, 32]] as [$short, $same]) {
            $v = 0;
            $list = [];
            foreach ($fl as $f) {
                if ($f & $short) {
                    $x = ord($this->data[$p++]);
                    $v += $f & $same ? $x : -$x;
                } elseif (!($f & $same)) {
                    $v += $this->s16($p);
                    $p += 2;
                }
                $list[] = $v;
            }
            $coords[] = $list;
        }
        $result = [];
        $from = 0;
        foreach ($ends as $to) {
            $points = [];
            for ($i = $from; $i <= $to; $i++) {
                $points[] = [(float) $coords[0][$i], (float) $coords[1][$i], (bool) ($fl[$i] & 1)];
            }
            $from = $to + 1;
            if (count($points) > 2) {
                $result[] = self::flatten($points);
            }
        }
        return $result;
    }

    /** Converts quadratic curves to line segments. */
    private static function flatten(array $p): array
    {
        $q = [];
        $n = count($p);
        for ($i = 0; $i < $n; $i++) {                          // implied on-curve point between two control points
            $a = $p[$i];
            $b = $p[($i + 1) % $n];
            $q[] = $a;
            if (!$a[2] && !$b[2]) {
                $q[] = [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2, true];
            }
        }
        while (!$q[0][2]) {
            $q[] = array_shift($q);
        }
        $n = count($q);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if ($q[$i][2]) {
                $out[] = [$q[$i][0], $q[$i][1]];
                continue;
            }
            $a = $q[$i - 1];
            $b = $q[($i + 1) % $n];
            for ($k = 1; $k < 6; $k++) {
                $t = $k / 6;
                $u = 1 - $t;
                $out[] = [
                    $u * $u * $a[0] + 2 * $u * $t * $q[$i][0] + $t * $t * $b[0],
                    $u * $u * $a[1] + 2 * $u * $t * $q[$i][1] + $t * $t * $b[1],
                ];
            }
        }
        return $out;
    }

    /**
     * Lays out the text and fits it into a $width × $height mm rectangle, centred at (0, 0).
     *
     * @return array{glyphs: list<list<list<array{float,float}>>>, em: float} glyphs → contours → points; em in mm
     */
    public function layout(string $text, float $width, float $height): array
    {
        $glyphs = [];
        $y = 0.0;
        $missing = [];
        foreach (explode("\n", $text) as $line) {
            $x = 0.0;
            $row = [];
            preg_match_all('/./us', $line, $chars);
            foreach ($chars[0] as $char) {
                $g = $this->cmap[self::codepoint($char)] ?? null;
                if ($g === null) {
                    $missing[$char] = $char;
                    continue;
                }
                $k = $this->glyph($g);
                if ($k) {
                    $row[] = array_map(fn ($contour): array => array_map(fn (array $q): array => [$q[0] + $x, $q[1] + $y], $contour), $k);
                }
                $x += $this->u16($this->tables['hmtx'] + 4 * min($g, $this->metricCount - 1));
            }
            foreach ($row as $glyph) {                         // centre each line
                $glyphs[] = array_map(fn ($contour): array => array_map(fn (array $q): array => [$q[0] - $x / 2, $q[1]], $contour), $glyph);
            }
            $y -= 1.15 * $this->em;
        }
        if ($missing) {
            throw new UserError('The font has no glyphs for: ' . implode(' ', $missing));
        }
        if (!$glyphs) {
            throw new UserError('The text is empty.');
        }
        $points = array_merge(...array_merge(...$glyphs));
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        [$x0, $x1, $y0, $y1] = [min($xs), max($xs), min($ys), max($ys)];
        // short text without ascenders must not grow beyond the full line height
        $fitHeight = max($y1 - $y0, 0.9 * $this->em);
        $s = min($width / ($x1 - $x0), $height / $fitHeight);
        [$sx, $sy] = [($x0 + $x1) / 2, ($y0 + $y1) / 2];
        $glyphs = array_map(fn ($glyph): array => array_map(
            fn ($contour): array => array_map(fn (array $q): array => [($q[0] - $sx) * $s, ($q[1] - $sy) * $s], $contour),
            $glyph,
        ), $glyphs);
        return ['glyphs' => $glyphs, 'em' => $this->em * $s];
    }

    private static function codepoint(string $char): int
    {
        $b = array_values(unpack('C*', $char));
        return match (count($b)) {
            1 => $b[0],
            2 => ($b[0] & 31) << 6 | $b[1] & 63,
            3 => ($b[0] & 15) << 12 | ($b[1] & 63) << 6 | $b[2] & 63,
            default => ($b[0] & 7) << 18 | ($b[1] & 63) << 12 | ($b[2] & 63) << 6 | $b[3] & 63,
        };
    }
}
