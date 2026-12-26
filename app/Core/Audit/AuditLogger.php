<?php

namespace App\Core\Audit;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

class AuditLogger
{
    private const REDACTED = ['password', 'remember_token', 'token', 'token_hash', 'secret', 'two_factor_secret', 'two_factor_codes'];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function record(
        string $action,
        string $description,
        ?Model $subject = null,
        array $old = [],
        array $new = [],
        ?Tenant $tenant = null,
        User|PlatformAdmin|null $actor = null,
    ): AuditLog {
        $actor ??= $this->currentActor();
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AuditLog::create([
            'tenant_id' => $this->context->id() ?? $tenant?->id,
            ...$this->describeActor($actor),
            'action' => $action,
            'description' => $description,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'old_values' => $this->clean($old),
            'new_values' => $this->clean($new),
            'ip_address' => $request?->ip(),
            'user_agent' => mb_substr((string) $request?->userAgent(), 0, 255) ?: null,
        ]);
    }

    /** Records only the attributes that a save() actually changed. */
    public function recordChanges(string $action, string $description, Model $model, ?Tenant $tenant = null): ?AuditLog
    {
        $new = Arr::except($model->getChanges(), ['updated_at']);

        if ($new === []) {
            return null;
        }

        return $this->record($action, $description, $model, Arr::only($model->getPrevious(), array_keys($new)), $new, $tenant);
    }

    private function currentActor(): User|PlatformAdmin|null
    {
        $guard = $this->context->isPlatform() ? 'platform' : 'web';

        /** @var User|PlatformAdmin|null */
        return Auth::guard($guard)->user();
    }

    /** @return array<string, mixed> */
    private function describeActor(User|PlatformAdmin|null $actor): array
    {
        return match (true) {
            $actor instanceof PlatformAdmin => ['actor_type' => 'platform_admin', 'actor_id' => $actor->id, 'actor_name' => $actor->name],
            $actor instanceof User && $actor->isSupport() => [
                'actor_type' => 'support',
                'actor_id' => $actor->platform_admin_id,
                'actor_name' => $actor->name,
                'support_grant_id' => session('support_grant_id'),
            ],
            $actor instanceof User => ['actor_type' => 'user', 'actor_id' => $actor->id, 'actor_name' => $actor->name],
            default => ['actor_type' => 'system', 'actor_id' => null, 'actor_name' => 'System'],
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|null
     */
    private function clean(array $values): ?array
    {
        foreach (array_intersect(array_keys($values), self::REDACTED) as $key) {
            $values[$key] = '[hidden]';
        }

        return $values ?: null;
    }
}
