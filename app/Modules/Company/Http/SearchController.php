<?php

namespace App\Modules\Company\Http;

use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentFilters;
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

        if ($request->user()->hasPermission('shipments.view')) {
            $results = $results->concat(ShipmentFilters::query(['q' => $term], $request->user())->latest('id')->limit(6)->get()
                ->map(fn (Shipment $s) => ['label' => $s->tracking_no, 'hint' => $s->receiver_name.', '.$s->receiver_city, 'url' => route('tenant.shipments.show', $s)]));
        }

        if ($request->user()->hasPermission('merchants.view')) {
            $results = $results->concat(Merchant::query()->visibleTo($request->user())->whereAny(['business_name', 'contact_name', 'code', 'phone'], 'like', $like)->orderBy('business_name')->limit(5)->get()
                ->map(fn (Merchant $m) => ['label' => $m->business_name, 'hint' => __('Merchant'), 'url' => route('tenant.merchants.show', $m)]));
        }

        if ($request->user()->hasPermission('branches.view')) {
            $results = $results->concat(Branch::query()->visibleTo($request->user())->whereAny(['name', 'code', 'city'], 'like', $like)->orderBy('name')->limit(5)->get()
                ->map(fn (Branch $b) => ['label' => $b->title(), 'hint' => __('Branch'), 'url' => route('tenant.branches.show', $b)]));
        }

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
