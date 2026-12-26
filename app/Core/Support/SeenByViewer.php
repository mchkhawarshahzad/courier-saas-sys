<?php

namespace App\Core\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Auth;

/** A public id, and more: in an address, a record exists only for people who may see it. The model has a scopeVisibleTo. */
trait SeenByViewer
{
    use HasPublicId {
        resolveRouteBindingQuery as private byPublicId;
    }

    /**
     * @param  mixed  $query
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $query = $this->byPublicId($query, $value, $field);
        $user = Auth::guard('web')->user();

        if ($user instanceof User) {
            $this->scopeVisibleTo($query, $user);

            return $query;
        }

        return $query->whereRaw('0 = 1');
    }
}
