<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\PermissionSync;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Bring the permissions table in line with the code. Run on every deploy';

    public function handle(PermissionSync $sync): int
    {
        ['added' => $added, 'removed' => $removed] = $sync->sync();
        $this->info('Added: '.(implode(', ', $added) ?: 'none').'. Removed: '.(implode(', ', $removed) ?: 'none').'.');

        return self::SUCCESS;
    }
}
