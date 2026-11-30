<?php

declare(strict_types=1);

use Packman\DevTools\Console\ApplicationFactory;
use Packman\DevTools\Gates\Runner\GateRunner;
use Packman\DevTools\Generators\Contracts\ApiManifestGenerator;
use Packman\DevTools\Tests\Support\TempWorkspace;
use Symfony\Component\Console\Tester\CommandTester;

it('registers all 18 quality gates and runs GateRunnerCommand CLI cleanly', function (): void {
    $runner = GateRunner::default();
    expect($runner->gates())->toHaveCount(18);

    $expectedSortedIds = [
        'attributes-architecture',
        'config-composition',
        'error-registry',
        'extension-contract',
        'migration-loading',
        'module-layout',
        'naming',
        'ownership',
        'package-docs',
        'package-graph',
        'php-api',
        'provider-size',
        'quality-ceiling',
        'runtime-globals',
        'schema-gate',
        'table-ownership',
        'table-write-ownership',
        'zero-leakage',
    ];

    $actualSortedIds = array_map(static fn ($gate): string => $gate->id(), $runner->gates());
    sort($actualSortedIds, SORT_STRING);
    expect($actualSortedIds)->toBe($expectedSortedIds);

    $ws = new TempWorkspace;

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/clean', 'packages/clean', 'Acme\\Clean\\', 'php-library', 'L1');
        $ws->writePackmanJson([$pkg]);
        (new ApiManifestGenerator)->sync($ws->root, [
            ['name' => $pkg['name'], 'path' => $pkg['path']],
        ], write: true);

        $app = ApplicationFactory::create($ws->root);
        $command = $app->find('gate');
        $tester = new CommandTester($command);

        $exit = $tester->execute([
            '--root' => $ws->root,
            '--only' => ['naming,quality-ceiling', 'package-docs'],
            '--json' => true,
        ]);

        expect($exit)->toBe(0);
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        expect($decoded['ok'])->toBeTrue()
            ->and(array_column($decoded['gates'], 'id'))->toBe(['package-docs', 'naming', 'quality-ceiling']);

        $allExit = $tester->execute([
            '--root' => $ws->root,
            '--json' => true,
        ]);
        expect($allExit)->toBe(0);
        $allDecoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $receiptIds = array_column($allDecoded['gates'], 'id');
        sort($receiptIds, SORT_STRING);
        expect($allDecoded['ok'])->toBeTrue()
            ->and($receiptIds)->toBe($expectedSortedIds);

        $badExit = $tester->execute([
            '--root' => $ws->root,
            '--only' => ['nonexistent-gate'],
        ]);
        expect($badExit)->toBe(1);
    } finally {
        $ws->cleanup();
    }
});
