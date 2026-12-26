<?php

namespace App\Modules\Finance;

use App\Core\Exceptions\DomainRuleViolation;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** One submitted form makes one record. A form sent twice gets the first record back, also when both arrive together. */
class Once
{
    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model  has an operation_id that is unique per company
     * @param  Closure(): T  $make
     * @return T
     */
    public static function make(string $model, string $operationId, Closure $make): Model
    {
        $find = fn () => $model::query()->where('operation_id', $operationId)->first();

        try {
            return DB::transaction(fn () => $find() ?? $make(), attempts: 3);
        } catch (DomainRuleViolation|UniqueConstraintViolationException $e) {
            // The other request may have finished while this one waited, and used up what this one wanted.
            return $find() ?? throw $e;
        }
    }
}
