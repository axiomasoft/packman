<?php

declare(strict_types=1);

namespace Packman\Modules\Tests\PHPStan\Data\Billing;

final class FsOutsideModuleBypassFixture
{
    public function dirTraversal(): string|false
    {
        return file_get_contents(__DIR__.'/../../.env');
    }

    public function rightAnchoredDir(): string|false
    {
        return file_get_contents('/etc/passwd'.__DIR__);
    }

    public function copyDestinationEscape(): bool
    {
        return copy(__DIR__.'/ok.txt', '/etc/cron.d/pwn');
    }

    public function renameDestinationTraversal(): bool
    {
        return rename('local.txt', '../../pwn.php');
    }

    public function symlinkEscape(): bool
    {
        return symlink('/etc/passwd', __DIR__.'/leak');
    }

    public function extraFsFunctions(): void
    {
        chmod('/etc/passwd', 0644);
        readfile('/etc/passwd');
        glob('/etc/*');
    }
}
