<?php

namespace App\Modules\Website\Console;

use App\Modules\Website\WebsiteDefaults;
use App\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

class InstallWebsites extends Command
{
    protected $signature = 'website:install';

    protected $description = 'Give companies from before the website module their starter website, and add standard pages new in this release';

    public function handle(WebsiteDefaults $defaults): int
    {
        Tenant::query()->chunkById(200, fn ($tenants) => $tenants->each(fn (Tenant $tenant) => $defaults->install($tenant)));
        $this->components->info('Every company has its website.');

        return self::SUCCESS;
    }
}
