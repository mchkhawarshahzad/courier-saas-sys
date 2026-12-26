<?php

namespace App\Modules\Identity\Notifications;

use App\Core\Mail\QueuedMail;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Notifications\Messages\MailMessage;

class PasswordResetLink extends QueuedMail
{
    public function __construct(private readonly string $token) {}

    public function toMail(User|PlatformAdmin $account): MailMessage
    {
        $area = $account instanceof User ? (['merchant' => '/merchant', 'customer' => '/account', 'rider' => '/rider'][$account->type->value] ?? '/app') : null;
        $url = $account instanceof User
            ? $account->tenant->url("{$area}/set-password/{$this->token}")
            : route('platform.password.edit', $this->token);

        return ($area === null || $area === '/app' ? $this->message() : $this->companyMessage())
            ->subject(__('Reset your password'))
            ->greeting(__('Hello :name,', ['name' => $account->name]))
            ->line(__('Use this link to choose a new password.'))
            ->action(__('Reset password'), $url)
            ->line(__('The link works once and expires in :minutes minutes. If you did not ask for it, ignore this email; your password stays the same.', ['minutes' => config('platform.reset_expires_minutes')]));
    }
}
