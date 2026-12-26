<?php

namespace App\Modules\Messaging\Channels;

use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Sending;

interface Channel
{
    /**
     * @param  array<string, string|null>  $settings  of the company
     * @return string|null the provider's own number for the message
     *
     * @throws Sending
     */
    public function send(Message $message, array $settings): ?string;
}
