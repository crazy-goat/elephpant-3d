<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

final class Writer
{
    public static function stl(Mesh $mesh, string $file): void
    {
        $f = self::open($file);
        self::write($f, str_pad('elephpant.phar: ' . $mesh->name, 80, "\0") . pack('V', intdiv(count($mesh->triangles), 3)));
        $buf = '';
        for ($i = 0, $n = count($mesh->triangles); $i < $n; $i += 3) {
            $w = [];
            foreach ([0, 1, 2] as $k) {
                $o = 3 * $mesh->triangles[$i + $k];
                array_push($w, $mesh->vertices[$o], $mesh->vertices[$o + 1], $mesh->vertices[$o + 2]);
            }
            $u = [$w[3] - $w[0], $w[4] - $w[1], $w[5] - $w[2]];
            $v = [$w[6] - $w[0], $w[7] - $w[1], $w[8] - $w[2]];
            $q = [$u[1] * $v[2] - $u[2] * $v[1], $u[2] * $v[0] - $u[0] * $v[2], $u[0] * $v[1] - $u[1] * $v[0]];
            $l = sqrt($q[0] ** 2 + $q[1] ** 2 + $q[2] ** 2) ?: 1.0;
            $buf .= pack('g12v', $q[0] / $l, $q[1] / $l, $q[2] / $l, ...[...$w, 0]);
            if (strlen($buf) > 1 << 20) {
                self::write($f, $buf);
                $buf = '';
            }
        }
        self::write($f, $buf);
        fclose($f);
    }

    /**
     * 3MF in the layout that ElegooSlicer, OrcaSlicer and Bambu Studio read.
     *
     * @param list<Mesh> $parts
     * @param list<int> $filaments filament number for each part
     */
    public static function threeMf(array $parts, array $filaments, string $name, string $file, ?Workers $workers = null): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $rel = static fn (string $target): string => $xml
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Target="' . $target
            . '" Id="rel-1" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/></Relationships>';
        $model = '<model unit="millimeter" xml:lang="en-US" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02"'
            . ' xmlns:p="http://schemas.microsoft.com/3dmanufacturing/production/2015/06"';
        $objectId = count($parts) + 1;
        $components = $settings = '';
        // the large model file: text and lists of numbers by turns
        $pieces = [$xml . $model . '><resources>'];
        foreach ($parts as $i => $mesh) {
            $id = $i + 1;
            $components .= "<component p:path=\"/3D/Objects/object_1.model\" objectid=\"$id\" transform=\"1 0 0 0 1 0 0 0 1 0 0 0\"/>";
            $settings .= "<part id=\"$id\" subtype=\"normal_part\"><metadata key=\"name\" value=\"{$mesh->name}\"/>"
                . "<metadata key=\"extruder\" value=\"{$filaments[$i]}\"/></part>";
            array_push(
                $pieces,
                "<object id=\"$id\" type=\"model\"><mesh><vertices>",
                ['V', $mesh->vertices],
                '</vertices><triangles>',
                ['T', $mesh->triangles],
                '</triangles></mesh></object>'
            );
        }
        $pieces[] = '</resources><build/></model>';
        $parallel = $workers !== null && function_exists('deflate_init');
        $objects = $parallel ? self::deflateInParallel($pieces, $workers)
            : implode('', array_map(static fn ($piece): string => is_array($piece) ? self::numbers($piece[0], $piece[1], 0) : $piece, $pieces));
        unset($pieces);
        self::zip($file, [
            '[Content_Types].xml' => $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/>'
                . '<Default Extension="config" ContentType="text/xml"/></Types>',
            '_rels/.rels' => $rel('/3D/3dmodel.model'),
            '3D/_rels/3dmodel.model.rels' => $rel('/3D/Objects/object_1.model'),
            '3D/Objects/object_1.model' => $objects,
            '3D/3dmodel.model' => $xml . $model . ' requiredextensions="p">'
                . '<metadata name="Application">ElegooSlicer-1.5.3.5</metadata><metadata name="OrcaSlicer">2.4.2</metadata>'
                . '<metadata name="BambuStudio:3mfVersion">1</metadata>'
                . "<resources><object id=\"$objectId\" type=\"model\"><components>$components</components></object></resources>"
                . "<build><item objectid=\"$objectId\" transform=\"1 0 0 0 1 0 0 0 1 128 128 0\" printable=\"1\"/></build></model>",
            'Metadata/model_settings.config' => $xml . "<config><object id=\"$objectId\"><metadata key=\"name\" value=\"$name\"/>"
                . "<metadata key=\"extruder\" value=\"{$filaments[0]}\"/>$settings</object></config>",
        ]);
    }

    /**
     * XML of vertices ('V': x, y, z) or triangles ('T': three vertex numbers); $values starts at key $first.
     *
     * @param array<int,int|float> $values
     */
    private static function numbers(string $kind, array $values, int $first): string
    {
        $xml = [];
        if ($kind === 'V') {
            for ($k = $first, $n = $first + count($values); $k < $n; $k += 3) {
                $xml[] = sprintf('<vertex x="%.4F" y="%.4F" z="%.4F"/>', $values[$k], $values[$k + 1], $values[$k + 2]);
            }
        } else {
            for ($k = $first, $n = $first + count($values); $k < $n; $k += 3) {
                $xml[] = "<triangle v1=\"{$values[$k]}\" v2=\"{$values[$k + 1]}\" v3=\"{$values[$k + 2]}\"/>";
            }
        }
        return implode('', $xml);
    }

    /**
     * The worker processes make the XML and compress it in chunks. Each chunk ends on a byte boundary (full flush),
     * so the chunks put together are one deflate stream.
     *
     * @param list<string|array{string,list<int|float>}> $pieces
     * @return array{string,int,int} deflate stream, CRC-32 and length of the XML
     */
    private static function deflateInParallel(array $pieces, Workers $workers): array
    {
        $total = 0;
        foreach ($pieces as $piece) {
            $total += is_array($piece) ? count($piece[1]) : 0;
        }
        $size = 3 * max(4000, (int) ceil($total / 3 / (2 * $workers->count())));   // numbers in one job: two jobs for each process
        $jobs = $order = [];
        foreach ($pieces as $piece) {
            if (!is_array($piece)) {
                $order[] = self::chunk('X' . $piece);
                continue;
            }
            for ($k = 0, $n = count($piece[1]); $k < $n; $k += $size) {
                $job = $piece[0];
                foreach (array_chunk(array_slice($piece[1], $k, $size), 9000) as $values) {
                    $job .= pack($piece[0] === 'V' ? 'e*' : 'V*', ...$values);
                }
                $order[] = count($jobs);
                $jobs[] = $job;
            }
        }
        unset($job);
        $results = $workers->run($jobs);
        [$packed, $crc, $length] = ['', 0, 0];
        foreach ($order as $chunk) {
            $chunk = is_int($chunk) ? $results[$chunk] : $chunk;
            ['crc' => $c, 'length' => $l] = unpack('Vcrc/Plength', $chunk);
            $packed .= substr($chunk, 12);
            $crc = self::crcCombine($crc, $c, $l);
            $length += $l;
        }
        return [$packed . "\x03\x00", $crc, $length];           // an empty last block ends the stream
    }

    /**
     * Job of a worker process: 'V' or 'T' and packed numbers, or 'X' and text.
     *
     * @return string CRC-32 and length of the XML, then the deflated XML
     */
    public static function chunk(string $job): string
    {
        $xml = $job[0] === 'X' ? substr($job, 1) : self::numbers($job[0], unpack($job[0] === 'V' ? 'e*' : 'V*', $job, 1), 1);
        return pack('VP', crc32($xml), strlen($xml)) . deflate_add(deflate_init(ZLIB_ENCODING_RAW, ['level' => 4]), $xml, ZLIB_FULL_FLUSH);
    }

    /** CRC-32 of two strings put together, from their CRC-32 values and the length of the second one (as crc32_combine() of zlib). */
    public static function crcCombine(int $crc1, int $crc2, int $length2): int
    {
        if ($length2 <= 0) {
            return $crc1;
        }
        $times = static function (array $matrix, int $vector): int {
            $sum = 0;
            for ($i = 0; $vector; $vector >>= 1, $i++) {
                if ($vector & 1) {
                    $sum ^= $matrix[$i];
                }
            }
            return $sum;
        };
        $square = static fn (array $matrix): array => array_map(static fn (int $row): int => $times($matrix, $row), $matrix);
        $odd = [0xedb88320];                                   // operator for one zero bit
        for ($n = 1; $n < 32; $n++) {
            $odd[] = 1 << ($n - 1);
        }
        $matrix = $square($square($odd));                      // four zero bits
        do {
            $matrix = $square($matrix);                        // 1, 2, 4, ... zero bytes
            if ($length2 & 1) {
                $crc1 = $times($matrix, $crc1);
            }
            $length2 >>= 1;
        } while ($length2);
        return $crc1 ^ $crc2;
    }

    /** Simple ZIP writer: no zip extension; compresses if zlib is available. */
    private static function zip(string $file, array $entries): void
    {
        $f = self::open($file);
        $directory = '';
        $position = 0;
        foreach ($entries as $name => $data) {
            if (is_array($data)) {
                [$method, $packed, $crc, $size] = [8, ...$data];   // deflated before
            } elseif (function_exists('gzencode')) {
                // gzip is a 10-byte header, the deflate stream, the CRC-32 and the length: zlib computes the CRC much faster
                // than crc32(). Level 4 is 2.7 times faster than level 6, and the file is 4% larger.
                $gz = gzencode($data, 4);
                [$method, $packed, $crc, $size] = [8, substr($gz, 10, -8), unpack('V', $gz, strlen($gz) - 8)[1], strlen($data)];
                unset($gz);
            } else {
                [$method, $packed, $crc, $size] = [0, $data, crc32($data), strlen($data)];
            }
            // fixed date (2026-01-01), so the same model gives the same file
            $header = pack('vvvvvVVVvv', 20, 0, $method, 0, 46 << 9 | 1 << 5 | 1, $crc, strlen($packed), $size, strlen($name), 0);
            self::write($f, "PK\x03\x04" . $header . $name . $packed);
            $directory .= "PK\x01\x02" . pack('v', 20) . $header . pack('vvvVV', 0, 0, 0, 0, $position) . $name;
            $position += 30 + strlen($name) + strlen($packed);
        }
        $n = count($entries);
        self::write($f, $directory . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($directory), $position, 0));
        fclose($f);
    }

    /** @return resource */
    private static function open(string $file)
    {
        return @fopen($file, 'wb') ?: throw new UserError("Cannot write the file: $file");
    }

    private static function write($f, string $mesh): void
    {
        if (@fwrite($f, $mesh) !== strlen($mesh)) {
            throw new UserError('The write failed. Check the free disk space.');
        }
    }
}
