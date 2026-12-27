<?php

declare(strict_types=1);

namespace Packman\Modules\Tests\PHPStan\Data\SetWithoutLocal;

use Illuminate\Support\Facades\DB;

final class SetConfigWithoutLocalFixture
{
    public function sessionSetConfig(): void
    {
        DB::statement("SELECT set_config('search_path', 'public', false)");
    }

    public function qualifiedSessionSetConfig(): void
    {
        DB::select("SELECT pg_catalog.set_config('statement_timeout', '5000', 'false')");
    }

    public function legalLocalSetConfig(): void
    {
        DB::statement("SELECT pg_catalog.set_config('search_path', 'public', true)");
    }
}
