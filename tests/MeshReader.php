<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d\Tests;

/** Reads the files that the program writes. It does not use the code of the program. */
final class MeshReader
{
    /** @return array<string,string> the entries of a ZIP file */
    public static function unzip(string $file): array
    {
        $zip = (string) file_get_contents($file);
        $end = unpack('vcount/Vsize/Voffset', $zip, (int) strrpos($zip, "PK\x05\x06") + 10);
        $entries = [];
        for ($i = 0, $p = $end['offset']; $i < $end['count']; $i++) {
            $e = unpack('vmethod/Vdatetime/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Vposition', $zip, $p + 10);
            $name = substr($zip, $p + 46, $e['name']);
            $local = unpack('vname/vextra', $zip, $e['position'] + 26);
            $data = substr($zip, $e['position'] + 30 + $local['name'] + $local['extra'], $e['packed']);
            $data = $e['method'] === 8 ? (string) gzinflate($data) : $data;
            if (strlen($data) !== $e['size'] || crc32($data) !== $e['crc']) {
                throw new \RuntimeException("Wrong length or CRC-32 of $name");
            }
            $entries[$name] = $data;
            $p += 46 + $e['name'] + $e['extra'] + $e['comment'];
        }
        return $entries;
    }

    /** @return array<string,array{vertices:list<array{float,float,float}>,triangles:list<array{int,int,int}>,filament:int}> name of a part => mesh */
    public static function threeMf(string $file): array
    {
        $entries = self::unzip($file);
        preg_match_all(
            '~<part id="(\d+)"[^>]*><metadata key="name" value="([^"]*)"/><metadata key="extruder" value="(\d+)"/>~',
            $entries['Metadata/model_settings.config'],
            $parts,
            PREG_SET_ORDER,
        );
        $objects = new \SimpleXMLElement($entries['3D/Objects/object_1.model']);
        $meshes = [];
        foreach ($parts as $i => [, $id, $name, $filament]) {
            $object = $objects->resources->object[$i];
            if ((string) $object['id'] !== $id) {
                throw new \RuntimeException("The object $id is not at its place");
            }
            $mesh = ['vertices' => [], 'triangles' => [], 'filament' => (int) $filament];
            foreach ($object->mesh->vertices->vertex as $v) {
                $mesh['vertices'][] = [(float) $v['x'], (float) $v['y'], (float) $v['z']];
            }
            foreach ($object->mesh->triangles->triangle as $t) {
                $mesh['triangles'][] = [(int) $t['v1'], (int) $t['v2'], (int) $t['v3']];
            }
            $meshes[$name] = $mesh;
        }
        return $meshes;
    }

    /**
     * Number of triangles of each part and a checksum that does not depend on the order of the triangles
     * (the order depends on the number of processes).
     *
     * @return array<string,array{int,int}>
     */
    public static function fingerprint(string $file): array
    {
        $result = [];
        foreach (self::threeMf($file) as $name => ['vertices' => $vertices, 'triangles' => $triangles]) {
            $points = array_map(static fn (array $v): string => implode(' ', $v), $vertices);
            $sum = 0;
            foreach ($triangles as [$a, $b, $c]) {
                $corners = [$points[$a], $points[$b], $points[$c]];
                sort($corners);
                $sum = $sum + crc32(implode(',', $corners)) & 0xffffffffffff;
            }
            $result[$name] = [count($triangles), $sum];
        }
        return $result;
    }

    /**
     * Number of edges that do not have exactly one neighbour in the opposite direction. Zero: the mesh is closed
     * and all triangles point outwards or all point inwards.
     *
     * @param list<array{int,int,int}> $triangles
     */
    public static function openEdges(array $triangles): int
    {
        $edges = [];
        foreach ($triangles as [$a, $b, $c]) {
            foreach ([[$a, $b], [$b, $c], [$c, $a]] as [$p, $q]) {
                $key = $p < $q ? $p << 32 | $q : $q << 32 | $p;
                $edges[$key] = ($edges[$key] ?? 0) + ($p < $q ? 1 : 1 << 16);
            }
        }
        return count(array_filter($edges, static fn (int $n): bool => ($n & 0xffff) !== $n >> 16));
    }

    /**
     * @param list<array{float,float,float}> $v
     * @param list<array{int,int,int}> $triangles
     */
    public static function volume(array $v, array $triangles): float
    {
        $sum = 0.0;
        foreach ($triangles as [$a, $b, $c]) {
            [$a, $b, $c] = [$v[$a], $v[$b], $v[$c]];
            $sum += $a[0] * ($b[1] * $c[2] - $b[2] * $c[1]) + $a[1] * ($b[2] * $c[0] - $b[0] * $c[2])
                + $a[2] * ($b[0] * $c[1] - $b[1] * $c[0]);
        }
        return $sum / 6;
    }
}
