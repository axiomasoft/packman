<?php

declare(strict_types=1);

use Packman\Testkit\Concurrency\Process\Concurrency;
use Packman\Testkit\Data\Database\TestDatabaseIdentity;
use Packman\Testkit\Exceptions\Database\UnsafeTestDatabaseException;
use Packman\Testkit\Http\OpenApi\OpenApiResponse;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Packman\Testkit\Support\Runtime\TestGroups;

it('supports custom allowedHosts and allowedSuffixes in TestDatabaseGuard', function (): void {
    $identity = new TestDatabaseIdentity(
        driver: 'pgsql',
        host: 'pg-ci.internal',
        port: 5432,
        database: 'acme_ci_spec',
        username: 'tester',
    );

    expect(fn () => TestDatabaseGuard::assertSafe($identity, optInOverride: false))
        ->toThrow(UnsafeTestDatabaseException::class);

    TestDatabaseGuard::assertSafe(
        identity: $identity,
        optInOverride: false,
        allowedHosts: ['pg-ci.internal'],
        allowedSuffixes: ['_spec'],
    );
    expect(true)->toBeTrue();
});

it('matches OpenAPI media-type parameters, status ranges, and response refs', function (): void {
    $doc = [
        'openapi' => '3.1.0',
        'components' => [
            'responses' => [
                'Problem' => [
                    'content' => [
                        'application/problem+json' => [
                            'schema' => [
                                'type' => 'object',
                                'required' => ['code', 'title'],
                                'properties' => [
                                    'code' => ['type' => 'string'],
                                    'title' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'paths' => [
            '/items' => [
                'get' => [
                    'responses' => [
                        '4XX' => ['$ref' => '#/components/responses/Problem'],
                    ],
                ],
            ],
        ],
    ];

    OpenApiResponse::fromArray($doc)->assertMatches(
        method: 'GET',
        path: '/items',
        statusCode: 422,
        response: ['code' => 'acme.invalid', 'title' => 'Invalid payload'],
        mediaType: 'application/problem+json; charset=utf-8',
    );
    expect(true)->toBeTrue();
});

it('enforces bounded timeouts and JSON IPC in Concurrency::run()', function (): void {
    if (! TestGroups::hasPcntl()) {
        $this->markTestSkipped('ext-pcntl is required for Concurrency tests.');
    }

    $outcomes = Concurrency::run([
        static fn (): array => ['nested' => [1, 2, 3]],
        static function (): string {
            sleep(5);

            return 'never';
        },
    ], timeoutSeconds: 1);

    expect($outcomes)->toHaveCount(2)
        ->and($outcomes[0]->succeeded)->toBeTrue()
        ->and($outcomes[0]->value)->toBe(['nested' => [1, 2, 3]])
        ->and($outcomes[1]->succeeded)->toBeFalse()
        ->and($outcomes[1]->errorMessage)->toContain('timed out');
});
