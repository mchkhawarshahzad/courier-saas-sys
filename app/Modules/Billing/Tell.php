<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Notifications\InvoiceNotice;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Notification;

/** Emails about money go to the owners, and to the address the company gave for its invoices. */
class Tell
{
    /** @param  'invoice'|'paid'|'overdue'|'declined'|'refunded'  $what */
    public static function owners(Tenant $tenant, string $what, PlatformInvoice $invoice, ?string $detail = null): void
    {
        $owners = User::query()->where('tenant_id', $tenant->id)->staff()->where('is_active', true)->whereHas('roles', fn ($q) => $q->where('key', Role::OWNER))->get();
        $notice = new InvoiceNotice($what, $tenant->name, $invoice->number, $invoice->due()->isPositive() ? $invoice->due()->format() : $invoice->money('total')->format(),
            $invoice->due_at->copy()->timezone($tenant->timezone)->format('j F Y'), $tenant->url("/app/subscription/invoices/{$invoice->ulid}"), $detail);

        Notification::send($owners, $notice);
        $extra = BillingProfile::of($tenant->id)->email;

        if ($extra !== null && ! $owners->contains(fn (User $u) => mb_strtolower($u->email) === mb_strtolower($extra))) {
            Notification::route('mail', $extra)->notify($notice);
        }
    }
}
