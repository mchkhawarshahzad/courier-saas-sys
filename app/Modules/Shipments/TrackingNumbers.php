<?php

namespace App\Modules\Shipments;

use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Numbers from a pattern such as "KHI{YY}{SEQ:7}{CHECK}". The counter is raised
 * by one atomic statement and never reset, so two workers never get the same value.
 */
class TrackingNumbers
{
    public function __construct(private readonly TenantContext $context) {}

    /** Takes $count values in a row and returns the first. */
    public function reserve(string $scope, int $count): int
    {
        $tenantId = $this->context->idOrFail();
        $take = fn () => DB::update(
            'UPDATE tracking_sequences SET next_value = LAST_INSERT_ID(next_value) + ?, updated_at = ? WHERE tenant_id = ? AND scope = ?',
            [$count, now(), $tenantId, $scope]
        );

        if ($take() === 0) {
            DB::table('tracking_sequences')->insertOrIgnore(['tenant_id' => $tenantId, 'scope' => $scope, 'next_value' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $take();
        }

        return (int) DB::scalar('SELECT LAST_INSERT_ID()');
    }

    public static function format(string $pattern, int $sequence, string $branchCode, Carbon $date): string
    {
        $number = strtr($pattern, ['{YY}' => $date->format('y'), '{MM}' => $date->format('m'), '{BRANCH}' => $branchCode]);
        $number = preg_replace_callback('/\{SEQ:(\d+)\}/', fn ($m) => str_pad((string) $sequence, (int) $m[1], '0', STR_PAD_LEFT), $number);

        return str_replace('{CHECK}', self::checkDigit(str_replace('{CHECK}', '', $number)), $number);
    }

    /** Whether a pattern can be used: one counter of 4 to 12 digits, known parts only, and a result that fits a barcode. */
    public static function isValidPattern(string $pattern): bool
    {
        $rest = preg_replace(['/\{SEQ:([4-9]|1[0-2])\}/', '/\{(YY|MM|BRANCH|CHECK)\}/'], '', $pattern);

        return preg_match_all('/\{SEQ:/', $pattern) === 1
            && preg_match('/^[A-Z0-9-]{0,12}\z/', (string) $rest) === 1
            && substr_count($pattern, '{CHECK}') <= 1
            && strlen(self::format($pattern, 1, 'XXXXXXXXXXXX', Carbon::now())) <= 34;
    }

    /** Luhn, with letters counted as 10 to 35. Catches any single mistyped digit. */
    public static function checkDigit(string $value): string
    {
        $digits = '';

        foreach (str_split(strtoupper(str_replace('-', '', $value))) as $char) {
            $digits .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }

        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $i => $digit) {
            $n = (int) $digit * ($i % 2 === 0 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }

        return (string) ((10 - $sum % 10) % 10);
    }
}
