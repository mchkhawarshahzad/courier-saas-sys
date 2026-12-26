<?php

namespace App\Modules\Platform;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Invoicing;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Models\PlatformTicket;
use App\Modules\Platform\Models\PlatformTicketMessage;
use App\Modules\Platform\Notifications\PlatformTicketNotice;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Questions of companies to the platform, and the answers. */
class PlatformSupport
{
    public function __construct(private readonly TenantStorage $storage, private readonly TenantContext $context, private readonly PlatformSettings $settings, private readonly AuditLogger $audit) {}

    /** @param  array{subject: string, topic: string, priority: string, body: string, operation_id: string}  $data */
    public function ask(Tenant $tenant, User $user, array $data, ?UploadedFile $file): PlatformTicket
    {
        if ($known = PlatformTicketMessage::query()->where('operation_id', $data['operation_id'])->first()) {
            return PlatformTicket::query()->findOrFail($known->ticket_id);
        }

        $ticket = DB::transaction(function () use ($tenant, $user, $data, $file) {
            $ticket = PlatformTicket::create([
                'tenant_id' => $tenant->id, 'number' => 'P-'.str_pad((string) Invoicing::next('ticket'), 5, '0', STR_PAD_LEFT), 'subject' => $data['subject'], 'topic' => $data['topic'], 'priority' => $data['priority'], 'state' => 'open',
                'user_id' => $user->id, 'user_name' => $user->name, 'last_message_at' => now(),
            ]);
            $this->write($ticket, $user->name, false, false, $data['body'], $data['operation_id'], $file);

            return $ticket;
        });
        $this->audit->record('platform_ticket.opened', "Asked the platform: {$ticket->subject}", $ticket, [], ['number' => $ticket->number], $tenant);
        $this->tellPlatform($ticket, $data['body']);

        return $ticket;
    }

    public function reply(PlatformTicket $ticket, User $user, string $body, string $operationId, ?UploadedFile $file): void
    {
        if ($this->said($ticket, $operationId)) {
            return;
        }

        DB::transaction(function () use ($ticket, $user, $body, $operationId, $file) {
            $this->write($ticket, $user->name, false, false, $body, $operationId, $file);
            $ticket->update(['state' => 'open', 'solved_at' => null, 'last_message_at' => now()]);
        });
        $this->tellPlatform($ticket, $body);
    }

    /** @param  'waiting'|'solved'|'note'  $then */
    public function answer(PlatformTicket $ticket, PlatformAdmin $admin, string $body, string $then, string $operationId, ?UploadedFile $file): void
    {
        if ($this->said($ticket, $operationId)) {
            return;
        }

        $this->context->run($ticket->tenant, fn () => DB::transaction(function () use ($ticket, $admin, $body, $then, $operationId, $file) {
            $this->write($ticket, $admin->name, true, $then === 'note', $body, $operationId, $file);

            if ($then !== 'note') {
                $ticket->update(['state' => $then, 'admin_id' => $ticket->admin_id ?? $admin->id, 'answered_at' => $ticket->answered_at ?? now(), 'solved_at' => $then === 'solved' ? now() : null, 'last_message_at' => now()]);
            }
        }));

        if ($then !== 'note' && ($asker = $ticket->user) && $asker->is_active) {
            $asker->notify(new PlatformTicketNotice($ticket->number, $ticket->subject, $body, $ticket->tenant->url("/app/platform-support/{$ticket->ulid}"), toPlatform: false));
        }
    }

    private function said(PlatformTicket $ticket, string $operationId): bool
    {
        return PlatformTicketMessage::query()->where('tenant_id', $ticket->tenant_id)->where('operation_id', $operationId)->exists();
    }

    private function write(PlatformTicket $ticket, string $author, bool $platform, bool $internal, string $body, string $operationId, ?UploadedFile $file): void
    {
        PlatformTicketMessage::create([
            'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id, 'is_platform' => $platform, 'is_internal' => $internal, 'author_name' => $author, 'body' => $body, 'operation_id' => $operationId,
            'file_id' => $file ? $this->storage->store($file, 'platform-ticket')->id : null,
        ]);
    }

    private function tellPlatform(PlatformTicket $ticket, string $body): void
    {
        Notification::route('mail', $ticket->admin->email ?? $this->settings->get('support_email'))
            ->notify(new PlatformTicketNotice($ticket->number, "{$ticket->tenant->name}: {$ticket->subject}", $body, route('platform.tickets.show', $ticket), toPlatform: true));
    }
}
