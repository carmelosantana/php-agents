<?php

declare(strict_types=1);

test('the 0.26.0 upgrade notes distinguish signed-in execution from native tool permissions', function () {
    $notes = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');
    expect(preg_match('/^## Upgrading to 0\.26\.0\n(.*?)(?=^## |\z)/ms', $notes, $section))->toBe(1);
    expect($section[1])->toContain('PROVIDERS.md#cli-subscription-providers', 'NativeCliRuntime', 'claude-cli',
        'PROVIDERS.md#native-turns', 'NativeTurn', 'without prompting');
});

function cliSubscriptionUpgradeSection(): string
{
    $upgrading = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');
    preg_match('/^## Upgrading to 0\.24\.0\n(.*?)(?=^## Upgrading to )/ms', $upgrading, $m);

    return $m[1] ?? '';
}

test('the 0.24.0 upgrade notes exist and link the CLI subscription docs', function () {
    // Mutations: remove the 0.24.0 section or its link to the PROVIDERS.md section.
    expect(cliSubscriptionUpgradeSection())
        ->not->toBe('')
        ->toContain('PROVIDERS.md#cli-subscription-providers');
});

test('the 0.24.0 upgrade notes cover :dataset', function (string $needle) {
    // Mutations: drop any one addition or behaviour row.
    expect(cliSubscriptionUpgradeSection())->toContain($needle);
})->with([
    'the codex-cli provider' => ['`codex-cli`'],
    'the Codex adapter' => ['`CodexCliVendorAdapter`'],
    'Claude subscription mode' => ['`subscription`'],
    'request files' => ['`CliProcessRequest::$files`'],
    'file tokens' => ['`{{file:NAME}}`'],
    'the sign-in exception' => ['`CliAuthException`'],
    'the plan-limit exception' => ['`PlanLimitException`'],
    'native structured output' => ['`--json-schema`'],
    'Codex stream completion' => ['`turn.completed`'],
]);

test('the provider docs cover native runtime routes and executable overrides', function () {
    $providers = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/PROVIDERS.md');

    expect($providers)
        ->toContain('`llama-cpp`, `claude-cli` and `codex-cli` read no variable.')
        ->toContain('`binary` selects the executable', 'NativeCliRuntime', 'claude-subscription/sonnet', 'muse-cli/', 'ollama-cloud/')
        ->and(file_get_contents(dirname(__DIR__, 3) . '/examples/subscriptions.php'))
        ->toContain('ProviderFactory::fromModelString', 'streamEvents(', 'StructuredOutput::extract');
});

test('native turn documentation keeps host approvals separate from PHP tool calls', function () {
    $root = dirname(__DIR__, 3);
    expect(file_get_contents("$root/docs/PROVIDERS.md"))
        ->toContain('NativeTurn', 'NativeToolActivity', 'ApprovalRequest', ':ask-me', 'interrupt()', 'resumeId')
        ->and(file_get_contents("$root/docs/adr/README.md"))->toContain('0012-native-turns.md')
        ->and(file_get_contents("$root/examples/native-turn.php"))
        ->toContain('new NativeTurn(', '->stream(', '->respond(', '->interrupt()', '->sessionId');
});
