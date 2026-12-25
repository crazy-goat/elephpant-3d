<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

use function abs;
use function atan2;
use function cos;
use function count;
use function hypot;
use function max;
use function min;
use function sin;
use function sqrt;

/**
 * The elePHPant as a distance field (< 0 inside).
 * Axis x: front (head at +x), y: side, z: up. Units: model mm; the elePHPant is 55.1 mm high.
 * The shape and the numbers come from gen_elephpant.py; the ears and the tail from blender/czesci.py are computed here.
 */
final class Model
{
    public const HEIGHT = 55.1;                                // height of the elePHPant
    public const BASE_HEIGHT = 12.0;                           // height of the base
    public const TEXT_WIDTH = 78.0;                            // text area on the base
    public const TEXT_HEIGHT = 8.0;
    private const EMBED = 0.4;                                 // the feet go this deep into the base
    private const OVERLAP = 0.05;                              // color inlays overlap the body slightly
    private const ROUNDING = 0.5;                              // edge rounding of the cuts in the single-color version
    private const MOUTH = [[39.8, 20.45], [37.9, 21.45], [36.5, 23.85], [36.2, 27.75]];
    private const SMILE = [[39.0, 29.0], [38.3, 27.2], [34.9, 27.0], [33.9, 29.6]];

    /** @var list<array{float,float,float,float,float,float,float,float,float}> trunk segments */
    private array $trunk = [];
    /** @var list<array{float,float,float,list<array>}> centre x, z and radius of a sphere around 8 trunk segments, and the segments */
    private array $trunkGroups = [];
    /** @var list<array{float,float,float,float,float,float,float}> tail segments */
    private array $tail = [];
    private readonly Field2D $earOutline;
    private readonly Field2D $php;
    private ?Field2D $text = null;
    /** @var list<array{float,float,float}> path of the mouth groove (half with y >= 0) and its normals */
    private array $mouthPath = [];
    private array $mouthNormals = [];
    /** @var list<array{float,float,float,float,float,float,float}> start, vector and squared length of the mouth path segments */
    private array $mouthSegments = [];
    /** @var list<array{float,float,float,float,float}> the same for the smile */
    private array $smileSegments = [];
    /** @var list<array{float,float}> */
    private array $smile;
    /** @var array<string,array{list<float>,list<float>}> point and normal of the eye */
    private array $eye = [];
    /** @var list<array{list<float>,list<float>}> */
    private array $toenails = [];
    private array $eyeWhite;
    private array $pupil;
    private readonly float $depth;                                      // depth of the color inlays, model mm
    private readonly float $engraving;                                  // depth of the engraved text, model mm

    /** @param list<list<list<array{float,float}>>>|null $glyphs */
    public function __construct(
        public readonly bool $color,
        public readonly bool $base,
        ?array $glyphs,
        float $scale,
    ) {
        $this->depth = max(0.6, min(1.6, 1.2 / $scale));
        $this->engraving = min(1.0, 1.2 / $scale);
        $this->buildTrunk();
        $this->buildTail();
        $this->earOutline = Field2D::fromContours([[self::earOutline()]], 0.2);
        $this->php = Field2D::fromStrokes(self::phpStrokes(), 2.2 + 2 * 0.3, 0.1);
        if ($glyphs) {
            $this->text = Field2D::fromContours($glyphs, 0.1);
        }
        $this->smile = self::bezier(self::SMILE, self::linspace(0, 1, 32));
        for ($i = 1; $i < count($this->smile); $i++) {
            [$ax, $az] = $this->smile[$i - 1];
            [$bx, $bz] = $this->smile[$i];
            $this->smileSegments[] = [$ax, $az, $bx - $ax, $bz - $az, ($bx - $ax) * ($bx - $ax) + ($bz - $az) * ($bz - $az)];
        }
        $this->buildMouth();
        if ($color) {
            $this->eyeWhite = $this->onSide(38.9, 35.3, 0.66);
            $this->pupil = $this->onSide(39.8, 34.5, 0.09);
        } else {
            $b = $this->onSide(38.9, 35.3, 0.0);
            $z = $this->onSide(39.8, 34.5, 0.0);
            $this->eye = ['white' => [$b, $this->normal($b)], 'pupil' => [$z, $this->normal($z)]];
            foreach ([17.8, -17.6] as $lx) {
                foreach ([-4.1, 0.0, 4.1] as $dy) {
                    $p = $this->toSurface([$lx + 8.0, 11 + $dy, 2.4]);
                    $this->toenails[] = [$p, $this->normal($p)];
                }
            }
        }
    }

    /** @return array{float,float,float,float,float,float} */
    public function boundingBox(): array
    {
        return [-40.0, 60.0, -28.0, 28.0, $this->base ? -self::BASE_HEIGHT - 1 : -1.0, 57.5];
    }

    /**
     * Box in which a field can jump near the surface, or null. In the color version, the black bottoms of the
     * smile and of the mouth are added only near their paths (see multiColor()). Thus the black field
     * is not continuous there, and a test at one node says nothing about the nodes around it.
     *
     * @return array{float,float,float,float,float,float}|null
     */
    public function jumpBox(): ?array
    {
        return $this->color ? [30.0, 43.0, -INF, INF, 16.5, 34.0] : null;
    }

    public function partCount(): int
    {
        return $this->color ? 3 + (int) $this->base + (int) ($this->text !== null) : 1;
    }

    // ---------- setup ----------

    /** @return list<float> */
    private static function linspace(float $a, float $b, int $n): array
    {
        $w = [];
        for ($i = 0; $i < $n; $i++) {
            $w[] = $a + ($b - $a) * $i / ($n - 1);
        }
        return $w;
    }

    /** Cubic Bézier curve at the given parameters. */
    private static function bezier(array $p, array $ts): array
    {
        $w = [];
        foreach ($ts as $t) {
            $u = 1 - $t;
            $b = [$u ** 3, 3 * $u * $u * $t, 3 * $u * $t * $t, $t ** 3];
            $q = [];
            foreach (array_keys($p[0]) as $k) {
                $q[] = $b[0] * $p[0][$k] + $b[1] * $p[1][$k] + $b[2] * $p[2][$k] + $b[3] * $p[3][$k];
            }
            $w[] = $q;
        }
        return $w;
    }

    private function buildTrunk(): void
    {
        $axis = [[46.05, 29.25, 5.9], [47.7, 24.14, 5.55], [49.06, 18.98, 5.16], [49.82, 13.72, 4.77], [50.05, 8.36, 4.35], [50.12, 3.0, 3.8]];
        $p = [];
        for ($i = 0; $i <= 40; $i++) {
            $t = $i / 8;
            $k = min(4, (int) $t);
            $t -= $k;
            $p[] = [
                $axis[$k][0] + $t * ($axis[$k + 1][0] - $axis[$k][0]),
                $axis[$k][1] + $t * ($axis[$k + 1][1] - $axis[$k][1]),
                $axis[$k][2] + $t * ($axis[$k + 1][2] - $axis[$k][2]),
            ];
        }
        for ($r = 0; $r < 6; $r++) {                           // smooth the kinks of the axis
            $q = $p;
            for ($i = 1; $i < 40; $i++) {
                foreach ([0, 1, 2] as $k) {
                    $q[$i][$k] = ($p[$i - 1][$k] + 2 * $p[$i][$k] + $p[$i + 1][$k]) / 4;
                }
            }
            $p = $q;
        }
        for ($i = 0; $i < 40; $i++) {                          // cone with spheres at the ends, in the axial section
            [$ax, $az, $r1] = $p[$i];
            [$bx, $bz, $r2] = $p[$i + 1];
            $l = hypot($bx - $ax, $bz - $az);
            $s = ($r1 - $r2) / $l;
            $this->trunk[] = [$ax, $az, ($bx - $ax) / $l, ($bz - $az) / $l, $l, $r1, $r2, $s, sqrt(1.0 - $s * $s)];
        }
        // groups of 8 segments, each in a sphere: trunkField() skips a group if its sphere is too far
        foreach (array_chunk($this->trunk, 8) as $g => $segments) {
            $ends = array_slice($p, 8 * $g, 9);
            $cx = (min(array_column($ends, 0)) + max(array_column($ends, 0))) / 2;
            $cz = (min(array_column($ends, 1)) + max(array_column($ends, 1))) / 2;
            $radius = max(array_map(static fn (array $q): float => hypot($q[0] - $cx, $q[1] - $cz) + $q[2], $ends));
            $this->trunkGroups[] = [$cx, $cz, $radius + 1e-6, $segments];
        }
    }

    private function buildTail(): void
    {
        $p = [[-26.5, 43.0, 2.2], [-30.0, 41.2, 1.9], [-32.6, 38.0, 1.65], [-34.15, 34.0, 1.7], [-34.6, 30.5, 1.65], [-34.8, 27.5, 1.6]];
        $n = count($p);
        $g = [];
        for ($i = 0; $i < $n - 1; $i++) {                      // Catmull-Rom
            $a = $p[max(0, $i - 1)];
            $d = $p[min($n - 1, $i + 2)];
            for ($k = 0; $k < 6; $k++) {
                $t = $k / 6;
                $q = [];
                foreach ([0, 1, 2] as $j) {
                    $m1 = ($p[$i + 1][$j] - $a[$j]) / 2;
                    $m2 = ($d[$j] - $p[$i][$j]) / 2;
                    $q[] = (2 * $t ** 3 - 3 * $t ** 2 + 1) * $p[$i][$j] + ($t ** 3 - 2 * $t ** 2 + $t) * $m1
                        + (-2 * $t ** 3 + 3 * $t ** 2) * $p[$i + 1][$j] + ($t ** 3 - $t ** 2) * $m2;
                }
                $g[] = $q;
            }
        }
        $g[] = $p[$n - 1];
        for ($i = 0; $i < count($g) - 1; $i++) {
            $ex = $g[$i + 1][0] - $g[$i][0];
            $ez = $g[$i + 1][1] - $g[$i][1];
            $this->tail[] = [$g[$i][0], $g[$i][1], $ex, $ez, $ex * $ex + $ez * $ez, $g[$i][2], $g[$i + 1][2] - $g[$i][2]];
        }
    }

    /** D-shaped ear outline: u goes back (0 at the head), v goes up. */
    private static function earOutline(): array
    {
        $length = 24.0;
        $height = 17.0;
        $u0 = $length * 0.42;
        $w = [];
        for ($i = 0; $i < 240; $i++) {
            $t = 2 * M_PI * $i / 240;
            $c = cos($t);
            $s = sin($t);
            if ($c < 0) {
                $u = $u0 - $u0 * abs($c) ** 0.4;
                $v = $height * ($s < 0 ? -1 : 1) * abs($s) ** 0.4;
            } else {
                $u = $u0 + ($length - $u0) * $c;
                $v = $height * $s;
            }
            if ($s < 0) {
                $v -= 2.5 * max(0.0, $u / $length) ** 2 * -$s;
            }
            $w[] = [$u, $v];
        }
        return $w;
    }

    /** The "php" text from strokes with round ends, slanted as in the logo; centred at (0, 0). */
    private static function phpStrokes(): array
    {
        $r = 1.1;                                              // half of the stroke thickness
        $xh = 8.5;
        $arc = static function (float $x, float $y, float $rx, float $ry, float $a0, float $a1): array {
            $w = [];
            for ($i = 0; $i <= 32; $i++) {
                $a = $a0 + ($a1 - $a0) * $i / 32;
                $w[] = [$x + $rx * cos($a), $y + $ry * sin($a)];
            }
            return $w;
        };
        $ry = $xh / 2 - $r;
        $p = static fn (float $x): array => [
            [[$x + $r, $xh - $r], [$x + $r, -3.45 + $r]],
            $arc($x + 4.55, $xh / 2, 4.55 - $r, $ry, 0, 2 * M_PI),
        ];
        $h = static fn (float $x): array => [
            [[$x + $r, 11.75 - $r], [$x + $r, $r]],
            [...$arc($x + 4.15, $xh - $r - 2.85, 4.15 - $r, 2.85, M_PI, 0), [$x + 8.3 - $r, $r]],
        ];
        $lines = [...$p(0.0), ...$h(10.3), ...$p(19.9)];
        return array_map(static fn (array $l): array => array_map(
            static fn (array $q): array => [$q[0] - 14.5 + 0.18 * ($q[1] - 4.15), $q[1] - 4.15],
            $l,
        ), $lines);
    }

    private function gradient(array $p): array
    {
        [$x, $y, $z] = $p;
        return [
            ($this->body($x + 0.3, $y, $z) - $this->body($x - 0.3, $y, $z)) / 0.6,
            ($this->body($x, $y + 0.3, $z) - $this->body($x, $y - 0.3, $z)) / 0.6,
            ($this->body($x, $y, $z + 0.3) - $this->body($x, $y, $z - 0.3)) / 0.6,
        ];
    }

    private static function normalize(array $v): array
    {
        $l = sqrt($v[0] ** 2 + $v[1] ** 2 + $v[2] ** 2);
        return [$v[0] / $l, $v[1] / $l, $v[2] / $l];
    }

    private function normal(array $p): array
    {
        return self::normalize($this->gradient($p));
    }

    /** Point $depth mm below the side of the body (y > 0) along the normal. */
    private function onSide(float $x, float $z, float $depth): array
    {
        $y = 31.0;
        while ($y > 0 && $this->body($x, $y, $z) >= 0) {
            $y -= 0.25;
        }
        [$a, $b] = [$y, $y + 0.25];
        for ($i = 0; $i < 30; $i++) {
            $m = ($a + $b) / 2;
            $this->body($x, $m, $z) < 0 ? $a = $m : $b = $m;
        }
        $n = $this->normal([$x, $a, $z]);
        return [$x - $depth * $n[0], $a - $depth * $n[1], $z - $depth * $n[2]];
    }

    private function toSurface(array $p): array
    {
        for ($i = 0; $i < 8; $i++) {
            $g = $this->gradient($p);
            $f = $this->body($p[0], $p[1], $p[2]) / ($g[0] ** 2 + $g[1] ** 2 + $g[2] ** 2);
            $p = [$p[0] - $f * $g[0], $p[1] - $f * $g[1], $p[2] - $f * $g[2]];
        }
        return $p;
    }

    /** Mouth groove: from the bottom of the smile down the side of the face, then under the chin to the middle (y = 0). */
    private function buildMouth(): void
    {
        $side = array_map(fn (array $q): array => $this->onSide($q[0], $q[1], 0.0), self::bezier(self::MOUTH, self::linspace(1, 0.6, 24)));
        $j = $side[23];
        [$a, $b] = array_map(fn (array $q): array => $this->onSide($q[0], $q[1], 0.0), self::bezier(self::MOUTH, [0.59, 0.61]));
        $t = self::normalize([$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]]);
        $c = $this->toSurface([38.0, 0.0, 21.0]);
        $c[1] = 0.0;
        $lower = self::bezier([
            $j,
            [$j[0] + 2.5 * $t[0], $j[1] + 2.5 * $t[1], $j[2] + 2.5 * $t[2]],
            [$c[0], 3.5, $c[2]],
            $c,
        ], self::linspace(0, 1, 26));
        array_shift($lower);
        $this->mouthPath = array_map($this->toSurface(...), [...$side, ...$lower]);
        $this->mouthPath[count($this->mouthPath) - 1][1] = 0.0;
        $n = array_map($this->normal(...), $this->mouthPath);
        foreach ($n as $i => $_) {                             // smooth normal along the path
            $s = [0.0, 0.0, 0.0];
            for ($k = -1; $k <= 1; $k++) {
                $m = $n[max(0, min(count($n) - 1, $i + $k))];
                $s = [$s[0] + $m[0], $s[1] + $m[1], $s[2] + $m[2]];
            }
            $this->mouthNormals[] = self::normalize($s);
        }
        $this->mouthSegments = [];
        for ($i = 1; $i < count($this->mouthPath); $i++) {
            [$ax, $ay, $az] = $this->mouthPath[$i - 1];
            [$bx, $by, $bz] = $this->mouthPath[$i];
            [$ex, $ey, $ez] = [$bx - $ax, $by - $ay, $bz - $az];
            $this->mouthSegments[] = [$ax, $ay, $az, $ex, $ey, $ez, $ex * $ex + $ey * $ey + $ez * $ez];
        }
    }

    // ---------- fields ----------

    private static function smin(float $a, float $b, float $k): float
    {
        $h = 0.5 + 0.5 * ($b - $a) / $k;
        if ($h <= 0.0) {
            return $b;
        }
        if ($h >= 1.0) {
            return $a;
        }
        return $b + $h * ($a - $b) - $k * $h * (1.0 - $h);
    }

    private static function smax(float $a, float $b, float $k): float
    {
        return -self::smin(-$a, -$b, $k);
    }

    private static function ellipsoid(float $x, float $y, float $z, float $a, float $b, float $c): float
    {
        $x /= $a;
        $y /= $b;
        $z /= $c;
        $k0 = sqrt($x * $x + $y * $y + $z * $z);
        $x /= $a;
        $y /= $b;
        $z /= $c;
        return $k0 * ($k0 - 1.0) / (sqrt($x * $x + $y * $y + $z * $z) + 1e-6);
    }

    private function trunkField(float $x, float $y, float $z): float
    {
        // distance to the sphere around each group: a lower limit for the segments of the group
        $limits = [];
        $first = 0;
        $least = INF;
        foreach ($this->trunkGroups as $g => [$cx, $cz, $radius]) {
            $d = sqrt(($x - $cx) * ($x - $cx) + $y * $y + ($z - $cz) * ($z - $cz)) - $radius;
            $limits[] = $d;
            if ($d < $least) {
                $least = $d;
                $first = $g;
            }
        }
        $m = self::trunkGroup($this->trunkGroups[$first][3], $x, $y, $z, 1e9);
        foreach ($limits as $g => $d) {
            if ($d < $m && $g !== $first) {
                $m = self::trunkGroup($this->trunkGroups[$g][3], $x, $y, $z, $m);
            }
        }
        return $m;
    }

    private static function trunkGroup(array $segments, float $x, float $y, float $z, float $m): float
    {
        foreach ($segments as [$ax, $az, $ux, $uz, $l, $r1, $r2, $s, $c]) {
            $px = $x - $ax;
            $pz = $z - $az;
            $t = $px * $ux + $pz * $uz;                        // along the segment axis
            $q = $px * $uz - $pz * $ux;
            $h2 = $q * $q + $y * $y;                           // squared distance from the axis
            $h = sqrt($h2);
            $e = $t - $h * $s / $c;                            // projection on the axis along the cone normal
            if ($e <= 0.0) {
                $d = sqrt($h2 + $t * $t) - $r1;
            } elseif ($e >= $l) {
                $t -= $l;
                $d = sqrt($h2 + $t * $t) - $r2;
            } else {
                $d = $h * $c + $t * $s - $r1;
            }
            if ($d < $m) {
                $m = $d;
            }
        }
        return $m;
    }

    /** Flat ear with a thick round edge (y >= 0). */
    private function earField(float $x, float $y, float $z): float
    {
        // placement from czesci.py: angle 24°, front edge 3.5 mm inside the head, scale 0.96
        $x -= 28.597409;                                       // 26.5 + 3.5·cos 24° - 1.1
        $y -= 10.576422;                                       // 12 - 3.5·sin 24°
        $v = ($z - 38.8) / 0.96;
        $u = (-0.913545 * $x + 0.406737 * $y) / 0.96;
        $w = (0.406737 * $x + 0.913545 * $y) / 0.96;
        $w -= -0.5 + 6.0 * $u / 24.0 - 2.0 * $v / 17.0;        // tilt of the back and of the bottom
        $a = $this->earOutline->at($u, $v) + 1.2;
        $b = abs($w) * 0.9636 - 0.2;                           // 0.9636: tilt of the ear; thickness 2 × 1.4 mm
        $m = $a > $b ? $a : $b;
        if ($a > 0.0 && $b > 0.0) {
            $m = sqrt($a * $a + $b * $b);
        }
        return 0.96 * ($m - 1.2);
    }

    /** The whole body without details. Symmetric about y = 0. */
    public function body(float $x, float $y, float $z): float
    {
        // ellipsoid() and smin() are written out here: this is the hottest code of the program
        $y = $y < 0.0 ? -$y : $y;
        $ex = ($x + 3.22) / 27.14;
        $ey = $y / 21.0;
        $ez = ($z - 31.21) / 17.7;
        $k = sqrt($ex * $ex + $ey * $ey + $ez * $ez);
        $ex /= 27.14;
        $ey /= 21.0;
        $ez /= 17.7;
        $e = $k * ($k - 1.0) / (sqrt($ex * $ex + $ey * $ey + $ez * $ez) + 1e-6);
        $s = $e;
        $ex = ($x + 2.59) / 27.72;
        $ey = $y / 17.5;
        $ez = ($z - 38.89) / 14.32;
        $k = sqrt($ex * $ex + $ey * $ey + $ez * $ez);
        $ex /= 27.72;
        $ey /= 17.5;
        $ez /= 14.32;
        $e = $k * ($k - 1.0) / (sqrt($ex * $ex + $ey * $ey + $ez * $ez) + 1e-6);
        $h = 0.5 + 0.5 * ($e - $s) / 3.0;
        if ($h <= 0.0) {
            $s = $e;
        } elseif ($h < 1.0) {
            $s = $e + $h * ($s - $e) - 3.0 * $h * (1.0 - $h);
        }
        $ex = ($x + 20.82) / 4.0;
        $ey = $y / 12.0;
        $ez = ($z - 20.09) / 8.08;
        $k = sqrt($ex * $ex + $ey * $ey + $ez * $ez);
        $ex /= 4.0;
        $ey /= 12.0;
        $ez /= 8.08;
        $e = $k * ($k - 1.0) / (sqrt($ex * $ex + $ey * $ey + $ez * $ez) + 1e-6);
        $h = 0.5 + 0.5 * ($e - $s) / 3.0;
        if ($h <= 0.0) {
            $s = $e;
        } elseif ($h < 1.0) {
            $s = $e + $h * ($s - $e) - 3.0 * $h * (1.0 - $h);
        }
        $ex = ($x - 27.33) / 21.15;
        $ey = $y / 15.0;
        $ez = ($z - 35.46) / 15.95;
        $k = sqrt($ex * $ex + $ey * $ey + $ez * $ez);
        $ex /= 21.15;
        $ey /= 15.0;
        $ez /= 15.95;
        $e = $k * ($k - 1.0) / (sqrt($ex * $ex + $ey * $ey + $ez * $ez) + 1e-6);
        $h = 0.5 + 0.5 * ($e - $s) / 8.0;
        if ($h <= 0.0) {
            $s = $e;
        } elseif ($h < 1.0) {
            $s = $e + $h * ($s - $e) - 8.0 * $h * (1.0 - $h);
        }
        $t = 1e9;
        if ($x > 32.0 && $z < 43.0) {
            $t = $this->trunkField($x, $y, $z);
            $h = 0.5 + 0.5 * ($t - $s) / 4.0;
            if ($h <= 0.0) {
                $s = $t;
            } elseif ($h < 1.0) {
                $s = $t + $h * ($s - $t) - 4.0 * $h * (1.0 - $h);
            }
        }
        // legs: vertical cylinders with a sphere at the end inside the body
        $zn = $z > 27.0 ? $z - 27.0 : ($z < -3.0 ? $z + 3.0 : 0.0);
        $yn = $y - 11.0;
        $yn = $yn * $yn + $zn * $zn;
        $xn = $x - 17.8;
        $e = sqrt($xn * $xn + $yn) - 8.1;
        $h = 0.5 + 0.5 * ($e - $s) / 5.0;
        if ($h <= 0.0) {
            $s = $e;
        } elseif ($h < 1.0) {
            $s = $e + $h * ($s - $e) - 5.0 * $h * (1.0 - $h);
        }
        $xn = $x + 17.6;
        $e = sqrt($xn * $xn + $yn) - 8.1;
        $h = 0.5 + 0.5 * ($e - $s) / 5.0;
        if ($h <= 0.0) {
            $s = $e;
        } elseif ($h < 1.0) {
            $s = $e + $h * ($s - $e) - 5.0 * $h * (1.0 - $h);
        }
        if ($x < 38.0 && $x > -4.0 && $y > 4.0 && $z > 12.0) {
            $s = self::smin($s, $this->earField($x, $y, $z), 1.5);
        }
        if ($x < -16.0 && $z > 12.0 && $y < 12.0) {
            $d = 1e9;
            foreach ($this->tail as [$ax, $az, $ex, $ez, $l2, $r, $dr]) {
                $px = $x - $ax;
                $pz = $z - $az;
                $h = ($px * $ex + $pz * $ez) / $l2;
                $h = $h < 0.0 ? 0.0 : ($h > 1.0 ? 1.0 : $h);
                $px -= $h * $ex;
                $pz -= $h * $ez;
                $q = sqrt($px * $px + $pz * $pz + $y * $y) - $r - $h * $dr;
                if ($q < $d) {
                    $d = $q;
                }
            }
            $s = self::smin($s, $d, 2.0);
            $zz = ($z - 24.5) / 4.6;                           // tail tuft: a drop that gets narrower at the bottom
            $k = 1.0;
            if ($zz < 0.0) {
                $c = $zz < -1.15 ? -1.0 : $zz / (1.0 - 0.13 * $zz * $zz * $zz);
                $k = 1.0 - 0.3 * $c * $c;
                $zz /= 1.0 - 0.15 * $c * $c * $c;
            }
            $s = self::smin($s, self::ellipsoid($x + 34.8, $y, $zz * 4.6, 2.6 * $k, 2.4 * $k, 4.6), 1.2);
        }
        if ($x < -2.0 && $x > -31.0 && $z < 30.0) {            // arch between the hind legs
            $r = (-8.0 - $x) / 11.0;
            $r = $r < 0.0 ? 0.0 : ($r > 1.0 ? 1.0 : $r);
            $zc = 10.1 + 9.0 * $r * $r * (3.0 - 2.0 * $r);
            $l = $z < $zc ? $y - 2.9 : sqrt($y * $y + ($z - $zc) * ($z - $zc)) - 2.9;
            $l = self::smax(self::smax($l, -26.5 - $x, 1.0), $x + 6.0, 1.0);
            $s = self::smax($s, -$l, 1.2);
        }
        if ($this->base) {
            return max($s, -$z - self::EMBED);
        }
        $s = self::smax($s, -$z, 2.5);                         // flat bottom
        return min($s, max($t, -$z));                          // the tip of the trunk stands on the print bed
    }

    private function smileField(float $x, float $z): float
    {
        if ($x < 30.0 || $x > 43.0 || $z < 23.0 || $z > 34.0) {
            return 3.0;
        }
        $m = 1e9;
        foreach ($this->smileSegments as [$ax, $az, $ex, $ez, $l2]) {
            $h = (($x - $ax) * $ex + ($z - $az) * $ez) / $l2;
            $h = $h < 0.0 ? 0.0 : ($h > 1.0 ? 1.0 : $h);
            $d = hypot($x - $ax - $h * $ex, $z - $az - $h * $ez);
            if ($d < $m) {
                $m = $d;
            }
        }
        return $m;
    }

    /** @return array{float,float} distance from the mouth path and lateral distance from it */
    private function mouthField(float $x, float $y, float $z): array
    {
        if ($x < 33.0 || $x > 42.0 || $y > 15.0 || $z < 16.5 || $z > 31.0) {
            return [3.0, 3.0];
        }
        $m = 1e9;
        $i = 0;
        $h = $vx = $vy = $vz = 0.0;
        foreach ($this->mouthSegments as $k => [$ax, $ay, $az, $ex, $ey, $ez, $l2]) {
            $g = (($x - $ax) * $ex + ($y - $ay) * $ey + ($z - $az) * $ez) / $l2;
            $g = $g < 0.0 ? 0.0 : ($g > 1.0 ? 1.0 : $g);
            $ux = $x - $ax - $g * $ex;
            $uy = $y - $ay - $g * $ey;
            $uz = $z - $az - $g * $ez;
            $d = $ux * $ux + $uy * $uy + $uz * $uz;
            if ($d < $m) {
                $m = $d;
                $i = $k + 1;
                $h = $g;
                $vx = $ux;
                $vy = $uy;
                $vz = $uz;
            }
        }
        $a = $this->mouthNormals[$i - 1];
        $b = $this->mouthNormals[$i];
        $n = self::normalize([$a[0] + $h * ($b[0] - $a[0]), $a[1] + $h * ($b[1] - $a[1]), $a[2] + $h * ($b[2] - $a[2])]);
        $t = $vx * $n[0] + $vy * $n[1] + $vz * $n[2];
        $t = $m - $t * $t;
        return [sqrt($m), sqrt($t > 0.0 ? $t : 0.0)];
    }

    private static function eyebrow(float $x, float $z): float
    {
        $a = atan2($z - 36.4, $x - 39.2);
        $a = $a < 1.396263 ? 1.396263 : ($a > 2.181662 ? 2.181662 : $a);  // 80°..125°
        return hypot($x - 39.2 - 6.0 * cos($a), $z - 36.4 - 6.0 * sin($a));
    }

    private static function sphere(array $c, float $x, float $y, float $z, float $r): float
    {
        return sqrt(($x - $c[0]) ** 2 + ($y - $c[1]) ** 2 + ($z - $c[2]) ** 2) - $r;
    }

    /** Distance from the axis through a point along its normal. */
    private static function axisDistance(array $axis, float $x, float $y, float $z): float
    {
        [$p, $n] = $axis;
        $x -= $p[0];
        $y -= $p[1];
        $z -= $p[2];
        $t = $x * $n[0] + $y * $n[1] + $z * $n[2];
        return sqrt(max(0.0, $x * $x + $y * $y + $z * $z - $t * $t));
    }

    private function baseField(float $x, float $y, float $z): float
    {
        $a = $x - 10.0;
        $a = ($a < 0.0 ? -$a : $a) - 39.0;                     // 94 × 48 mm, corner radius 8
        $b = ($y < 0.0 ? -$y : $y) - 16.0;
        $m = $a > $b ? $a : $b;
        $d = hypot($a > 0.0 ? $a : 0.0, $b > 0.0 ? $b : 0.0) + ($m < 0.0 ? $m : 0.0) - 8.0;
        $a = $d + 1.0;                                         // top edge radius 1
        $b = $z + 1.0;
        $m = $a > $b ? $a : $b;
        $d = hypot($a > 0.0 ? $a : 0.0, $b > 0.0 ? $b : 0.0) + ($m < 0.0 ? $m : 0.0) - 1.0;
        $b = -$z - self::BASE_HEIGHT;
        return $d > $b ? $d : $b;
    }

    private function textField(float $x, float $y, float $z): float
    {
        return $this->text?->at($y > 0 ? 10.0 - $x : $x - 10.0, $z + self::BASE_HEIGHT / 2) ?? 4.0;
    }

    /** @return list<float> field values of the parts: [whole] or [blue, white, black, base, text] */
    public function fields(float $x, float $y, float $z): array
    {
        $s = $this->body($x, $y, $z);
        $w = $this->color ? $this->multiColor($s, $x, $y, $z) : [$this->singleColor($s, $x, $y, $z)];
        if (!$this->base) {
            return $w;
        }
        $p = $this->baseField($x, $y, $z);
        if (!$this->color) {
            if ($p > -3.0 && $p < 3.0) {
                $n = max($this->textField($x, $y, $z), 15.0 - abs($y), -$p - $this->engraving);
                $p = self::smax($p, -$n, 0.3);
            }
            return [self::smin($w[0], $p, 0.8)];
        }
        $n = max($this->textField($x, $y, $z), 15.0 - abs($y), -$p - $this->depth);
        $w[] = max($p, -$n, -$s - self::OVERLAP);
        if ($this->text !== null) {
            $w[] = max($p, $n - self::OVERLAP);
        }
        return $w;
    }

    private function phpField(float $x, float $y, float $z): float
    {
        return $this->php->at($y > 0 ? -6.0 - $x : $x + 6.0, $z - 32.5);
    }

    private function singleColor(float $s, float $x, float $y, float $z): float
    {
        if ($s > 3.0 || $s < -5.0) {
            return $s;
        }
        $f = $s;
        $ay = abs($y);
        if ($x > 28.0 && $z > 16.0) {
            $r = sqrt($this->smileField($x, $z) ** 2 + $s * $s) - 1.0;
            $f = self::smax($f, -max($r, 3.0 - $ay), self::ROUNDING);
            $f = self::smax($f, 1.0 - $this->mouthField($x, $ay, $z)[0], self::ROUNDING);
            if (self::sphere($this->eye['white'][0], $x, $ay, $z, 7.5) < 0.0) {
                // eye white: a flat disc above the side; pupil: a dimple in the disc
                $k = (self::axisDistance($this->eye['white'], $x, $ay, $z) - 4.4 + 0.8 * $s) / 1.280625;
                $k = self::smax($k, $s - 0.7, 0.5);
                $d = (self::axisDistance($this->eye['pupil'], $x, $ay, $z) - 0.8 - 0.8 * ($s + 0.3)) / 1.280625;
                $d = self::smax($d, -0.3 - $s, 0.5);
                $f = self::smax(self::smin($f, $k, 0.5), -$d, 0.5);
            }
            $r = hypot(self::eyebrow($x, $z), $s + 0.45) - 1.1;
            $f = self::smin($f, max($r, 6.0 - $ay), 0.7);
        }
        if ($z < 6.0) {
            foreach ($this->toenails as $axis) {
                if (self::sphere($axis[0], $x, $ay, $z, 3.5) < 0.0) {
                    $r = self::axisDistance($axis, $x, $ay, $z) / 1.9;
                    $f -= 0.5 * max(0.0, 1.0 - $r * $r);
                }
            }
        }
        $n = self::smax(max($this->phpField($x, $y, $z), 8.0 - $ay), -$s - $this->engraving, 0.4);
        return self::smax($f, -$n, self::ROUNDING);
    }

    /** The body with the mouth grooves, without edge rounding. */
    private function withMouth(float $s, float $x, float $ay, float $z): float
    {
        $r = hypot($this->smileField($x, $z), $s) - 1.0;
        return max($s, -max($r, 3.0 - $ay), 1.0 - $this->mouthField($x, $ay, $z)[0]);
    }

    /** @return array{float,float,float} */
    private function multiColor(float $s, float $x, float $y, float $z): array
    {
        if ($s > 3.0) {
            return [$s, $s, $s];
        }
        if ($s < -7.0) {
            return [$s, -$s - $this->depth, -$s - $this->depth];
        }
        $ay = abs($y);
        $g = $this->depth;
        $n = $this->phpField($x, $y, $z);
        $layer = 8.0 - $ay;
        if (-$s - $g > $layer) {
            $layer = -$s - $g;
        }
        $black = $n > $layer ? $n : $layer;
        $white = $n - 0.9 > $layer ? $n - 0.9 : $layer;
        if ($x > 28.0 && $z > 16.0) {
            $s0 = $s;
            [$mouthDist, $lateral] = $this->mouthField($x, $ay, $z);
            $smileDist = $this->smileField($x, $z);
            $s = max($s, -max(hypot($smileDist, $s) - 1.0, 3.0 - $ay), 1.0 - $mouthDist);
            $black = min($black, self::sphere($this->pupil, $x, $ay, $z, 1.9));
            $white = min($white, self::sphere($this->eyeWhite, $x, $ay, $z, 3.6));
            $black = min($black, max(self::eyebrow($x, $z) - 0.7, -$s0 - $g, 6.0 - $ay));
            if ($smileDist < 2.5) {
                // black bottom of the smile only under a wall that faces sideways
                $outer = $this->withMouth($this->body($x, $ay + $g, $z), $x, $ay + $g, $z);
                $black = min($black, max($smileDist - 0.65, -$s - $g, -$outer, 3.0 - $ay));
            }
            if ($mouthDist < 2.9) {
                [$a, $b] = $this->mouthPath;
                $t = self::normalize([$b[0] - $a[0], $b[1] - $a[1], $b[2] - $a[2]]);
                $c = -(($x - $a[0]) * $t[0] + ($ay - $a[1]) * $t[1] + ($z - $a[2]) * $t[2]);
                $black = min($black, max(-$s - $g, $lateral - 0.65, $mouthDist - 1.0 - $g, $c));
            }
        }
        if ($z < 8.0) {
            foreach ([17.8, -17.6] as $lx) {
                foreach ([6.9, 11.0, 15.1] as $py) {
                    $white = min($white, sqrt(($x - $lx - 8.0) ** 2 + ($ay - $py) ** 2 + ($z - 2.4) ** 2) - 1.9);
                }
            }
        }
        if (-$black > $white) {
            $white = -$black;
        }
        $inlay = -($white < $black ? $white : $black);
        $w = $white - self::OVERLAP;
        $b = $black - self::OVERLAP;
        return [$s > $inlay ? $s : $inlay, $s > $w ? $s : $w, $s > $b ? $s : $b];
    }
}
