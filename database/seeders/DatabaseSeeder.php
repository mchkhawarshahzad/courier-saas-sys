<?php

namespace Database\Seeders;

use App\Modules\Identity\PermissionSync;
use Illuminate\Database\Seeder;

/** Safe for production: permissions and starter plans. Demo companies are in DemoSeeder. */
class DatabaseSeeder extends Seeder
{
    public function run(PermissionSync $permissions): void
    {
        $permissions->sync();
        $this->call(PlanSeeder::class);
    }
}
