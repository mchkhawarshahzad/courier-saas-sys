<?php

namespace App\Modules\Carriers\Adapters;

use App\Modules\Carriers\CarrierAdapter;
use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Tenancy\TenantContext;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/** What the large carriers have in common: a test and a live system, tokens, short fields, labels as pictures. */
abstract class Worldwide extends CarrierAdapter
{
    public const UNTRIED = true;

    protected const SYSTEM = ['Which system', false, true, 'A key for one does not work in the other. What is booked in the test system is not carried.', ['test' => 'Test', 'live' => 'Live']];

    /** Their addresses are written here, nobody enters them. A booking can take its time. */
    protected function http(string $url): PendingRequest
    {
        return Http::timeout(45)->connectTimeout(5)->withOptions(['allow_redirects' => false]);
    }

    protected function live(CarrierAccount $account): bool
    {
        return $account->credentials['system'] === 'live';
    }

    /**
     * A sign-in lasts some time, so it is kept, encrypted. It is asked for before anything is booked: if it fails, nothing is.
     *
     * @param  callable(): array{0: string, 1: int}  $ask  token and seconds
     */
    protected function token(CarrierAccount $account, callable $ask): string
    {
        $key = "carrier-token:{$account->id}:".hash('sha256', (string) json_encode($account->credentials));
        $known = Cache::get($key);

        if (is_string($known)) {
            return Crypt::decryptString($known);
        }

        [$token, $seconds] = $ask();

        if ($token === '') {
            throw new CarrierError(__('The carrier did not let us sign in.'));
        }

        Cache::put($key, Crypt::encryptString($token), max(30, $seconds - 120));

        return $token;
    }

    /**
     * What happens before the booking itself. Nothing was booked yet, so an outage here is a clear no.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    protected function before(callable $do): mixed
    {
        try {
            return $do();
        } catch (CarrierError $e) {
            throw new CarrierError($e->getMessage());
        }
    }

    protected function now(): Carbon
    {
        return Carbon::now(app(TenantContext::class)->tenantOrFail()->timezone);
    }

    protected function short(?string $text, int $most): string
    {
        return trim(mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $text)), 0, $most));
    }

    /**
     * @param  array<string, mixed>  $place
     * @return list<string> the street in lines the carrier can print
     */
    protected function lines(array $place, int $most, int $count = 3): array
    {
        $lines = explode("\n", wordwrap($this->short(($place['line1'] ?? '').' '.($place['line2'] ?? ''), $most * $count), $most, "\n", true));

        return array_slice(array_map(trim(...), $lines), 0, $count);
    }

    /** @param  array<string, mixed>  $place */
    protected function company(array $place): string
    {
        return $place['company'] ?? $place['name'] ?? '';
    }

    /** @param  array<string, mixed>  $parcel */
    protected function contents(array $parcel, int $most = 35): string
    {
        $words = array_filter([...array_column($parcel['customs']['items'] ?? [], 'description'), ...array_column($parcel['pieces'], 'contents')]);

        return $this->short(implode(', ', array_unique($words)), $most) ?: 'Parcel';
    }

    /** @param  array<string, mixed>  $parcel */
    protected function weight(array $parcel): float
    {
        return round(array_sum(array_map(floatval(...), array_column($parcel['pieces'], 'weight'))), 3);
    }

    /**
     * @param  array<string, mixed>  $piece
     * @return array{length: int, width: int, height: int}|null whole centimetres, rounded up as carriers do
     */
    protected function size(array $piece): ?array
    {
        return isset($piece['length'], $piece['width'], $piece['height']) ? ['length' => (int) ceil((float) $piece['length']), 'width' => (int) ceil((float) $piece['width']), 'height' => (int) ceil((float) $piece['height'])] : null;
    }

    /** @param  array<string, mixed>  $parcel */
    protected function customsValue(array $parcel): string
    {
        return array_reduce($parcel['customs']['items'], fn (string $sum, array $i) => bcadd($sum, bcmul((string) $i['quantity'], (string) $i['unit_value'], 4), 2), '0');
    }

    /** @param  array<string, mixed>  $place  a code such as TX or 44; written names are for people */
    protected function region(array $place, int $most = 3): ?string
    {
        $state = trim($place['state'] ?? '');

        return $state !== '' && mb_strlen($state) <= $most ? mb_strtoupper($state) : null;
    }

    /** @return array{0: Carbon, 1: Carbon} from when until when the driver can come */
    protected function window(string $day): array
    {
        $now = $this->now();
        $ready = $now->copy()->setDateFrom(Carbon::parse($day))->setTime(10, 0);
        $ready = $ready->max($now->copy()->addMinutes(30)->startOfMinute());
        $close = $ready->copy()->setTime(17, 0)->max($ready->copy()->addHours(2));

        if (! $close->isSameDay($ready)) {
            throw new CarrierError(__('It is too late for a pickup on this day.'));
        }

        return [$ready, $close];
    }

    /**
     * Words of the carrier as groups of ours. A parcel that was on its way back is not delivered but returned, and
     * a shipment is delivered only when all of its pieces are.
     *
     * @param  list<array{at: string, code: string, words: string, place: string|null}>  $seen
     * @param  array<string, string>  $groups  code of the carrier => group
     * @return array{status: string, group: string|null, events: list<array{at: string, words: string, group: string|null, place: string|null, recipient?: string|null}>}
     */
    protected function told(array $seen, array $groups, bool $complete = true, ?string $recipient = null): array
    {
        usort($seen, fn ($a, $b) => Carbon::parse($a['at']) <=> Carbon::parse($b['at']));
        $back = false;
        $events = [];

        foreach ($seen as $e) {
            $group = $groups[$e['code']] ?? null;
            $back = $back || $group === 'returning';
            $group = $group === 'delivered' ? (! $complete ? null : ($back ? 'returned' : 'delivered')) : $group;
            $events[] = ['at' => $e['at'], 'words' => $e['words'] !== '' ? $e['words'] : $e['code'], 'group' => $group, 'place' => $e['place'], ...($group === 'delivered' ? ['recipient' => $recipient] : [])];
        }

        $last = end($events);

        return ['status' => $last['words'] ?? '', 'group' => $last['group'] ?? null, 'events' => $events];
    }

    /**
     * A number that is new is not known to the tracking for some hours. That is no fault.
     *
     * @return array{status: string, group: null, events: array{}}
     */
    protected function unseen(): array
    {
        return ['status' => '', 'group' => null, 'events' => []];
    }

    /**
     * The parcel is booked, so a label that cannot be read must not look like a refusal.
     *
     * @param  list<string>  $pictures
     * @return array{label?: string}
     */
    protected function paper(array $pictures): array
    {
        try {
            return $pictures === [] ? [] : ['label' => $this->labels($pictures)];
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** @param  list<string>  $pictures  one label each, on paper of 100 by 150 mm */
    protected function labels(array $pictures): string
    {
        $pages = '';

        foreach ($pictures as $bytes) {
            $image = @imagecreatefromstring($bytes);

            if ($image === false) {
                throw new CarrierError(__('The label of the carrier could not be read.'));
            }

            if (imagesx($image) > imagesy($image)) {
                $image = imagerotate($image, 270, (int) imagecolorallocate($image, 255, 255, 255)) ?: $image;
            }

            ob_start();
            imagepng($image);
            $pages .= '<div class="p"><img src="data:image/png;base64,'.base64_encode((string) ob_get_clean()).'"></div>';
        }

        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'tempDir' => sys_get_temp_dir()]));
        $pdf->setPaper([0, 0, 288, 432]);
        $pdf->loadHtml('<style>@page{margin:0}body{margin:0}.p{page-break-after:always;text-align:center}.p:last-child{page-break-after:auto}img{width:284pt;max-height:428pt}</style>'.$pages);
        $pdf->render();

        return (string) $pdf->output();
    }
}
