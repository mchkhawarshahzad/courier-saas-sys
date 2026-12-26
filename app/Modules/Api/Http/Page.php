<?php

namespace App\Modules\Api\Http;

use App\Core\Support\LocalTime;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Lists, newest first. The cursor holds its place while new rows arrive. */
class Page
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return ['limit' => ['nullable', 'integer', 'min:1', 'max:100'], 'cursor' => ['nullable', 'string', 'max:300']];
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  Closure(T): array<string, mixed>  $shape
     */
    public static function of(Builder $query, Request $request, Closure $shape): JsonResponse
    {
        $page = $query->reorder('id', 'desc')->cursorPaginate((int) $request->query('limit', '25'));

        return response()->json(['data' => array_map($shape, $page->items()), 'next_cursor' => $page->nextCursor()?->encode()]);
    }

    /** A day without a time means its start in the company's time zone. */
    public static function moment(string $given): Carbon
    {
        return Carbon::parse($given, LocalTime::timezone())->utc();
    }
}
