<?php

declare(strict_types=1);

namespace Packman\Modules\Tests\Stubs\Lifecycle;

use Packman\Modules\Contracts\Lifecycle\UpgradeHook;
use Packman\Modules\Data\Lifecycle\ModuleRuntimeContext;

final class StubUpgradeHook implements UpgradeHook
{
    public function __invoke(ModuleRuntimeContext $ctx): void
    {
        $ctx->records->claim($ctx->module, 'setting', 'upgraded', ['value' => 'done']);
    }
}
