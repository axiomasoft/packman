<?php

declare(strict_types=1);

namespace Packman\Modules\Tests\PHPStan\Data\Billing;

use Illuminate\Support\Facades\DB;

final class ForeignPrefixBypassFixture
{
    public function schemaQualifiedSql(): void
    {
        DB::select('SELECT * FROM ONLY "public"."crm_contacts"');
    }

    public function mergeIntoLongPrefix(): void
    {
        DB::statement('MERGE INTO public.catalog_items USING src ON src.id = catalog_items.id WHEN MATCHED THEN DELETE');
    }

    public function schemaQualifiedTableCall(): void
    {
        DB::table('public."catalog_items"')->get();
    }
}
