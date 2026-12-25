<?php

declare(strict_types=1);

namespace CrazyGoat\Elephpant3d;

use function count;
use function strlen;

/**
 * Worker processes that stay alive: they compute the meshes first and write parts of the 3MF file later.
 * A job and a result are a string with an 8-byte length in front of it.
 */
final class Workers
{
    /** @var list<resource> */
    private array $processes = [];
    /** @var list<resource> */
    private array $in = [];
    /** @var list<resource> */
    private array $out = [];

    public static function start(int $count, string $program): ?self
    {
        // stream_select() does not work with the pipes of a process on Windows
        if ($count < 2 || !function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
            return null;
        }
        $workers = new self();
        $command = self::command($program);
        for ($i = 0; $i < $count; $i++) {
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $io);
            if (!$process) {
                throw new UserError('Cannot start a PHP process. Try --workers 1.');
            }
            stream_set_blocking($io[1], false);
            [$workers->processes[], $workers->in[], $workers->out[]] = [$process, $io[0], $io[1]];
        }
        return $workers;
    }

    /** @return list<string> */
    private static function command(string $program): array
    {
        if (function_exists('micro_get_self_filename')) {
            // The program is one executable file with PHP inside. bin/build-linux.sh puts the PHP settings into it.
            return [micro_get_self_filename(), '--worker'];
        }
        // The JIT compiler gives wrong meshes on x86-64 (seen with PHP 8.5.4 and 8.6). The results on ARM are correct.
        $jit = in_array(php_uname('m'), ['arm64', 'aarch64'], true) ? 'function' : 'disable';
        return [
            PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', "opcache.jit=$jit",
            '-d', 'opcache.jit_buffer_size=64M',
            '-d', 'xdebug.mode=off',                           // Xdebug makes the program slow and turns the JIT off
            '-d', 'opcache.file_update_protection=0',          // or a phar built less than 2 s ago runs without opcache and JIT
            '-d', 'display_errors=stderr', $program, '--worker',
        ];
    }

    public function count(): int
    {
        return count($this->processes);
    }

    /**
     * Gives each job to the next free process.
     *
     * @param list<string> $jobs
     * @return list<string> the results, in the order of the jobs
     */
    public function run(array $jobs): array
    {
        $results = $busy = $buffers = [];
        $idle = array_keys($this->in);
        $next = 0;
        while ($next < count($jobs) || $busy) {
            while ($idle && $next < count($jobs)) {
                $w = array_pop($idle);
                self::write($this->in[$w], pack('P', strlen($jobs[$next])) . $jobs[$next]);   // an idle process reads at once
                [$busy[$w], $buffers[$w]] = [$next++, ''];
            }
            $ready = array_intersect_key($this->out, $busy);
            $none = null;
            stream_select($ready, $none, $none, null);
            foreach ($ready as $w => $pipe) {
                $buffers[$w] .= stream_get_contents($pipe);
                if (strlen($buffers[$w]) >= 8 && strlen($buffers[$w]) - 8 === unpack('P', $buffers[$w])[1]) {
                    $results[$busy[$w]] = substr($buffers[$w], 8);
                    unset($busy[$w], $buffers[$w]);
                    $idle[] = $w;
                } elseif (feof($pipe)) {
                    throw new UserError("Process $w did not finish correctly.");
                }
            }
        }
        ksort($results);
        return $results;
    }

    public function close(): void
    {
        foreach ($this->processes as $w => $process) {
            fclose($this->in[$w]);                             // end of input: the process stops
            fclose($this->out[$w]);
            proc_close($process);
        }
        $this->processes = $this->in = $this->out = [];
    }

    /** The loop of a worker process. $handler makes the result of a job. */
    public static function serve(callable $handler): void
    {
        while (($head = self::read(STDIN, 8)) !== null) {
            $job = self::read(STDIN, unpack('P', $head)[1]) ?? exit(1);
            $result = $handler($job);
            unset($job);
            self::write(STDOUT, pack('P', strlen($result)) . $result);
        }
    }

    /** @param resource $stream */
    private static function read($stream, int $length): ?string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($stream, $length - strlen($data));
            if ($part === false || $part === '') {
                return null;
            }
            $data .= $part;
        }
        return $data;
    }

    /** @param resource $stream */
    private static function write($stream, string $data): void
    {
        for ($i = 0, $length = strlen($data); $i < $length; $i += $written) {
            $written = fwrite($stream, substr($data, $i, 1 << 16));
            if (!$written) {
                throw new UserError('A PHP process stopped too early.');
            }
        }
    }
}
