<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

/**
 * A request to execute a CLI vendor binary.
 *
 * Produced by a CliVendorAdapter and handed to a CliRuntime. The runtime
 * only knows how to spawn a process — all vendor-specific argv/stdin shaping
 * lives in the adapter, keeping the runtime generic across binaries.
 */
final readonly class CliProcessRequest
{
    /**
     * @param list<string> $arguments Argv template (excluding the binary itself)
     * @param array<string, string> $env Extra environment variables merged over the inherited env
     * @param array<string, string> $files File names mapped to their contents
     */
    public function __construct(
        public string $binary,
        public array $arguments = [],
        public string $stdin = '',
        public array $env = [],
        public ?float $timeout = null,
        public string $model = '',
        public array $files = [],
    ) {
        foreach (array_keys($files) as $name) {
            $name = (string) $name;
            if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $name) !== 1 || $name === '.' || str_contains($name, '..')) {
                throw new \InvalidArgumentException("Invalid CLI request file name: {$name}");
            }
        }
    }

    /**
     * Runtimes write $files into a fresh private directory and pass
     * resolvedArguments($dir) to the process.
     *
     * @return list<string>
     */
    public function resolvedArguments(string $dir): array
    {
        $resolveFile = function (array $match) use ($dir): string {
            $name = $match[1];
            if (!array_key_exists($name, $this->files)) {
                throw new \InvalidArgumentException("Unknown CLI request file: {$name}");
            }

            return $dir . '/' . $name;
        };

        return array_map(
            static fn (string $argument): string => preg_replace_callback('/\{\{file:([^}]*)\}\}/', $resolveFile, $argument)
                ?? throw new \RuntimeException('Could not resolve CLI request file tokens'),
            $this->arguments,
        );
    }
}
