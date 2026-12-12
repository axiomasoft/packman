<?php

declare(strict_types=1);

use AzGuard\Tenancy\PackmanTenantResolver as Authorization;
use Chatom\Spaces\PackmanTenantContext;
use Illuminate\Http\Request;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Packman\Panels\Enums\Admission\TenantMode;
use PackmanEcosystemFixture\HostResolver;
use Tenant\Composition\CompositionBuilder;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Runtime\RuntimeScopeResolver;
use Tenant\Runtime\SafeTenantRuntime;
use Vaulter\Tenancy\PackmanTenantResolver as Storage;

// Source check only. No databases, Composer updates or application boot.
$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
$workspace = $argv[1] ?? dirname(__DIR__, 3);
foreach (['Tenant', 'AzGuard', 'Chatom', 'Vaulter'] as $name) {
    $source = $workspace.'/'.strtolower($name).'/packages/core/src';

    if (! is_dir($source)) {
        throw new RuntimeException("Missing package source at {$source}");
    }
    $loader->addPsr4($name.'\\', $source, true);
}
require __DIR__.'/joint/HostResolver.php';

$profile = new ProfileRef('fixture', 1);
$purpose = new Purpose('host:read');
$composition = new CompositionBuilder(['fixture' => ['version' => 1, 'modes' => ['tenant', 'central']]]);
$runtime = new SafeTenantRuntime(new HostResolver, $composition->compile());
$scopes = new RuntimeScopeResolver($runtime, namespace: 'org');
$auth = new Authorization($scopes, tenantType: 'org');
$chat = new PackmanTenantContext($scopes);
$storage = new Storage($scopes);
$request = Request::create('/?tenant=ignored');

$verify = static function (?string $id) use ($auth, $chat, $storage, $request, $scopes): void {
    $actual = [$scopes->current()->id(), $auth->resolve($request)->key(), $chat->current()?->value, $storage->current()];

    if ($actual !== [$id ?? 'global', $id === null ? 'global' : 'org:'.$id, $id, $id]) {
        throw new RuntimeException('Scope mismatch across consumers');
    }
};
$select = static fn (string $id): Selection => Selection::tenant(new IsolationIdentity('org', $id), $profile);
$runtime->run($select('007'), $purpose, static function () use ($runtime, $select, $purpose, $verify): void {
    $verify('007');
    $runtime->run($select('0'), $purpose, static fn () => $verify('0'));
    $verify('007');
});
$runtime->run(Selection::central($profile), $purpose, static fn () => $verify(null));

$assertUnavailable = static function (Closure ...$readers): void {
    foreach ($readers as $read) {
        try {
            $read();

            throw new RuntimeException('An unavailable host was treated as central');
        } catch (ScopeUnavailableException) {
            // Only an explicit central selection may produce central access.
        }
    }
};
$assertUnavailable($chat->current(...), $storage->current(...), static fn () => $auth->resolve($request));

// An independent host may use either central key, or return no scope at all.
$host = new class implements ContextResolverInterface
{
    public ?ContextScopeInterface $scope = null;

    public function current(): ?ContextScopeInterface
    {
        return $this->scope;
    }
};
$authorization = new Authorization($host, tenantType: 'org');
$messaging = new PackmanTenantContext($host);
$files = new Storage($host);
foreach (['global', 'system', '0', '007', 'org:global'] as $key) {
    $host->scope = new ScopeRef($key);
    $active = TenantMode::Required->accepts($key);
    $id = $active ? $key : null;

    if ($authorization->current()->key() !== ($active ? 'org:'.$key : 'global')
        || $messaging->current()?->value !== $id || $files->current() !== $id) {
        throw new RuntimeException('Consumers disagree about the host key '.$key);
    }
}
$host->scope = null;
$assertUnavailable($authorization->current(...), $messaging->current(...), $files->current(...));
$host->scope = new class implements ContextScopeInterface
{
    public function id(): string
    {
        return '';
    }
};
$assertUnavailable($authorization->current(...), $messaging->current(...), $files->current(...));

echo "Tenant scope projections passed.\n";
