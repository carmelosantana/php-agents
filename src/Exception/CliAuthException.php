<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Exception;

final class CliAuthException extends \RuntimeException
{
    public function __construct(private readonly string $vendor)
    {
        parent::__construct("{$vendor} CLI is not signed in");
    }

    public function vendor(): string
    {
        return $this->vendor;
    }
}
