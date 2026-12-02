<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\UsageReport;

// Mutation: default either constructor's complete parameter to true.
it('defaults completion to unknown for existing callers', function () {
    $finish = new Finish(ProviderFinishReason::Stop);
    $report = new UsageReport('stream', 'provider', 'requested', 'actual', null, null, null, ProviderFinishReason::Stop, 0, false);

    expect($finish->complete)->toBeNull()
        ->and($report->complete)->toBeNull();
});

// Mutation: discard the explicit completion value and store null.
it('preserves an explicitly incomplete stream', function () {
    $finish = new Finish(ProviderFinishReason::Stop, complete: false);
    $report = new UsageReport('stream', 'provider', 'requested', 'actual', null, null, null, ProviderFinishReason::Stop, 0, false, complete: false);

    expect($finish->complete)->toBeFalse()
        ->and($report->complete)->toBeFalse();
});
