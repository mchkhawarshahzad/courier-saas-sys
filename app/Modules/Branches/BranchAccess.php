<?php

namespace App\Modules\Branches;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which branches a person works with. Nobody sees a branch by accident: without
 * "all_branches.view" and without an assignment the answer is an empty list.
 * Held for one request.
 */
class BranchAccess
{
    /** @var array<int, list<int>|null> */
    private array $known = [];

    /** @return list<int>|null null means every branch */
    public function ids(User $user): ?array
    {
        if (! array_key_exists($user->id, $this->known)) {
            $this->known[$user->id] = $user->hasPermission('all_branches.view') ? null : $this->assigned($user);
        }

        return $this->known[$user->id];
    }

    public function sees(User $user, ?int $branchId): bool
    {
        $ids = $this->ids($user);

        return $ids === null || ($branchId !== null && in_array($branchId, $ids, true));
    }

    /** @return Collection<int, Branch> active branches this person may act for */
    public function workplaces(User $user): Collection
    {
        return Branch::query()->visibleTo($user)->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * Replaces a colleague's branches. A person can only hand out, or take away,
     * branches they see themselves.
     *
     * @param  array<string, string>  $scopes  branch ulid => "branch" or "region"
     */
    public function assign(User $actor, User $user, array $scopes): bool
    {
        $branches = Branch::query()->whereIn('ulid', array_keys($scopes))->get();
        $current = DB::table('branch_user')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->pluck('scope', 'branch_id')->all();
        $wanted = $branches->mapWithKeys(fn (Branch $b) => [$b->id => $scopes[$b->ulid] === 'region' ? 'region' : 'branch'])->all();
        ksort($current);
        ksort($wanted);

        if ($current === $wanted) {
            return false;
        }

        $changed = array_keys(array_diff_assoc($wanted, $current) + array_diff_assoc($current, $wanted));

        foreach ($changed as $id) {
            if (! $this->sees($actor, $id)) {
                throw new DomainRuleViolation(__('You can only assign branches you work with yourself.'));
            }

            // A region is every branch below, so the actor must see all of those too.
            if (($wanted[$id] ?? null) === 'region' && array_filter($this->below([$id]), fn ($b) => ! $this->sees($actor, $b))) {
                throw new DomainRuleViolation(__('You cannot assign a region with branches you do not see yourself.'));
            }
        }

        DB::table('branch_user')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->delete();
        DB::table('branch_user')->insert(array_map(
            fn (int $id, string $scope) => ['tenant_id' => $user->tenant_id, 'branch_id' => $id, 'user_id' => $user->id, 'scope' => $scope], array_keys($wanted), $wanted
        ));
        unset($this->known[$user->id]);

        return true;
    }

    /** @return list<int> */
    private function assigned(User $user): array
    {
        $rows = DB::table('branch_user')->where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->pluck('scope', 'branch_id');
        $regions = $rows->filter(fn ($scope) => $scope === 'region')->keys()->all();

        return array_values(array_unique([...$rows->keys()->all(), ...$this->below($regions)]));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> the branches below these, at any depth
     */
    public function below(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $children = Branch::query()->whereNotNull('parent_id')->toBase()->get(['id', 'parent_id'])->groupBy('parent_id');
        $found = [];

        while ($ids !== []) {
            $id = array_pop($ids);

            foreach ($children->get($id, []) as $child) {
                if (! in_array($child->id, $found, true)) {
                    $found[] = $child->id;
                    $ids[] = $child->id;
                }
            }
        }

        return $found;
    }
}
