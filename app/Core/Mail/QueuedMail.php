<?php

namespace App\Core\Mail;

use App\Core\Settings\PlatformSettings;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Platform email: queued, sent only after the transaction commits, retried with growing delays. */
abstract class QueuedMail extends Notification implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> seconds */
    public array $backoff = [30, 120, 600, 3600];

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    /** @return array<string, string> */
    public function viaQueues(): array
    {
        return ['mail' => 'notifications'];
    }

    /** From a courier company to its own merchants and customers: its name, not the platform's. */
    protected function companyMessage(): MailMessage
    {
        $tenant = app(TenantContext::class)->tenantOrFail();

        return (new MailMessage)
            ->from(config('mail.from.address'), $tenant->name)
            ->replyTo($tenant->email)
            ->salutation(__('Regards,').'  '."\n".$tenant->name);
    }

    protected function message(): MailMessage
    {
        $settings = app(PlatformSettings::class);

        return (new MailMessage)
            ->from(config('mail.from.address'), $settings->get('platform_name'))
            ->replyTo($settings->get('support_email'))
            ->salutation('Regards,  '."\n".$settings->get('platform_name'));
    }
}
