<?php

namespace App\Core\Support;

use App\Modules\Dispatch\OperationsChanged;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Where a browser finds the live connection. Without one, pages ask again every few seconds. */
class LiveUpdates
{
    public static function enabled(): bool
    {
        return config('broadcasting.default') === 'reverb' && filled(config('broadcasting.connections.reverb.key'));
    }

    /** @return array<string, mixed>|null */
    public static function settings(): ?array
    {
        return self::enabled() ? [
            'key' => config('broadcasting.connections.reverb.key'), 'path' => config('platform.live.path'), 'port' => config('platform.live.port'),
            'channel' => OperationsChanged::channel(app(TenantContext::class)->tenantOrFail()->ulid), 'auth' => route('tenant.live.auth'),
        ] : null;
    }

    /** Socket addresses for the content security policy. "self" does not cover sockets in every browser. */
    public static function sources(Request $request): string
    {
        if (! self::enabled()) {
            return '';
        }

        $port = config('platform.live.port');
        $host = $port ? $request->getHost().':'.$port : $request->getHttpHost();

        return "ws://{$host} wss://{$host}";
    }
}
