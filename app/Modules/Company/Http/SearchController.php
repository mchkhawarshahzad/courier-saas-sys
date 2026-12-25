<?php

namespace App\Modules\Company\Http;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Record matches for the quick search box. Each group needs its own view permission. */
class SearchController
{
    public function __invoke(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));

        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $results = collect();

        if ($request->user()->hasPermission('users.view')) {
            $results = $results->concat(User::query()->staff()->whereAny(['name', 'email', 'phone'], 'like', $like)->orderBy('name')->limit(6)->get()
                ->map(fn (User $u) => ['label' => $u->name, 'hint' => $u->email, 'url' => route('tenant.staff.edit', $u)]));
        }

        if ($request->user()->hasPermission('roles.view')) {
            $results = $results->concat(Role::query()->where('name', 'like', $like)->where('audience', 'staff')->orderBy('name')->limit(4)->get()
                ->map(fn (Role $r) => ['label' => $r->name, 'hint' => __('Role'), 'url' => route('tenant.roles.edit', $r)]));
        }

        return response()->json($results->values());
    }
}
