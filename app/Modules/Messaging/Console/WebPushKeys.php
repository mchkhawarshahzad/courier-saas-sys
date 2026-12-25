<?php

namespace App\Modules\Messaging\Console;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class WebPushKeys extends Command
{
    protected $signature = 'webpush:keys';

    protected $description = 'Make a pair of keys for push messages to browsers';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->line("WEBPUSH_PUBLIC_KEY={$keys['publicKey']}");
        $this->line("WEBPUSH_PRIVATE_KEY={$keys['privateKey']}");
        $this->comment('Put both into .env once. With new keys, everyone has to allow push messages again.');

        return self::SUCCESS;
    }
}
