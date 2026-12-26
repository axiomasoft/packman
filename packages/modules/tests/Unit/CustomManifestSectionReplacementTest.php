<?php

declare(strict_types=1);

use Packman\Modules\Contracts\Compiler\ManifestSectionCompiler;
use Packman\Modules\Data\Compiler\NormalizedExtension;
use Packman\Modules\Data\Extenders\Api;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Internal\Compiler\RegistryCompiler;

it('filters replaced Api declarations for custom ManifestSectionCompiler modes using their normalized keys', function (): void {
    $customSection = new class implements ManifestSectionCompiler
    {
        public function mode(): string
        {
            return 'operation';
        }

        public function phase(): int
        {
            return 10;
        }

        public function compile(array $declarations, array $all): void {}

        public function normalize(ModuleManifest $manifest, Api $api, string $ownerVersion): array
        {
            return [
                new NormalizedExtension(
                    point: 'custom.api',
                    id: $manifest->composerName.'#'.$api->operationId,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['path' => $api->path],
                ),
            ];
        }
    };

    $base = ModuleManifest::make('acme/base')
        ->title('Base')
        ->extends([
            Api::operation(
                id: 'orders.list',
                method: 'GET',
                path: '/v1/orders',
                handler: stdClass::class,
                ability: 'orders.view',
                requestSchema: ['type' => 'object'],
                responseSchema: ['type' => 'object'],
            ),
            Api::operation(
                id: 'orders.show',
                method: 'GET',
                path: '/v1/orders/{id}',
                handler: stdClass::class,
                ability: 'orders.view',
                requestSchema: ['type' => 'object'],
                responseSchema: ['type' => 'object'],
            ),
        ]);

    $override = ModuleManifest::make('acme/override')
        ->title('Override')
        ->extends([
            Api::operation(
                id: 'orders.list.v2',
                method: 'GET',
                path: '/v2/orders',
                handler: stdClass::class,
                ability: 'orders.view',
                requestSchema: ['type' => 'object'],
                responseSchema: ['type' => 'object'],
            ),
        ])
        ->replace(
            point: 'custom.api',
            targetId: 'acme/base#orders.list',
            replacementId: 'acme/override#orders.list.v2',
        );

    $compiler = new RegistryCompiler(sections: [$customSection]);
    $compiled = $compiler->compile([$base, $override], installedPackages: [], installedVersions: []);

    $operationIds = array_map(static fn (Api $api): string => $api->operationId, $compiled->api);
    sort($operationIds);

    expect($operationIds)->toBe(['orders.list.v2', 'orders.show'])
        ->and($compiled->replacements)->toBe([[
            'point' => 'custom.api',
            'target' => 'acme/base#orders.list',
            'replacement' => 'acme/override#orders.list.v2',
            'owner' => 'acme/override',
        ]]);
});
