<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Contract;

use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessChunk;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult;

/**
 * Process executor for CLI vendor binaries. Hosts can replace the synchronous
 * NativeCliRuntime with an event-loop or Fiber implementation.
 */
interface CliRuntimeInterface
{
    /**
     * Whether the named binary is installed and runnable.
     */
    public function isAvailable(string $binary): bool;

    /**
     * Execute the binary to completion and return its aggregated output.
     */
    public function run(CliProcessRequest $request): CliProcessResult;

    /**
     * Execute the binary, yielding stdout fragments as they arrive.
     *
     * The final chunk MUST have isLast true and carry the process exit code.
     *
     * @return iterable<CliProcessChunk>
     */
    public function stream(CliProcessRequest $request): iterable;
}
