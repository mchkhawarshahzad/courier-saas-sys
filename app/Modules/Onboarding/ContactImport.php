<?php

namespace App\Modules\Onboarding;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Import\ImportColumns;
use App\Modules\Shipments\Import\ImportFile;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Brings merchants and customers over from another system. A file is taken as a whole or not at all. */
class ContactImport
{
    public const MAX_ROWS = 2000;

    /** kind => column => [required, what to write] */
    public const COLUMNS = [
        'merchants' => [
            'business_name' => [true, ''], 'contact_name' => [true, ''], 'phone' => [true, 'With country code'], 'email' => [false, ''], 'line1' => [true, 'Street and number'], 'line2' => [false, ''],
            'city' => [true, ''], 'state' => [false, ''], 'postal_code' => [false, ''], 'country' => [false, 'Two letters, such as AE. Empty means your own country'],
            'tax_number' => [false, ''], 'billing_type' => [false, 'cash or account. Empty means cash'], 'notes' => [false, ''],
        ],
        'customers' => ['name' => [true, ''], 'email' => [true, 'They choose a password with "Forgot password" on your website'], 'phone' => [false, 'With country code']],
    ];

    public function __construct(private readonly TenantContext $context, private readonly MerchantManager $merchants, private readonly AuditLogger $audit) {}

    /** @return array{added: int, known: int, problems: list<string>} */
    public function run(User $actor, string $kind, UploadedFile $file): array
    {
        [$rows, $problems] = $this->read($kind, $file);

        if ($problems !== []) {
            return ['added' => 0, 'known' => 0, 'problems' => $problems];
        }

        // Uploading the same file twice adds nobody twice.
        return DB::transaction(function () use ($actor, $kind, $rows) {
            $this->context->tenantOrFail()->newQuery()->whereKey($this->context->idOrFail())->lockForUpdate()->first();
            $known = $this->known($kind);
            $added = 0;

            foreach ($rows as $row) {
                $key = $this->key($kind, $row);

                if (isset($known[$key])) {
                    continue;
                }

                $known[$key] = true;
                $added++;
                $kind === 'merchants' ? $this->merchants->create($actor, $row) : User::create(['type' => UserType::Customer, ...$row]);
            }

            $this->audit->record("{$kind}.imported", "Imported {$added} {$kind} from a file", null, [], ['added' => $added, 'known' => count($rows) - $added]);

            return ['added' => $added, 'known' => count($rows) - $added, 'problems' => []];
        });
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<string>} */
    private function read(string $kind, UploadedFile $file): array
    {
        $headers = null;
        $rows = $problems = [];
        $rules = $this->rules($kind);

        foreach (ImportFile::table($file->getRealPath(), strtolower($file->getClientOriginalExtension()) === 'xlsx') as $number => $cells) {
            if ($headers === null) {
                $headers = array_map(ImportColumns::header(...), $cells);
                $missing = array_diff(array_keys(array_filter(self::COLUMNS[$kind], fn ($c) => $c[0])), $headers);

                if ($missing !== []) {
                    throw new DomainRuleViolation(__('These columns are missing: :columns.', ['columns' => implode(', ', $missing)]));
                }

                continue;
            }

            if (count($rows) === self::MAX_ROWS) {
                throw new DomainRuleViolation(__('A file can have up to :count rows. Split it into several files.', ['count' => number_format(self::MAX_ROWS)]));
            }

            $row = array_fill_keys(array_keys(self::COLUMNS[$kind]), null);

            foreach ($headers as $i => $header) {
                if (array_key_exists($header, $row) && ($cells[$i] ?? '') !== '') {
                    $row[$header] = $cells[$i];
                }
            }

            if ($kind === 'merchants') {
                $row['country'] = strtoupper($row['country'] ?? $this->context->tenantOrFail()->country);
                $row['billing_type'] = strtolower($row['billing_type'] ?? 'cash');
            }

            $row['email'] = $row['email'] === null ? null : mb_strtolower($row['email']);
            $rows[] = $row;

            foreach (Validator::make($row, $rules, ['regex' => __('The :attribute is not valid.')])->errors()->all() as $error) {
                $problems[] = __('Row :row', ['row' => $number]).': '.$error;
            }

            if (count($problems) >= 20) {
                break;
            }
        }

        return [$rows, $problems];
    }

    /** @return array<string, mixed> */
    private function rules(string $kind): array
    {
        $phone = BookingRules::contact()['phone'];

        return $kind === 'customers'
            ? ['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email:rfc', 'max:191'], 'phone' => array_map(fn ($r) => $r === 'required' ? 'nullable' : $r, $phone)]
            : [
                'business_name' => ['required', 'string', 'max:160'], 'contact_name' => ['required', 'string', 'max:120'], ...collect(BookingRules::contact())->except(['name', 'company'])->all(),
                'country' => ['required', Rule::in(array_keys(Regions::countries()))], 'tax_number' => ['nullable', 'string', 'max:60'], 'billing_type' => ['required', Rule::in(array_keys(Merchant::BILLING))], 'notes' => ['nullable', 'string', 'max:2000'],
            ];
    }

    /** @return array<string, true> */
    private function known(string $kind): array
    {
        $rows = $kind === 'merchants' ? Merchant::query()->get(['business_name', 'phone', 'city']) : User::query()->where('type', UserType::Customer)->get(['email']);
        $known = [];

        foreach ($rows as $row) {
            $known[$this->key($kind, $row->getAttributes())] = true;
        }

        return $known;
    }

    /** @param  array<string, mixed>  $row */
    private function key(string $kind, array $row): string
    {
        return $kind === 'merchants' ? mb_strtolower($row['business_name']).'|'.preg_replace('/\D/', '', (string) $row['phone']) : (string) $row['email'];
    }
}
