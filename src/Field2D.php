<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

use function array_fill;
use function ceil;
use function count;
use function max;
use function min;
use function sqrt;

/** 2D distance field on a grid (mm, < 0 inside the shape), with bilinear lookup. */
final class Field2D
{
    private const OUTSIDE = 4.0;                               // value outside the grid
    private const TILE = 4;                                    // tile side of the nearest-segment search, in nodes

    /** @var list<float> */
    private array $values = [];
    private readonly int $nx;
    private readonly int $ny;

    private function __construct(private readonly float $x0, private readonly float $y0, float $x1, float $y1, private readonly float $step)
    {
        $this->nx = (int) ceil(($x1 - $x0) / $step) + 1;
        $this->ny = (int) ceil(($y1 - $y0) / $step) + 1;
    }

    public function at(float $x, float $y): float
    {
        $u = ($x - $this->x0) / $this->step;
        $w = ($y - $this->y0) / $this->step;
        if ($u < 0.0 || $w < 0.0 || $u >= $this->nx - 1 || $w >= $this->ny - 1) {
            return self::OUTSIDE;
        }
        $i = (int) $u;
        $j = (int) $w;
        $u -= $i;
        $w -= $j;
        $k = $j * $this->nx + $i;
        $a = $this->values[$k] + $u * ($this->values[$k + 1] - $this->values[$k]);
        $k += $this->nx;
        $b = $this->values[$k] + $u * ($this->values[$k + 1] - $this->values[$k]);
        return $a + $w * ($b - $a);
    }

    /**
     * Closed polylines, non-zero winding rule.
     *
     * @param list<list<list<array{float,float}>>> $groups groups of contours (for example glyphs)
     */
    public static function fromContours(array $groups, float $step): self
    {
        $segments = [];
        $boxes = [];
        foreach ($groups as $contours) {
            $o = [];
            $p = [INF, INF, -INF, -INF];
            foreach ($contours as $k) {
                $a = $k[count($k) - 1];
                foreach ($k as $b) {
                    $o[] = [$a[0], $a[1], $b[0], $b[1]];
                    $p = [min($p[0], $b[0]), min($p[1], $b[1]), max($p[2], $b[0]), max($p[3], $b[1])];
                    $a = $b;
                }
            }
            $segments[] = $o;
            $boxes[] = $p;
        }
        $margin = self::OUTSIDE + $step;
        $field = new self(
            min(array_column($boxes, 0)) - $margin,
            min(array_column($boxes, 1)) - $margin,
            max(array_column($boxes, 2)) + $margin,
            max(array_column($boxes, 3)) + $margin,
            $step,
        );
        $d2 = $field->squaredDistances(array_merge(...$segments));
        // winding number: only inside the bounding box of a group, only the segments that cross the row
        $inside = [];
        $xs = [];
        for ($i = 0; $i < $field->nx; $i++) {
            $xs[] = $field->x0 + $i * $step;
        }
        foreach ($segments as $g => $o) {
            $p = $boxes[$g];
            for ($i0 = 0; $i0 < $field->nx && $xs[$i0] < $p[0]; $i0++);
            for ($i1 = $field->nx - 1; $i1 >= 0 && $xs[$i1] > $p[2]; $i1--);
            for ($j = 0; $j < $field->ny; $j++) {
                $y = $field->y0 + $j * $step;
                if ($y < $p[1] || $y > $p[3]) {
                    continue;
                }
                $up = $down = [];
                foreach ($o as $s) {
                    if ($s[1] <= $y) {
                        if ($s[3] > $y) {
                            $up[] = $s;
                        }
                    } elseif ($s[3] <= $y) {
                        $down[] = $s;
                    }
                }
                for ($i = $i0, $k = $j * $field->nx + $i0; $i <= $i1; $i++, $k++) {
                    $x = $xs[$i];
                    $winding = 0;
                    foreach ($up as [$ax, $ay, $bx, $by]) {
                        if (($bx - $ax) * ($y - $ay) - ($by - $ay) * ($x - $ax) > 0.0) {
                            $winding++;
                        }
                    }
                    foreach ($down as [$ax, $ay, $bx, $by]) {
                        if (($bx - $ax) * ($y - $ay) - ($by - $ay) * ($x - $ax) < 0.0) {
                            $winding--;
                        }
                    }
                    if ($winding !== 0) {
                        $inside[$k] = true;
                    }
                }
            }
        }
        foreach ($d2 as $k => $d) {
            $field->values[] = isset($inside[$k]) ? -sqrt($d) : sqrt($d);
        }
        return $field;
    }

    /**
     * Squared distance from every grid node to the nearest segment (at most 1e9).
     * The nodes are processed in tiles. A segment can be the nearest one for a node of a tile only if
     * its distance from the tile centre is at most the smallest such distance plus the tile diagonal.
     * The other segments are skipped, so the result is the same as a search through all segments.
     *
     * @param list<array{float,float,float,float}> $segments
     * @return list<float>
     */
    private function squaredDistances(array $segments): array
    {
        $ax = $ay = $ex = $ey = $ll = [];
        foreach ($segments as [$x0, $y0, $x1, $y1]) {
            $ax[] = $x0;
            $ay[] = $y0;
            $ex[] = $x1 - $x0;
            $ey[] = $y1 - $y0;
            $ll[] = ($x1 - $x0) * ($x1 - $x0) + ($y1 - $y0) * ($y1 - $y0);
        }
        $all = array_keys($ax);
        $nx = $this->nx;
        $ny = $this->ny;
        $step = $this->step;
        $result = array_fill(0, $nx * $ny, 1e9);
        $coarse = self::TILE * self::TILE;
        for ($J = 0; $J < $ny; $J += $coarse) {
            for ($I = 0; $I < $nx; $I += $coarse) {
                $some = $this->near($all, $I, $J, $coarse, $ax, $ay, $ex, $ey, $ll);
                for ($j0 = $J, $jEnd = min($ny, $J + $coarse); $j0 < $jEnd; $j0 += self::TILE) {
                    for ($i0 = $I, $iEnd = min($nx, $I + $coarse); $i0 < $iEnd; $i0 += self::TILE) {
                        $near = $this->near($some, $i0, $j0, self::TILE, $ax, $ay, $ex, $ey, $ll);
                        for ($j = $j0, $j1 = min($ny, $j0 + self::TILE); $j < $j1; $j++) {
                            $y = $this->y0 + $j * $step;
                            for ($i = $i0, $i1 = min($nx, $i0 + self::TILE); $i < $i1; $i++) {
                                $x = $this->x0 + $i * $step;
                                $d2 = 1e9;
                                foreach ($near as $s) {
                                    $px = $x - $ax[$s];
                                    $py = $y - $ay[$s];
                                    $l = $ll[$s];
                                    $h = $l > 0.0 ? ($px * $ex[$s] + $py * $ey[$s]) / $l : 0.0;
                                    $h = $h < 0.0 ? 0.0 : ($h > 1.0 ? 1.0 : $h);
                                    $qx = $px - $h * $ex[$s];
                                    $qy = $py - $h * $ey[$s];
                                    $q = $qx * $qx + $qy * $qy;
                                    if ($q < $d2) {
                                        $d2 = $q;
                                    }
                                }
                                $result[$j * $nx + $i] = $d2;
                            }
                        }
                    }
                }
            }
        }
        return $result;
    }

    /**
     * The segments from $candidates that can be the nearest ones for a node of the tile of $size × $size nodes at ($i0, $j0).
     *
     * @return list<int>
     */
    private function near(array $candidates, int $i0, int $j0, int $size, array $ax, array $ay, array $ex, array $ey, array $ll): array
    {
        $half = ($size - 1) / 2;
        $x = $this->x0 + ($i0 + $half) * $this->step;
        $y = $this->y0 + ($j0 + $half) * $this->step;
        $best = INF;
        $dist = [];
        foreach ($candidates as $s) {
            $px = $x - $ax[$s];
            $py = $y - $ay[$s];
            $l = $ll[$s];
            $h = $l > 0.0 ? ($px * $ex[$s] + $py * $ey[$s]) / $l : 0.0;
            $h = $h < 0.0 ? 0.0 : ($h > 1.0 ? 1.0 : $h);
            $qx = $px - $h * $ex[$s];
            $qy = $py - $h * $ey[$s];
            $q = $qx * $qx + $qy * $qy;
            $dist[] = $q;
            if ($q < $best) {
                $best = $q;
            }
        }
        // a node is at most half a tile diagonal from the centre; 1.001 and 1e-9 cover the rounding
        $limit = (sqrt($best) + 1.001 * 2 * $half * $this->step * M_SQRT2 + 1e-9) ** 2;
        $near = [];
        foreach ($candidates as $k => $s) {
            if ($dist[$k] <= $limit) {
                $near[] = $s;
            }
        }
        return $near;
    }

    /**
     * Strokes: open polylines with constant thickness and round ends.
     *
     * @param list<list<array{float,float}>> $lines
     */
    public static function fromStrokes(array $lines, float $thickness, float $step): self
    {
        $segments = [];
        $xs = $ys = [];
        foreach ($lines as $l) {
            for ($i = 1; $i < count($l); $i++) {
                $segments[] = [$l[$i - 1][0], $l[$i - 1][1], $l[$i][0], $l[$i][1]];
            }
            $xs = [...$xs, ...array_column($l, 0)];
            $ys = [...$ys, ...array_column($l, 1)];
        }
        $margin = self::OUTSIDE + $thickness / 2 + $step;
        $field = new self(min($xs) - $margin, min($ys) - $margin, max($xs) + $margin, max($ys) + $margin, $step);
        foreach ($field->squaredDistances($segments) as $d2) {
            $field->values[] = sqrt($d2) - $thickness / 2;
        }
        return $field;
    }
}
