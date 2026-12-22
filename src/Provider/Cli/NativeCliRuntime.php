<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface;
use CarmeloSantana\PHPAgents\Exception\ProviderException;
use CarmeloSantana\PHPAgents\Provider\RequestLimits;

/** Synchronous POSIX runner. One-shot calls run in a temporary directory. Live turns use a host workspace. */
final readonly class NativeCliRuntime implements CliRuntimeInterface
{
    /** @param array<string, string> $env Explicit per-profile overrides */
    public function __construct(
        private array $env = [],
        private float $timeout = 600,
        private int $maxBytes = RequestLimits::DEFAULT_MAX_RESPONSE_BYTES,
    ) {}

    public function isAvailable(string $binary): bool
    {
        return function_exists('proc_open') && $this->resolve($binary) !== null;
    }

    private function resolve(string $binary): ?string
    {
        $paths = str_contains($binary, '/') ? [''] : explode(PATH_SEPARATOR, $this->env['PATH'] ?? (string) getenv('PATH'));
        foreach ($paths as $dir) {
            $path = $dir === '' ? $binary : $dir . '/' . $binary;
            if (is_file($path) && is_executable($path)) {
                return str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
            }
        }

        return null;
    }

    public function run(CliProcessRequest $request): CliProcessResult
    {
        $stdout = '';
        foreach ($this->stream($request) as $chunk) {
            $stdout .= $chunk->content;
            if ($chunk->isLast) {
                return new CliProcessResult($chunk->exitCode, $stdout, $chunk->error ?? '');
            }
        }

        throw new \RuntimeException('Missing CLI exit status.');
    }

    public function stream(CliProcessRequest $request): iterable
    {
        $binary = $this->resolve($request->binary) ?? throw new \RuntimeException('CLI executable unavailable.');
        $dir = sys_get_temp_dir() . '/php-agents-' . bin2hex(random_bytes(12));
        if (!mkdir($dir, 0700)) {
            throw new \RuntimeException('Cannot create CLI directory.');
        }

        try {
            foreach ($request->files as $name => $content) {
                if (file_put_contents("$dir/$name", $content) !== strlen($content)) {
                    throw new \RuntimeException('Cannot write CLI request file.');
                }
            }
            $input = tmpfile();
            if (!$input || fwrite($input, $request->stdin) !== strlen($request->stdin) || !rewind($input)) {
                throw new \RuntimeException('Cannot prepare CLI input.');
            }
            yield from $this->pump($request, $binary, $dir, $input);
        } finally {
            if (isset($input) && is_resource($input)) {
                fclose($input);
            }
            $this->removeDirectory($dir);
        }
    }

    /**
     * @internal
     * @return iterable<string|null> A JSON line or an idle tick.
     */
    public function exchange(CliProcessRequest $request, string $workspace, CliChannel $channel): iterable
    {
        $binary = $this->resolve($request->binary) ?? throw new \RuntimeException('CLI executable unavailable.');
        $line = '';
        foreach ($this->pump($request, $binary, $workspace, ['pipe', 'r'], $channel) as $chunk) {
            if ($chunk->isLast) {
                if ($line !== '' || $chunk->exitCode !== 0) {
                    throw new \RuntimeException('CLI disconnected unexpectedly.');
                }
                return;
            }
            if ($chunk->content === '') {
                yield null;
                continue;
            }
            $parts = explode("\n", $chunk->content);
            $tail = array_pop($parts);
            foreach ($parts as $part) {
                yield $line . $part;
                $line = '';
            }
            $line .= $tail;
        }
    }

    /**
     * @param resource|list<string> $input
     * @return iterable<CliProcessChunk>
     */
    private function pump(CliProcessRequest $request, string $binary, string $dir, mixed $input, ?CliChannel $channel = null): iterable
    {
        try {
            $env = array_intersect_key(getenv(), array_flip([
                'HOME', 'USER', 'LOGNAME', 'PATH', 'LANG', 'LC_ALL', 'TMPDIR', 'XDG_CONFIG_HOME',
                'XDG_DATA_HOME', 'XDG_RUNTIME_DIR', 'CLAUDE_CONFIG_DIR', 'CODEX_HOME', 'MUSE_HOME',
                'DBUS_SESSION_BUS_ADDRESS', 'SSL_CERT_FILE', 'SSL_CERT_DIR',
            ]));
            $process = proc_open([$binary, ...$request->resolvedArguments($dir)],
                [$input, ['pipe', 'w'], ['pipe', 'w']], $pipes, $dir, $request->env + $this->env + $env);
            if (!$process) {
                throw new \RuntimeException('Cannot start CLI.');
            }

            $stderr = '';
            $bytes = 0;
            $deadline = hrtime(true) + 1e9 * ($request->timeout ?? $this->timeout);
            foreach ($pipes as $pipe) {
                stream_set_blocking($pipe, false);
            }
            $outputs = [$pipes[1], $pipes[2]];
            $tickAt = hrtime(true) + 250_000_000;
            do {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('CLI timed out.');
                }
                $read = array_filter($outputs, static fn ($pipe) => !feof($pipe));
                $write = $channel?->pending() ? [$pipes[0]] : [];
                $except = null;
                if (!$read && !$write) {
                    usleep(10000);
                } elseif (stream_select($read, $write, $except, 0, 100000) === false) {
                    throw new \RuntimeException('CLI pipe selection failed.');
                }
                if ($write) {
                    $channel?->flush($pipes[0]);
                }
                if ($channel && hrtime(true) >= $tickAt) {
                    yield new CliProcessChunk();
                    $tickAt = hrtime(true) + 250_000_000;
                }
                foreach ($read as $pipe) {
                    $data = fread($pipe, 8192);
                    if ($data === false) {
                        throw new \RuntimeException('Cannot read CLI output.');
                    }
                    if ($pipe === $pipes[2]) {
                        $stderr = substr($stderr . $data, -8192);
                    } elseif ($data !== '') {
                        $bytes += strlen($data);
                        if ($this->maxBytes > 0 && $bytes > $this->maxBytes) {
                            throw ProviderException::requestRefused("response exceeded {$this->maxBytes} bytes");
                        }
                        yield new CliProcessChunk($data);
                        $tickAt = hrtime(true) + 250_000_000;
                    }
                }
                $status = proc_get_status($process);
            } while ($status['running'] || !feof($pipes[1]) || !feof($pipes[2]));
        } finally {
            foreach ($pipes ?? [] as $pipe) {
                fclose($pipe);
            }
            if (isset($process) && is_resource($process)) {
                if ($channel) {
                    // EOF lets the vendor flush its transcript before termination.
                    for ($i = 0; $i < 20 && proc_get_status($process)['running']; ++$i) {
                        usleep(10000);
                    }
                }
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
            }
        }

        $code = $status['exitcode'];
        yield new CliProcessChunk('', true, $code, $code === 0 ? null : $stderr);
    }

    private function removeDirectory(string $dir): void
    {
        /** @var \SplFileInfo $file */
        foreach (new \FilesystemIterator($dir) as $file) {
            if (!$file->isLink() && $file->isDir()) {
                $this->removeDirectory($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }
}
