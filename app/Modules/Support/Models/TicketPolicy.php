<?php

namespace App\Modules\Support\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** How long an answer and a solution may take, in working minutes. */
class TicketPolicy extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    /** Until the company sets its own. */
    public const STANDARD = ['urgent' => [60, 480], 'high' => [240, 960], 'normal' => [480, 1440], 'low' => [960, 2880]];

    /** @return array<string, array{0: int, 1: int}> */
    public static function all_(): array
    {
        return [...self::STANDARD, ...self::query()->get()->mapWithKeys(fn (self $p) => [$p->priority => [(int) $p->answer_minutes, (int) $p->solve_minutes]])->all()];
    }
}
