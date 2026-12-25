<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

/** Triangle mesh of one part. */
final class Mesh
{
    /** @var list<float> x, y, z of consecutive vertices */
    public array $vertices = [];
    /** @var list<int> three vertex numbers per triangle */
    public array $triangles = [];
    /** @var array<int,int> */
    private array $index = [];

    public function __construct(public readonly string $name)
    {
    }

    /** Adds a piece; the grid edge key identifies vertices that neighbouring blocks share. */
    public function add(array $keys, array $coords, array $corners): void
    {
        $num = [];
        foreach ($keys as $i => $k) {
            if (!isset($this->index[$k])) {
                $this->index[$k] = count($this->index);
                $this->vertices[] = $coords[3 * $i];
                $this->vertices[] = $coords[3 * $i + 1];
                $this->vertices[] = $coords[3 * $i + 2];
            }
            $num[] = $this->index[$k];
        }
        foreach ($corners as $i) {
            $this->triangles[] = $num[$i];
        }
    }

    /** Removes crumbs: separate pieces with fewer than $min triangles. */
    public function removeCrumbs(int $min): void
    {
        $this->index = [];
        // union-find with path halving, written out: a closure call per vertex costs too much here
        $parent = range(0, max(0, intdiv(count($this->vertices), 3) - 1));
        $triangles = $this->triangles;
        $n = count($triangles);
        for ($i = 0; $i < $n; $i += 3) {
            $a = $triangles[$i];
            while (($p = $parent[$a]) !== $a) {
                $a = $parent[$a] = $parent[$p];
            }
            $b = $triangles[$i + 1];
            while (($p = $parent[$b]) !== $b) {
                $b = $parent[$b] = $parent[$p];
            }
            $parent[$b] = $a;
            $b = $triangles[$i + 2];
            while (($p = $parent[$b]) !== $b) {
                $b = $parent[$b] = $parent[$p];
            }
            $parent[$b] = $a;
        }
        $count = [];
        for ($i = 0; $i < $n; $i += 3) {
            $a = $triangles[$i];
            while (($p = $parent[$a]) !== $a) {
                $a = $parent[$a] = $parent[$p];
            }
            $count[$a] = ($count[$a] ?? 0) + 1;
        }
        if (!$count || min($count) >= $min) {
            return;
        }
        $renumbered = $vertices = $triangles = [];
        for ($i = 0; $i < $n; $i++) {
            $w = $this->triangles[$i];
            $a = $w;
            while (($p = $parent[$a]) !== $a) {
                $a = $parent[$a] = $parent[$p];
            }
            if ($count[$a] < $min) {
                continue;
            }
            if (!isset($renumbered[$w])) {
                $renumbered[$w] = count($renumbered);
                array_push($vertices, $this->vertices[3 * $w], $this->vertices[3 * $w + 1], $this->vertices[3 * $w + 2]);
            }
            $triangles[] = $renumbered[$w];
        }
        $this->vertices = $vertices;
        $this->triangles = $triangles;
    }

    /** @return array{list<float>,list<float>} smallest and largest x, y, z */
    public function bounds(): array
    {
        $a = [INF, INF, INF];
        $b = [-INF, -INF, -INF];
        foreach ($this->vertices as $i => $v) {
            $k = $i % 3;
            if ($v < $a[$k]) {
                $a[$k] = $v;
            }
            if ($v > $b[$k]) {
                $b[$k] = $v;
            }
        }
        return [$a, $b];
    }

    public function transform(float $scale, float $dx, float $dy, float $dz): void
    {
        $offset = [$dx, $dy, $dz];
        foreach ($this->vertices as $i => $v) {
            $this->vertices[$i] = ($v + $offset[$i % 3]) * $scale;
        }
    }

    /** Volume in mm³. */
    public function volume(): float
    {
        $sum = 0.0;
        $vertices = $this->vertices;
        for ($i = 0, $n = count($this->triangles); $i < $n; $i += 3) {
            $a = 3 * $this->triangles[$i];
            $b = 3 * $this->triangles[$i + 1];
            $c = 3 * $this->triangles[$i + 2];
            $sum += $vertices[$a] * ($vertices[$b + 1] * $vertices[$c + 2] - $vertices[$b + 2] * $vertices[$c + 1])
                + $vertices[$a + 1] * ($vertices[$b + 2] * $vertices[$c] - $vertices[$b] * $vertices[$c + 2])
                + $vertices[$a + 2] * ($vertices[$b] * $vertices[$c + 1] - $vertices[$b + 1] * $vertices[$c]);
        }
        return $sum / 6;
    }
}
