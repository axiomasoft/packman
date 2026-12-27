<?php

declare(strict_types=1);

namespace Packman\Modules\Tests\PHPStan\Data\Billing;

use Illuminate\Support\Facades\DB;

final class DirectSystemTableWriteBypassFixture
{
    public function schemaQualified(): void
    {
        DB::statement('UPDATE ONLY "public"."sys_settings" SET value = ? WHERE key = ?', ['x', 'k']);
    }

    public function mergeInto(): void
    {
        DB::statement('MERGE INTO public.mod_records USING src ON src.id = mod_records.id WHEN MATCHED THEN DELETE');
    }

    public function quotedQueryBuilder(): void
    {
        DB::table('public."sys_audit_log"')->delete();
    }
}
