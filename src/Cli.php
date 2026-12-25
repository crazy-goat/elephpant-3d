<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

final class Cli
{
    private const HELP = <<<'TXT'
        elephpant.phar: generator of 3D-printable elePHPants

        Usage:
          elephpant.phar --height 60 [options]

        Options:
          -H, --height MM        height of the whole figure, including the base, 25..250 mm (default 60)
          -c, --color            3 colors: blue, white, black (default: a single color)
          -b, --base             put the elePHPant on a base
          -t, --text TEXT        text on both sides of the base; also turns on the base; "\n" starts a new line
              --base-color C     blue, white, black (default) or a filament number; only with --color
              --text-color C     same values; default white, or black on a white base
          -o, --output FILE      output file, .3mf or .stl (default: a .3mf name made from the options)
                                 STL with --color gives a separate file for each part
          -f, --force            overwrite an existing file
              --filaments LIST   filament numbers in the 3MF for blue,white,black (default 2,1,4)
              --font FILE        different TTF font for the text on the base
              --step MM          grid step on the print bed (default: depends on the height, 0.15..0.45)
              --workers N        number of processes (default: number of CPU cores)
          -h, --help             this help

        Examples:
          elephpant.phar -H 60
          elephpant.phar -H 80 --color
          elephpant.phar -H 100 -c -t "Hello PHP" -o gift.3mf
          elephpant.phar -H 100 -c -t "Hello PHP" --base-color white

        TXT;

    /** Long name => [short name, takes a value] */
    private const OPTIONS = [
        'height' => ['H', true],
        'color' => ['c', false],
        'base' => ['b', false],
        'text' => ['t', true],
        'base-color' => ['', true],
        'text-color' => ['', true],
        'output' => ['o', true],
        'force' => ['f', false],
        'filaments' => ['', true],
        'font' => ['', true],
        'step' => ['', true],
        'workers' => ['', true],
        'help' => ['h', false],
    ];
    private const COLORS = ['blue', 'white', 'black'];

    /** @param list<string> $argv */
    public static function run(array $argv, string $program): int
    {
        ini_set('memory_limit', '-1');
        try {
            if (($argv[1] ?? '') === '--worker') {
                Workers::serve(self::job(...));
                return 0;
            }
            $options = self::parse(array_slice($argv, 1));
            if (count($argv) < 2 || isset($options['help'])) {
                echo self::HELP;
                return 0;
            }
            self::generate($options, $program);
            return 0;
        } catch (UserError $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /** @return array<string,string> */
    private static function parse(array $args): array
    {
        $options = [];
        while ($args) {
            $arg = array_shift($args);
            [$flag, $value] = [...explode('=', $arg, 2), null];
            $name = null;
            foreach (self::OPTIONS as $long => [$short]) {
                if ($flag === "--$long" || ($short !== '' && $flag === "-$short")) {
                    $name = $long;
                }
            }
            if ($name === null) {
                throw new UserError("Unknown option: $arg. Use --help to see all options.");
            }
            if (self::OPTIONS[$name][1]) {
                $value ??= array_shift($args) ?? throw new UserError("Option $flag needs a value.");
            } elseif ($value !== null) {
                throw new UserError("Option $flag does not take a value.");
            }
            $options[$name] = $value ?? '1';
        }
        return $options;
    }

    private static function number(array $options, string $name, float $default, float $min, float $max): float
    {
        if (!isset($options[$name])) {
            return $default;
        }
        $value = str_replace(',', '.', $options[$name]);
        if (!is_numeric($value) || $value < $min || $value > $max) {
            throw new UserError("Option --$name must be a number from $min to $max.");
        }
        return (float) $value;
    }

    private static function generate(array $options, string $program): void
    {
        $start = microtime(true);
        $height = self::number($options, 'height', 60, 25, 250);
        $color = isset($options['color']);
        $text = isset($options['text']) ? trim(str_replace('\n', "\n", $options['text'])) : '';
        if (!preg_match('//u', $text)) {
            throw new UserError('The text must be valid UTF-8.');
        }
        $base = isset($options['base']) || isset($options['text']);
        $scale = $height / (Model::HEIGHT + ($base ? Model::BASE_HEIGHT : 0));
        $step = self::number($options, 'step', max(0.15, min(0.45, 0.3 * sqrt($scale))), 0.05, 3);
        $workers = (int) self::number($options, 'workers', self::cpuCount(), 1, 256);
        $filaments = explode(',', $options['filaments'] ?? '2,1,4');
        if (count($filaments) !== 3 || array_filter($filaments, static fn (string $f): bool => !ctype_digit($f) || $f < 1 || $f > 64)) {
            throw new UserError('Option --filaments needs three numbers, for example 2,1,4.');
        }
        $filaments = array_map(intval(...), $filaments);
        $baseFilaments = self::baseFilaments($options, $color, $base, $text !== '', $filaments);

        $output = $options['output']
            ?? 'elephpant-' . $height . 'mm' . ($color ? '-color' : '') . ($base ? '-base' : '') . '.3mf';
        $type = strtolower(pathinfo($output, PATHINFO_EXTENSION));
        if ($type !== '3mf' && $type !== 'stl') {
            throw new UserError('The output file must have the extension .3mf or .stl.');
        }
        $names = $color
            ? [...self::COLORS, ...($base ? ['base'] : []), ...($text !== '' ? ['text'] : [])]
            : ['elephpant'];
        $files = $type === 'stl' && $color
            ? array_map(static fn (string $name): string => substr($output, 0, -4) . "-$name.stl", $names)
            : [$output];
        foreach ($files as $file) {
            if (file_exists($file) && !isset($options['force'])) {
                throw new UserError("The file $file already exists. Use a different name (-o) or --force.");
            }
            if (!is_dir(dirname($file))) {
                throw new UserError('The directory does not exist: ' . dirname($file));
            }
        }

        $glyphs = null;
        if ($text !== '') {
            $font = $options['font'] ?? __DIR__ . '/../assets/DejaVuSans-Bold.ttf';
            $data = @file_get_contents($font) ?: throw new UserError("Cannot read the font: $font");
            ['glyphs' => $glyphs, 'em' => $em] = (new Font($data))->layout($text, Model::TEXT_WIDTH, Model::TEXT_HEIGHT);
            $capHeight = 0.73 * $em * $scale;                  // height of a capital letter on the print bed
            if ($capHeight < 3.0) {
                fprintf(STDERR, 'Warning: the capital letters are only %.1f mm high. The printer may not reproduce them. '
                    . "Use a shorter text or a larger height.\n", $capHeight);
            }
        }

        $params = ['color' => $color, 'base' => $base, 'glyphs' => $glyphs, 'scale' => $scale, 'step' => $step / $scale];
        $meshes = array_map(static fn (string $name): \CrazyGoat\Elephpant3d\Mesh => new Mesh($name), $names);
        $pool = Workers::start($workers, $program);
        foreach (self::compute($params, $pool) as $data) {
            foreach (self::unpackMeshes($data) as $i => $piece) {
                $meshes[$i]->add(...$piece);
            }
        }
        self::place($meshes, $height);

        if ($type === 'stl') {
            foreach ($meshes as $i => $mesh) {
                Writer::stl($mesh, $files[$i]);
            }
        } else {
            Writer::threeMf($meshes, $color ? [...$filaments, ...$baseFilaments] : [1], 'elePHPant', $output, $pool);
        }
        $pool?->close();
        self::summary($meshes, $files, microtime(true) - $start);
    }

    /**
     * @param list<int> $filaments filaments: blue, white, black
     * @return array{int,int} filament of the base and filament of the text
     */
    private static function baseFilaments(array $options, bool $color, bool $base, bool $text, array $filaments): array
    {
        foreach (['base-color' => $base, 'text-color' => $text] as $name => $present) {
            if (isset($options[$name]) && !$color) {
                throw new UserError("Option --$name works only with --color.");
            }
            if (isset($options[$name]) && !$present) {
                throw new UserError("Option --$name needs " . ($name === 'text-color' ? '--text.' : '--base or --text.'));
            }
        }
        $number = static function (string $name, string $value) use ($filaments): int {
            $i = array_search(strtolower($value), self::COLORS, true);
            if ($i === false && (!ctype_digit($value) || $value < 1 || $value > 64)) {
                throw new UserError("Option --$name: use blue, white, black or a filament number.");
            }
            return $i === false ? (int) $value : $filaments[$i];
        };
        $baseFilament = $number('base-color', $options['base-color'] ?? 'black');
        $textFilament = $number('text-color', $options['text-color'] ?? ($baseFilament === $filaments[1] ? 'black' : 'white'));
        if ($text && $baseFilament === $textFilament) {
            fwrite(STDERR, "Warning: the base and the text use the same filament. The text will not be visible.\n");
        }
        return [$baseFilament, $textFilament];
    }

    /** Sets the exact height, puts the bottom at z = 0 and the centre at x = y = 0. */
    private static function place(array $meshes, float $height): void
    {
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach ($meshes as $mesh) {
            $mesh->removeCrumbs(50);
            [$low, $high] = $mesh->bounds();
            $min = array_map(min(...), $min, $low);
            $max = array_map(max(...), $max, $high);
        }
        foreach ($meshes as $mesh) {
            $mesh->transform($height / ($max[2] - $min[2]), -($min[0] + $max[0]) / 2, -($min[1] + $max[1]) / 2, -$min[2]);
        }
    }

    private static function summary(array $meshes, array $files, float $time): void
    {
        $bounds = array_map(static fn ($mesh) => $mesh->bounds(), $meshes);
        $size = [];
        foreach ([0, 1, 2] as $k) {
            $size[] = max(array_map(static fn (array $b) => $b[1][$k], $bounds)) - min(array_map(static fn (array $b) => $b[0][$k], $bounds));
        }
        $triangles = array_sum(array_map(static fn ($mesh): int => intdiv(count($mesh->triangles), 3), $meshes));
        $volume = array_sum(array_map(static fn ($mesh) => $mesh->volume(), $meshes)) / 1000;
        printf("Size: %.1f × %.1f × %.1f mm (length × width × height)\n", ...$size);
        printf("Volume: %.1f cm³, triangles: %d, time: %.1f s\n", $volume, $triangles, $time);
        if (max($size) > 256) {
            echo "Warning: the model does not fit on a 256 × 256 × 256 mm printer.\n";
        }
        foreach ($files as $file) {
            printf("Saved: %s (%.1f MB)\n", $file, filesize($file) / 1e6);
        }
    }

    private static function cpuCount(): int
    {
        if (is_readable('/proc/cpuinfo')) {
            return max(1, substr_count((string) file_get_contents('/proc/cpuinfo'), "processor\t"));
        }
        $count = getenv('NUMBER_OF_PROCESSORS');
        if (!$count && function_exists('shell_exec')) {
            $count = @shell_exec('sysctl -n hw.ncpu 2>/dev/null');
        }
        return max(1, (int) $count ?: 4);
    }

    // ---------- processes ----------

    /** @return iterable<string> packed meshes from each process */
    private static function compute(array $params, ?Workers $pool): iterable
    {
        if ($pool === null) {
            yield self::task($params, 0, 1);
            return;
        }
        $jobs = [];
        for ($i = 0; $i < $pool->count(); $i++) {
            $jobs[] = 'M' . json_encode([...$params, 'number' => $i, 'total' => $pool->count()], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        yield from $pool->run($jobs);                          // fixed order: the same result every time
    }

    /** A job in a worker process: 'M' computes meshes; the other jobs make a part of the 3MF file. */
    private static function job(string $job): string
    {
        if ($job[0] !== 'M') {
            return Writer::chunk($job);
        }
        $params = json_decode(substr($job, 1), true, 32, JSON_THROW_ON_ERROR);
        return self::task($params, $params['number'], $params['total']);
    }

    private static function task(array $params, int $number, int $total): string
    {
        $model = new Model($params['color'], $params['base'], $params['glyphs'], (float) $params['scale']);
        $out = '';
        foreach ((new Mesher($model, (float) $params['step']))->compute($number, $total) as [$keys, $coords, $corners]) {
            $out .= pack('VV', count($keys), count($corners))
                . self::packList('P', $keys) . self::packList('e', $coords) . self::packList('V', $corners);
        }
        return $out;
    }

    private static function packList(string $format, array $values): string
    {
        $out = '';
        foreach (array_chunk($values, 10000) as $chunk) {
            $out .= pack("$format*", ...$chunk);
        }
        return $out;
    }

    private static function unpackMeshes(string $data): iterable
    {
        $offset = 0;
        while ($offset < strlen($data)) {
            ['keys' => $keys, 'corners' => $corners] = unpack('Vkeys/Vcorners', $data, $offset);
            $offset += 8;
            $piece = [];
            foreach ([['P', $keys, 8], ['e', 3 * $keys, 8], ['V', $corners, 4]] as [$format, $count, $bytes]) {
                $piece[] = $count ? array_values(unpack("$format$count", $data, $offset)) : [];
                $offset += $count * $bytes;
            }
            yield $piece;
        }
    }
}
