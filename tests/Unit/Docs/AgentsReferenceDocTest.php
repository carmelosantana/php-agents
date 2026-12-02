<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Agent\AbstractAgent;
use CarmeloSantana\PHPAgents\Agent\Output;

function agentsDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/AGENTS.md');
}

test('the constructor table and example list every AbstractAgent parameter', function () {
    preg_match('/^## Constructor Parameters\n(.*?)^### /ms', agentsDoc(), $section);

    foreach ((new ReflectionMethod(AbstractAgent::class, '__construct'))->getParameters() as $parameter) {
        expect($section[1] ?? '')->toContain('| `' . $parameter->getName() . '` |')
            ->and($section[1] ?? '')->toContain($parameter->getName() . ':');
    }
});

test('the Output listing names every public property', function () {
    preg_match('/^## The Output Value Object\n.*?^```php\n(.*?)^```$/ms', agentsDoc(), $block);

    foreach ((new ReflectionClass(Output::class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        expect($block[1] ?? '')->toContain('$output->' . $property->getName() . ';');
    }
});

test('the agents guide says a 5xx body is never read and names no removed provider', function () {
    expect(agentsDoc())->toContain('For a 5xx the body is not read and the response is cancelled.')
        ->and(agentsDoc())->not->toContain('llama.cpp)');
});
