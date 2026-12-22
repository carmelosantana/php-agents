<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\Cli\NativeTurn;
use CarmeloSantana\PHPAgents\Provider\Stream\ApprovalRequest;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\NativeToolActivity;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;

require __DIR__ . '/../vendor/autoload.php';

if (!isset($argv[3])) {
    fwrite(STDERR, "Usage: php examples/native-turn.php provider/model trusted-directory prompt [session-id]\n");
    exit(2);
}

// Native tools can act without prompting. Use a disposable workspace for experiments.
$turn = new NativeTurn($argv[1], $argv[2], resumeId: $argv[4] ?? null);
$deadline = hrtime(true) + 60e9;
$ok = false;
foreach ($turn->stream($argv[3]) as $event) {
    if ($event instanceof Finish) {
        $ok = $event->complete && $event->reason === ProviderFinishReason::Stop;
        fprintf(STDERR, "\n%s, tokens %s, session %s\n", $event->reason->value,
            $event->usage?->totalTokens ?? 'unknown', $turn->sessionId ?? 'unavailable');
    } elseif (hrtime(true) >= $deadline) {
        $turn->interrupt();
    } elseif ($event instanceof ApprovalRequest) {
        // A UI can show the full request, then respond once on this same turn.
        $turn->respond($event, allow: false);
    } elseif ($event instanceof NativeToolActivity) {
        fprintf(STDERR, "Native tool %s %s\n", json_encode($event->tool), $event->status);
    } elseif ($event instanceof TextDelta) {
        echo $event->delta;
    }
}
exit($ok ? 0 : 1);
