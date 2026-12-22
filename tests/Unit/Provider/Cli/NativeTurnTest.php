<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\Cli\NativeCliRuntime;
use CarmeloSantana\PHPAgents\Provider\Cli\NativeTurn;
use CarmeloSantana\PHPAgents\Provider\Stream\ApprovalRequest;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\NativeToolActivity;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\Tick;

function scriptedTurn(string $route, string $script, ?string $resumeId = null): NativeTurn
{
    $binary = tempnam(sys_get_temp_dir(), 'native-turn-');
    register_shutdown_function(static fn () => unlink($binary));
    file_put_contents($binary, "#!" . PHP_BINARY . "\n<?php\n" . <<<'PHP'
        function receive(?string $expected = null): array {
            $frame = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            if ($expected && ($frame['method'] ?? $frame['type']) !== $expected) exit(11);
            return $frame;
        }
        function send(array $frame): void { echo json_encode($frame) . "\n"; }
        function reply(string $method, array $result): array {
            $request = receive($method);
            send(['id' => $request['id'], 'result' => $result]);
            return $request['params'];
        }

        PHP . $script);
    chmod($binary, 0700);

    return new NativeTurn($route, __DIR__, $resumeId, new NativeCliRuntime(timeout: 3), $binary);
}

test('Codex resumes only the requested thread, routes a single approval and reports native tools and usage', function (bool $allow) {
    $turn = scriptedTurn('codex-cli/test', <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        $open = reply('thread/resume', ['thread' => ['id' => 'a']]);
        if ($open['threadId'] !== 'a' || $open['sandbox'] !== 'read-only' || $open['approvalPolicy'] !== 'on-request') exit(12);
        $p = reply('turn/start', ['turn' => ['id' => 'b']]);
        if ($p['input'][0]['text'] !== 'go' || $p['threadId'] !== 'a') exit(13);
        $ctx = ['threadId' => 'a', 'turnId' => 'b'];
        send(['method' => 'item/agentMessage/delta', 'params' => ['turnId' => 'old', 'delta' => 'foreign'] + $ctx]);
        send(['method' => 'item/started', 'params' => $ctx + ['item' => ['type' => 'commandExecution', 'id' => 'i']]]);
        send(['id' => 1, 'method' => 'item/commandExecution/requestApproval', 'params' => $ctx + ['itemId' => 'i', 'command' => 'example']]);
        $r = receive();
        if ($r['id'] !== 1) exit(14);
        send(['method' => 'item/agentMessage/delta', 'params' => $ctx + ['itemId' => 'm', 'delta' => $r['result']['decision']]]);
        send(['method' => 'thread/tokenUsage/updated', 'params' => $ctx + ['tokenUsage' => ['last' =>
            ['inputTokens' => 8, 'cachedInputTokens' => 4, 'outputTokens' => 3, 'reasoningOutputTokens' => 2]]]]);
        send(['method' => 'turn/completed', 'params' => $ctx + ['turn' => ['id' => 'b', 'status' => 'completed']]]);
        CODE, 'a');
    $events = [];
    foreach ($turn->stream('go') as $event) {
        if ($event instanceof Tick) {
            continue;
        }
        if ($event instanceof ApprovalRequest) {
            expect($event->details['command'])->toBe('example')
                ->and(fn () => $turn->respond(clone $event, true))->toThrow(LogicException::class);
            $turn->respond($event, $allow);
            expect(fn () => $turn->respond($event, true))->toThrow(LogicException::class);
        }
        $events[] = $event;
    }
    expect($turn->sessionId)->toBe('a')
        ->and(array_map(get_class(...), $events))->toBe([NativeToolActivity::class, ApprovalRequest::class, TextDelta::class, Finish::class])
        ->and($events[2]->delta)->toBe($allow ? 'accept' : 'decline')
        ->and($events[3]->reason)->toBe(ProviderFinishReason::Stop)
        ->and($events[3]->usage->totalTokens)->toBe(11)
        ->and($events[3]->usage->cacheReadTokens)->toBe(4)
        ->and($events[3]->complete)->toBeTrue();
})->with([true, false]);

test('an idle native turn can be interrupted once without executing a pending command', function () {
    $turn = scriptedTurn('codex-cli/test', <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        reply('thread/start', ['thread' => ['id' => 's']]);
        reply('turn/start', ['turn' => ['id' => 't']]);
        $ctx = ['threadId' => 's', 'turnId' => 't'];
        send(['method' => 'item/fileChange/requestApproval', 'id' => 'r', 'params' => $ctx]);
        $p = reply('turn/interrupt', []);
        if ($p !== $ctx) exit(17);
        send(['method' => 'turn/completed', 'params' => $ctx + ['turn' => ['status' => 'interrupted']]]);
        CODE);
    $request = null;
    foreach ($turn->stream('go') as $event) {
        if ($event instanceof ApprovalRequest) {
            $request = $event;
        }
        if ($request && $event instanceof Tick) {
            $turn->interrupt();
            $turn->interrupt();
            expect(fn () => $turn->respond($request, true))->toThrow(LogicException::class);
        }
    }
    expect($event)->toBeInstanceOf(Finish::class)
        ->and($event->reason)->toBe(ProviderFinishReason::Error)
        ->and($event->rawReason)->toBe('interrupted')
        ->and(fn () => iterator_to_array($turn->stream('again')))->toThrow(LogicException::class);
});

test('Muse scopes decisions to the current requirement and emits only assistant text', function () {
    $turn = scriptedTurn('muse-cli/example', <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        $open = reply('session/start', ['session' => ['sessionId' => 's', 'workspaceRoot' => getcwd()]]);
        if ($open['approvalMode'] !== 'promptUnmatched' || $open['modelId'] !== 'example' || $open['commandId'][14] !== '7') exit(18);
        reply('turn/start', ['turnId' => 't', 'startedNewTurn' => true]);
        $ctx = ['sessionId' => 's'];
        $a = ['approvalId' => 'gate', 'toolName' => 'shell', 'turnId' => 't', 'availableChoices' => [
            ['decision' => 'approvedForSession', 'scope' => 'session', 'choiceId' => 'always'],
            ['decision' => 'approved', 'scope' => 'once', 'choiceId' => 'ok'],
            ['decision' => 'denied', 'scope' => 'once', 'choiceId' => 'no'],
        ]];
        send(['method' => 'approval/requested', 'params' => $ctx + $a + ['currentRequirementId' => 'first']]);
        unset($a['turnId'], $a['toolName']);
        send(['method' => 'approval/updated', 'params' => $ctx + $a + ['currentRequirementId' => 'second']]);
        $d = reply('approval/decide', ['status' => 'accepted']);
        if ($d['approvalId'] !== 'gate' || $d['requirementId'] !== 'second' || $d['choiceId'] !== 'ok') exit(19);
        foreach (['toolCall', 'agentMessage'] as $kind) {
            $item = ['kind' => $kind, 'itemId' => $kind, 'turnId' => 't'];
            send(['method' => 'item/started', 'params' => $ctx + ['item' => $item]]);
            send(['method' => 'item/delta', 'params' => $ctx + ['itemId' => $kind, 'delta' => $kind]]);
            send(['method' => 'item/completed', 'params' => $ctx + ['item' => $item + ['text' => $kind]]]);
        }
        send(['method' => 'turn/completed', 'params' => $ctx + ['turnId' => 't', 'terminal' => 'completed',
            'usage' => ['inputTokens' => 9, 'outputTokens' => 6, 'cachedTokens' => 3]]]);
        CODE);
    $prior = null;
    $text = '';
    foreach ($turn->stream('hello') as $event) {
        if ($event instanceof ApprovalRequest) {
            if ($prior !== null) {
                expect(fn () => $turn->respond($prior, true))->toThrow(LogicException::class);
                $turn->respond($event, true);
            }
            $prior = $event;
        }
        if ($event instanceof TextDelta) {
            $text .= $event->delta;
        }
    }
    expect($text)->toBe('agentMessage')
        ->and($event->usage->totalTokens)->toBe(15)
        ->and($event->usage->cacheReadTokens)->toBe(3);
});

test('Claude streams partial text once and answers only the current tool permission', function (bool $allow) {
    $turn = scriptedTurn('claude-subscription/sonnet', <<<'CODE'
        $user = receive('user');
        if ($user['message']['content'] !== 'go' || !in_array('--permission-prompt-tool', $argv, true)) exit(24);
        send(['type' => 'system', 'subtype' => 'init', 'session_id' => 'session', 'model' => 'sonnet']);
        send(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'Write', 'id' => 'x']]]]);
        send(['type' => 'control_request', 'request_id' => 'q', 'request' => [
            'subtype' => 'can_use_tool', 'tool_name' => 'Write', 'input' => ['body' => 'example', 'settings' => (object) []]]]);
        $reply = json_decode(fgets(STDIN));
        $r = $reply->response;
        if ($reply->type !== 'control_response' || $r->request_id !== 'q' || $r->subtype !== 'success') exit(25);
        $choice = $r->response->behavior;
        if ($choice === 'allow' && !is_object($r->response->updatedInput->settings)) exit(26);
        send(['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => $choice]]]);
        send(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $choice]]]]);
        send(['type' => 'result', 'result' => $choice, 'stop_reason' => 'end_turn', 'session_id' => 'session',
            'usage' => ['input_tokens' => 4, 'output_tokens' => 5, 'cache_read_input_tokens' => 7]]);
        CODE);
    $events = [];
    foreach ($turn->stream('go') as $event) {
        if ($event instanceof ApprovalRequest) {
            $turn->respond($event, $allow);
        }
        if (!$event instanceof Tick) {
            $events[] = $event;
        }
    }
    expect($turn->sessionId)->toBe('session')
        ->and(array_map(get_class(...), $events))->toBe([NativeToolActivity::class, ApprovalRequest::class, TextDelta::class, Finish::class])
        ->and($events[2]->delta)->toBe($allow ? 'allow' : 'deny')
        ->and($event->usage->totalTokens)->toBe(16)
        ->and($event->usage->cacheReadTokens)->toBe(7);
})->with([true, false]);

test('a resumed Muse turn selects the interactive profile and handles successive stages of one approval', function () {
    $turn = scriptedTurn('muse-cli/', <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        $open = reply('session/resume', ['session' => ['sessionId' => 's', 'workspaceRoot' => getcwd()]]);
        if (($open['permissionProfile'] ?? '') !== ':ask-me' || $open['sessionId'] !== 's') exit(21);
        reply('turn/start', ['turnId' => 't', 'startedNewTurn' => true]);
        $p = ['sessionId' => 's', 'approvalId' => 'a', 'availableChoices' => [
            ['decision' => 'denied', 'scope' => 'once', 'choiceId' => 'no'],
            ['decision' => 'approved', 'scope' => 'once', 'choiceId' => 'yes'],
        ]];
        send(['method' => 'approval/requested', 'params' => $p + ['turnId' => 't', 'toolName' => 'shell', 'currentRequirementId' => 'one']]);
        if (reply('approval/decide', [])['choiceId'] !== 'yes') exit(22);
        send(['method' => 'approval/updated', 'params' => $p + ['currentRequirementId' => 'two']]);
        if (reply('approval/decide', [])['choiceId'] !== 'no') exit(23);
        send(['method' => 'turn/completed', 'params' => ['turnId' => 't', 'sessionId' => 's', 'terminal' => 'completed']]);
        CODE, 's');
    $decisions = [];
    foreach ($turn->stream('go') as $event) {
        if ($event instanceof ApprovalRequest) {
            $decisions[] = $event->details['currentRequirementId'];
            $turn->respond($event, count($decisions) === 1);
        }
    }
    expect($decisions)->toBe(['one', 'two']);
});

test('Muse reports missing login and quota without exposing vendor diagnostics', function (array $failure, string $exception) {
    $turn = scriptedTurn('muse-cli/', '$error = ' . var_export($failure, true) . ";\n" . <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        reply('session/start', ['session' => ['sessionId' => 's', 'workspaceRoot' => getcwd()]]);
        reply('turn/start', ['turnId' => 't', 'startedNewTurn' => true]);
        send(['method' => 'turn/completed', 'params' => ['sessionId' => 's', 'turnId' => 't', 'terminal' => 'failed',
            'error' => $error + ['message' => 'private']]]);
        CODE);
    try {
        iterator_to_array($turn->stream('hello'));
        test()->fail('Missing subscription failure.');
    } catch (RuntimeException $e) {
        expect($e)->toBeInstanceOf($exception)->and($e->getMessage())->not->toContain('private');
    }
})->with([
    [['kind' => 'authRequired'], CarmeloSantana\PHPAgents\Exception\CliAuthException::class],
    [['kind' => 'modelError', 'quota' => ['resetsAtMs' => 234000]], CarmeloSantana\PHPAgents\Exception\PlanLimitException::class],
]);

test('Codex requests a human reviewer and surfaces plan exhaustion', function () {
    $turn = scriptedTurn('codex-cli/', <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        $open = reply('thread/start', ['thread' => ['id' => 's']]);
        if (($open['approvalsReviewer'] ?? '') !== 'user') exit(27);
        reply('turn/start', ['turn' => ['id' => 't']]);
        send(['method' => 'turn/completed', 'params' => ['threadId' => 's', 'turn' => ['id' => 't', 'status' => 'failed',
            'error' => ['codexErrorInfo' => 'usageLimitExceeded']]]]);
        CODE);
    expect(fn () => iterator_to_array($turn->stream('hello')))
        ->toThrow(CarmeloSantana\PHPAgents\Exception\PlanLimitException::class);
});

test('duplicate initialization replies cannot start a second turn', function () {
    $turn = scriptedTurn('codex-cli/', <<<'CODE'
        reply('initialize', []);
        receive('initialized');
        $request = receive('thread/start');
        $frame = ['id' => $request['id'], 'result' => ['thread' => ['id' => 's']]];
        send($frame);
        send($frame);
        CODE);
    expect(fn () => iterator_to_array($turn->stream('go')))->toThrow(UnexpectedValueException::class, 'Unexpected CLI reply');
});

test('an interrupted or closed turn cannot accept an old permission', function () {
    $turn = scriptedTurn('claude-subscription/', <<<'CODE'
        receive('user');
        send(['type' => 'control_request', 'request_id' => 'r', 'request' =>
            ['subtype' => 'can_use_tool', 'tool_name' => 'Write', 'input' => (object) []]]);
        fgets(STDIN);
        CODE);
    $stream = $turn->stream('go');
    $request = $stream->current();
    unset($stream);
    expect(fn () => $turn->respond($request, true))->toThrow(LogicException::class);
    $unstarted = new NativeTurn('codex-cli/', __DIR__, binary: 'missing-test-binary');
    $unstarted->interrupt();
    $events = iterator_to_array($unstarted->stream('go'));
    expect($events)->toHaveCount(1)->and($events[0]->complete)->toBeFalse();
});
