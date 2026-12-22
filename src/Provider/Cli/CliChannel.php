<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

/** @internal Outgoing JSON lines for a single live child. */
final class CliChannel
{
    private string $buffer = '';
    private int $offset = 0;

    /** @param array<string, mixed> $frame */
    public function send(array $frame): void
    {
        $this->buffer .= json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public function pending(): bool
    {
        return $this->buffer !== '';
    }

    /** @param resource $pipe */
    public function flush($pipe): void
    {
        $written = @fwrite($pipe, substr($this->buffer, $this->offset, 8192));
        if ($written === false) {
            throw new \RuntimeException('Cannot write CLI input.');
        }
        $this->offset += $written;
        if ($this->offset === strlen($this->buffer)) {
            $this->buffer = '';
            $this->offset = 0;
        }
    }
}
