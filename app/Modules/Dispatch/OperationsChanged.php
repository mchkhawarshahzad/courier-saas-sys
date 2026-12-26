<?php

namespace App\Modules\Dispatch;

use App\Tenancy\TenantContext;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\DB;

/**
 * Tells open pages that something changed. It carries no data: each page asks the
 * server again, so what a person may see is checked in one place.
 */
class OperationsChanged implements ShouldBroadcastNow
{
    public function __construct(private readonly string $tenant, public readonly string $what) {}

    /** After commit, and never a reason for the work itself to fail. */
    public static function announce(string $what): void
    {
        $tenant = app(TenantContext::class)->tenantOrFail()->ulid;
        DB::afterCommit(fn () => rescue(function () use ($tenant, $what) {
            // Not broadcast(): what it returns sends only when it is thrown away, outside of this guard.
            event(new self($tenant, $what));
        }));
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::channel($this->tenant));
    }

    public function broadcastAs(): string
    {
        return 'changed';
    }

    public static function channel(string $tenant): string
    {
        return "tenants.{$tenant}.operations";
    }
}
