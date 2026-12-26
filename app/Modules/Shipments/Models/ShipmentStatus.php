<?php

namespace App\Modules\Shipments\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property StatusCategory $category */
class ShipmentStatus extends Model
{
    use BelongsToTenant, HasPublicId;

    /** Permissions a company can put on a status. */
    public const PERMISSIONS = ['shipments.handle', 'shipments.deliver', 'shipments.exceptions', 'shipments.cancel'];

    protected $guarded = [];

    protected $casts = ['category' => StatusCategory::class, 'is_public' => 'boolean', 'needs_remarks' => 'boolean', 'is_system' => 'boolean'];
}
