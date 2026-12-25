<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

use function abs;
use function array_fill;
use function ceil;
use function count;
use function intdiv;
use function min;
use function sqrt;

/**
 * Marching cubes in 8³ blocks. Blocks far from the surface are skipped.
 * One rule on the cube faces generates the case table, so neighbouring cells always match.
 */
final class Mesher
{
    private const B = 8;

    /** @var list<list<int>> triangles (edge numbers) for the 256 corner configurations */
    private array $cases = [];
    /** @var list<array{int,int}> edges: start corner and axis */
    private array $edges = [];
    // tables for the search inside a block, see buildTables()
    /** @var list<int> */
    private array $nodeI = [];
    private array $nodeJ = [];
    private array $nodeK = [];
    private array $centres4 = [];
    private array $centres2 = [];
    /** @var list<list<int>> */
    private array $children4 = [];
    private array $nodes2 = [];
    private array $cells2 = [];
    private readonly int $nx;
    private readonly int $ny;
    private readonly int $nz;
    private readonly float $x0;
    private readonly float $y0;
    private readonly float $z0;

    public function __construct(private readonly Model $model, private readonly float $step)
    {
        [$x0, $x1, $y0, $y1, $z0, $z1] = $model->boundingBox();
        // offset by a fraction of the step: flat walls do not hit the grid nodes
        $this->x0 = $x0 - 0.37 * $step;
        $this->y0 = $y0 - 0.41 * $step;
        $this->z0 = $z0 - 0.33 * $step;
        $this->nx = (int) ceil(($x1 - $this->x0) / $step / self::B);
        $this->ny = (int) ceil(($y1 - $this->y0) / $step / self::B);
        $this->nz = (int) ceil(($z1 - $this->z0) / $step / self::B);
        $this->buildCases();
        $this->buildTables();
    }

    private function buildCases(): void
    {
        $number = [];
        for ($axis = 0; $axis < 3; $axis++) {
            for ($c = 0; $c < 8; $c++) {
                if (!($c >> $axis & 1)) {
                    $number[$c . '-' . ($c | 1 << $axis)] = $number[($c | 1 << $axis) . '-' . $c] = count($this->edges);
                    $this->edges[] = [$c, $axis];
                }
            }
        }
        $faces = [];
        for ($a = 0; $a < 3; $a++) {
            $b = 1 << ($a + 1) % 3;
            $c = 1 << ($a + 2) % 3;
            $faces[] = [1 << $a, 1 << $a | $b, 1 << $a | $b | $c, 1 << $a | $c];
            $faces[] = [0, $c, $b | $c, $b];
        }
        $facesOfEdge = array_fill(0, 12, []);
        foreach ($faces as $s => $cycle) {
            for ($k = 0; $k < 4; $k++) {
                $facesOfEdge[$number[$cycle[$k] . '-' . $cycle[($k + 1) % 4]]][] = $s;
            }
        }
        for ($m = 0; $m < 256; $m++) {
            $next = [];
            foreach ($faces as $cycle) {
                for ($k = 0; $k < 4; $k++) {
                    if (($m >> $cycle[$k] & 1) || !($m >> $cycle[($k + 1) % 4] & 1)) {
                        continue;                              // look for an entry into the solid
                    }
                    $j = $k + 1;
                    while ($m >> $cycle[($j + 1) % 4] & 1) {
                        $j++;
                    }
                    $entry = $number[$cycle[$k] . '-' . $cycle[($k + 1) % 4]];
                    $exit = $number[$cycle[$j % 4] . '-' . $cycle[($j + 1) % 4]];
                    $next[$entry] = $exit;
                }
            }
            $triangles = [];
            while ($next) {
                $p = [];
                $e = array_key_first($next);
                while (isset($next[$e])) {
                    $p[] = $e;
                    $n = $next[$e];
                    unset($next[$e]);
                    $e = $n;
                }
                // fan from the vertex that puts the fewest diagonals on a cube face
                $n = count($p);
                $best = [99, 0];
                for ($s = 0; $s < $n; $s++) {
                    $bad = 0;
                    for ($k = 2; $k < $n - 1; $k++) {
                        $bad += array_intersect($facesOfEdge[$p[$s]], $facesOfEdge[$p[($s + $k) % $n]]) ? 1 : 0;
                    }
                    $best = min($best, [$bad, $s]);
                }
                for ($k = 1; $k < $n - 1; $k++) {
                    array_push($triangles, $p[$best[1]], $p[($best[1] + $k) % $n], $p[($best[1] + $k + 1) % $n]);
                }
            }
            $this->cases[] = $triangles;
        }
    }

    /**
     * Computes every $total-th block, starting with block $number.
     *
     * @return list<array{list<int>,list<float>,list<int>}> for each part: edge keys, coordinates, triangles
     */
    public function compute(int $number, int $total): array
    {
        $partCount = $this->model->partCount();
        $result = array_fill(0, $partCount, [[], [], []]);
        $half = self::B * $this->step / 2;
        $threshold = 1.3 * $half * sqrt(3) + 0.6;              // the fields are not exact distances: margin of 30% and 0.6 mm
        $i = 0;
        for ($bz = 0; $bz < $this->nz; $bz++) {
            for ($by = 0; $by < $this->ny; $by++) {
                for ($bx = 0; $bx < $this->nx; $bx++) {
                    if ($i++ % $total !== $number) {
                        continue;
                    }
                    $w = $this->model->fields(
                        $this->x0 + (2 * $bx + 1) * $half,
                        $this->y0 + (2 * $by + 1) * $half,
                        $this->z0 + (2 * $bz + 1) * $half,
                    );
                    foreach ($w as $v) {
                        if (abs($v) < $threshold) {
                            $this->block($bx * self::B, $by * self::B, $bz * self::B, $partCount, $result);
                            break;
                        }
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Tables for the search inside a block: 8 sub-blocks of 4³ cells, each with 8 sub-blocks of 2³ cells.
     * The centre of each sub-block is a grid node, so the test value is not wasted.
     */
    private function buildTables(): void
    {
        $n = self::B + 1;
        for ($p = 0; $p < $n ** 3; $p++) {
            $this->nodeI[] = $p % $n;
            $this->nodeJ[] = intdiv($p, $n) % $n;
            $this->nodeK[] = intdiv($p, $n * $n);
        }
        $node = static fn (int $i, int $j, int $k): int => $i + $n * ($j + $n * $k);
        for ($q = 0; $q < 8; $q++) {
            [$a, $b, $c] = [4 * ($q & 1), 4 * ($q >> 1 & 1), 4 * ($q >> 2)];
            $this->centres4[] = $node($a + 2, $b + 2, $c + 2);
            $children = [];
            for ($r = 0; $r < 8; $r++) {
                [$d, $e, $f] = [$a + 2 * ($r & 1), $b + 2 * ($r >> 1 & 1), $c + 2 * ($r >> 2)];
                $children[] = count($this->centres2);
                $this->centres2[] = $node($d + 1, $e + 1, $f + 1);
                $nodes = $cells = [];
                for ($t = 0; $t < 27; $t++) {
                    $nodes[] = $node($d + $t % 3, $e + intdiv($t, 3) % 3, $f + intdiv($t, 9));
                }
                for ($t = 0; $t < 8; $t++) {
                    $cells[] = $node($d + ($t & 1), $e + ($t >> 1 & 1), $f + ($t >> 2));
                }
                $this->nodes2[] = $nodes;
                $this->cells2[] = $cells;
            }
            $this->children4[] = $children;
        }
    }

    /**
     * Computes the fields only near the surface: the test of compute() is repeated for the sub-blocks
     * of 4³ and of 2³ cells, with the threshold for their size. Only the cells of the 2³ sub-blocks
     * that pass the test go to the marching cubes.
     */
    private function block(int $ox, int $oy, int $oz, int $partCount, array &$result): void
    {
        $n = self::B + 1;
        $xs = $ys = $zs = [];
        for ($i = 0; $i < $n; $i++) {
            $xs[] = $this->x0 + ($ox + $i) * $this->step;
            $ys[] = $this->y0 + ($oy + $i) * $this->step;
            $zs[] = $this->z0 + ($oz + $i) * $this->step;
        }
        $nodeI = $this->nodeI;
        $nodeJ = $this->nodeJ;
        $nodeK = $this->nodeK;
        $model = $this->model;
        $known = array_fill(0, $n ** 3, false);
        $values = array_fill(0, $partCount, array_fill(0, $n ** 3, 0.0));
        $active = $known;                                      // cells for the marching cubes
        $negative = $positive = 0;                             // bit c: part c has such a value
        $half = self::B * $this->step / 2;
        $box = $model->jumpBox();
        $jumps = $box !== null && $xs[self::B] >= $box[0] && $xs[0] <= $box[1] && $ys[self::B] >= $box[2] && $ys[0] <= $box[3]
            && $zs[self::B] >= $box[4] && $zs[0] <= $box[5];
        $list = $this->centres4;
        $blocks = [0, 1, 2, 3, 4, 5, 6, 7];
        for ($size = 4; ; $size >>= 1) {
            foreach ($list as $p) {
                if ($known[$p]) {
                    continue;
                }
                $known[$p] = true;
                foreach ($model->fields($xs[$nodeI[$p]], $ys[$nodeJ[$p]], $zs[$nodeK[$p]]) as $c => $v) {
                    $values[$c][$p] = $v;
                    if ($v < 0.0) {
                        $negative |= 1 << $c;
                    } else {
                        $positive |= 1 << $c;
                    }
                }
            }
            if ($size === 1) {
                break;
            }
            // the same test as in compute(), for the size of the sub-block; no test where the fields can jump
            $threshold = $jumps ? INF : 1.3 * ($half * $size / self::B) * sqrt(3) + 0.6;
            $centres = $size === 4 ? $this->centres4 : $this->centres2;
            $list = $next = [];
            foreach ($blocks as $b) {
                $p = $centres[$b];
                for ($c = 0; $c < $partCount; $c++) {
                    if (abs($values[$c][$p]) < $threshold) {
                        if ($size === 4) {
                            foreach ($this->children4[$b] as $child) {
                                $next[] = $child;
                                $list[] = $this->centres2[$child];
                            }
                        } else {
                            foreach ($this->nodes2[$b] as $q) {
                                $list[] = $q;
                            }
                            foreach ($this->cells2[$b] as $q) {
                                $active[$q] = true;
                            }
                        }
                        break;
                    }
                }
            }
            $blocks = $next;
        }
        for ($c = 0; $c < $partCount; $c++) {
            if (($negative & $positive) >> $c & 1) {
                $this->part($ox, $oy, $oz, $values[$c], $active, $result[$c]);
            }
        }
    }

    private function part(int $ox, int $oy, int $oz, array $v, array $active, array &$result): void
    {
        $n = self::B + 1;
        $gx = $this->nx * self::B + 1;
        $gy = $this->ny * self::B + 1;
        $stride = [1, $n, $n * $n];
        $corner = [];
        for ($c = 0; $c < 8; $c++) {
            $corner[] = ($c & 1) + ($c >> 1 & 1) * $n + ($c >> 2) * $n * $n;
        }
        $index = [];
        for ($k = 0; $k < self::B; $k++) {
            for ($j = 0; $j < self::B; $j++) {
                for ($i = 0; $i < self::B; $i++) {
                    $o = $i + $n * ($j + $n * $k);
                    if (!$active[$o]) {
                        continue;
                    }
                    $m = 0;
                    for ($c = 0; $c < 8; $c++) {
                        if ($v[$o + $corner[$c]] < 0.0) {
                            $m |= 1 << $c;
                        }
                    }
                    if ($m === 0 || $m === 255) {
                        continue;
                    }
                    foreach ($this->cases[$m] as $e) {
                        [$c, $axis] = $this->edges[$e];
                        $w = $o + $corner[$c];
                        $local = 3 * $w + $axis;
                        if (!isset($index[$local])) {
                            $a = $v[$w];
                            $t = $a / ($a - $v[$w + $stride[$axis]]);
                            $t = $t < 0.01 ? 0.01 : ($t > 0.99 ? 0.99 : $t);  // vertices never merge
                            $p = [$ox + $i + ($c & 1), $oy + $j + ($c >> 1 & 1), $oz + $k + ($c >> 2)];
                            $index[$local] = count($result[0]);
                            $result[0][] = 3 * ($p[0] + $gx * ($p[1] + $gy * $p[2])) + $axis;
                            $p[$axis] += $t;
                            $result[1][] = $this->x0 + $p[0] * $this->step;
                            $result[1][] = $this->y0 + $p[1] * $this->step;
                            $result[1][] = $this->z0 + $p[2] * $this->step;
                        }
                        $result[2][] = $index[$local];
                    }
                }
            }
        }
    }
}
