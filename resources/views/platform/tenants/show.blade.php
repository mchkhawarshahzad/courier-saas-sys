@php
    use App\Tenancy\Enums\TenantStatus;
    use App\Modules\Billing\Enums\SubscriptionStatus;
    $status = $tenant->status;
@endphp
<x-layouts.panel :title="$tenant->name">
    <x-page-head :title="$tenant->name" :back="route('platform.tenants.index')" back-label="Companies">
        <x-slot:meta><div class="d-flex flex-wrap gap-2 align-items-center mt-2"><x-tag :tone="$status->tone()">{{ $status->label() }}</x-tag>@if ($subscription)<x-tag :tone="$subscription->status->tone()">Subscription: {{ strtolower($subscription->status->label()) }}</x-tag>@endif @if ($tenant->primaryDomain)<a class="mono" href="{{ $tenant->url('/app') }}">{{ $tenant->primaryDomain->host }}</a>@endif</div></x-slot:meta>
        @if ($status === TenantStatus::Pending)
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#approve">Approve</button>
            <button class="btn btn-bad" data-bs-toggle="modal" data-bs-target="#reject">Reject</button>
        @elseif ($status === TenantStatus::Active)
            <button class="btn btn-plain" data-bs-toggle="modal" data-bs-target="#support">Request support access</button>
            <button class="btn btn-bad" data-bs-toggle="modal" data-bs-target="#suspend">Suspend</button>
        @elseif ($status === TenantStatus::Suspended)
            <form method="post" action="{{ route('platform.tenants.status', $tenant) }}" data-confirm="Reactivate {{ $tenant->name }}?" data-confirm-text="Its team can sign in again at once." data-confirm-button="Reactivate">@csrf<input type="hidden" name="action" value="reactivate"><button class="btn btn-primary">Reactivate</button></form>
            <button class="btn btn-bad" data-bs-toggle="modal" data-bs-target="#terminate">Terminate</button>
        @elseif ($purgeFrom?->isPast() && ! $tenant->purged_at)
            <button class="btn btn-bad" data-bs-toggle="modal" data-bs-target="#purge">Delete all data</button>
        @endif
    </x-page-head>

    @if ($tenant->purged_at)<div class="notice info mb-3"><i class="bi bi-trash3" aria-hidden="true"></i><p>All data of this company was deleted on @time($tenant->purged_at, 'j M Y'). What the platform billed and was paid is still here.</p></div>
    @elseif ($purgeFrom?->isFuture())<div class="notice info mb-3"><i class="bi bi-clock-history" aria-hidden="true"></i><p>The data of this company is kept. It can be deleted from @time($purgeFrom, 'j M Y').</p></div>@endif
    @if ($tenant->status_reason)<div class="notice warn mb-3"><i class="bi bi-info-circle" aria-hidden="true"></i><p><strong>Reason:</strong> {{ $tenant->status_reason }}</p></div>@endif

    <div class="split">
        <div class="stack">
            @if ($subscription)
            <section class="panel">
                <div class="panel-head"><h2>Subscription</h2>
                    @if ($status !== TenantStatus::Terminated)<div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#renew">{{ $subscription->status === SubscriptionStatus::Trialing ? 'Activate' : 'Record renewal' }}</button>
                        <button class="btn btn-sm btn-plain" data-bs-toggle="modal" data-bs-target="#change">Change plan</button>
                        @if ($subscription->status === SubscriptionStatus::Trialing)<button class="btn btn-sm btn-plain" data-bs-toggle="modal" data-bs-target="#extend">Extend trial</button>@endif
                        @if ($subscription->cancel_at_period_end)
                            <form method="post" action="{{ route('platform.tenants.subscription', $tenant) }}">@csrf<input type="hidden" name="action" value="keep"><button class="btn btn-sm btn-plain">Withdraw cancellation</button></form>
                        @elseif ($subscription->status->givesAccess())<button class="btn btn-sm btn-bad" data-bs-toggle="modal" data-bs-target="#cancel">Cancel</button>@endif
                    </div>@endif</div>
                <div class="panel-body">
                    @if ($subscription->cancel_at_period_end)<div class="notice warn mb-3"><i class="bi bi-calendar-x" aria-hidden="true"></i><p>Ends on @time($subscription->current_period_end, 'j F Y') and will not renew.</p></div>@endif
                    <dl class="facts">
                        <dt>Plan</dt><dd>{{ $subscription->plan->name }}</dd>
                        <dt>Price</dt><dd class="num">{{ $subscription->price() }} per {{ $subscription->billing_interval->per() }}</dd>
                        @if ($subscription->nextPlan)<dt>Next period</dt><dd>{{ $subscription->nextPlan->name }}, {{ $subscription->nextPrice() }} per {{ $subscription->nextInterval()->per() }}</dd>@endif
                        <dt>Current period</dt><dd class="num">@time($subscription->current_period_start, 'j M Y') – @time($subscription->current_period_end, 'j M Y')</dd>
                        @if ($subscription->status === SubscriptionStatus::Trialing)<dt>Trial ends</dt><dd class="num">@time($subscription->trial_ends_at)</dd>@endif
                        @if ($subscription->status === SubscriptionStatus::Grace)<dt>Grace ends</dt><dd class="num">@time($subscription->grace_ends_at)</dd>@endif
                        @if ($subscription->ended_at)<dt>Ended</dt><dd class="num">@time($subscription->ended_at)</dd>@endif
                    </dl>
                </div>
                <div class="panel-head border-top"><h3 class="m-0">History</h3></div>
                <table class="table table-stack fit"><thead><tr><th scope="col">Event</th><th scope="col">Plan</th><th scope="col">Paid until</th><th scope="col">Reference</th><th scope="col">By</th><th scope="col">When</th></tr></thead><tbody>
                    @foreach ($events as $event)<tr><td class="wide">{{ ucfirst(str_replace('_', ' ', $event->event)) }}@if ($event->note)<div class="soft small">{{ $event->note }}</div>@endif</td>
                        <td data-label="Plan"><span>{{ $event->plan->name }}<span class="soft small d-block num">{{ $event->price() }}</span></span></td><td data-label="Paid until" class="num">@time($event->period_end, 'j M Y')</td><td data-label="Reference" class="mono">{{ $event->reference ?? '–' }}</td><td data-label="By">{{ $event->actor_name }}</td><td data-label="When" class="num">@time($event->created_at, 'j M Y')</td></tr>@endforeach
                </tbody></table>
            </section>
            @include('platform.tenants._billing')
            <section class="panel">
                <div class="panel-head"><h2>Limits</h2></div>
                <table class="table table-stack fit"><thead><tr><th scope="col">Feature</th><th scope="col" class="end">Included</th><th scope="col" class="end">In use</th><th scope="col">Source</th><th scope="col"><span class="visually-hidden">Change</span></th></tr></thead><tbody>
                    @foreach ($features as $key => $f)
                        <tr><td>{{ $f['label'] }}@if ($f['phase'])<div class="soft small">Enforced from phase {{ $f['phase'] }}</div>@endif</td>
                            <td data-label="Included" class="end num">{{ \App\Modules\Billing\FeatureCatalogue::describe($key, $f['value']) }}</td>
                            <td data-label="In use" class="end num">{{ $f['used'] === null ? '–' : number_format($f['used']) }}</td>
                            <td data-label="Source">@if (! $f['override'] && $f['extra'])<span class="soft">Plan and add-ons</span>@elseif ($f['override'])<span><x-tag tone="info">Set for this company</x-tag><span class="soft small d-block">{{ $f['override']->reason }}@if ($f['override']->expires_at) · until @time($f['override']->expires_at, 'j M Y')@endif</span></span>@else<span class="soft">Plan</span>@endif</td>
                            <td class="end"><button class="btn btn-sm btn-plain" data-bs-toggle="modal" data-bs-target="#limit-{{ $key }}">Change<span class="visually-hidden"> {{ $f['label'] }}</span></button></td></tr>
                    @endforeach</tbody></table>
            </section>
            @else
            <section class="panel"><div class="panel-head"><h2>Subscription</h2></div><x-empty icon="credit-card" title="No subscription yet"><p>@if ($tenant->requestedPlan) They asked for {{ $tenant->requestedPlan->name }}, billed {{ $tenant->requested_interval === 'annual' ? 'annually' : 'monthly' }}. @endif {{ $status === TenantStatus::Pending ? 'It starts when you approve the company.' : '' }}</p></x-empty></section>
            @endif
        </div>
        <div class="stack">
            <section class="panel"><div class="panel-head"><h2>Company</h2></div><div class="panel-body"><dl class="facts">
                <dt>Email</dt><dd><a href="mailto:{{ $tenant->email }}">{{ $tenant->email }}</a></dd>
                <dt>Phone</dt><dd>{{ $tenant->phone ?? '–' }}</dd>
                <dt>Address</dt><dd>{{ collect([$tenant->address, $tenant->city, \App\Core\Support\Regions::countries()[$tenant->country] ?? $tenant->country])->filter()->join(', ') }}</dd>
                <dt>Currency</dt><dd>{{ $tenant->currency }}</dd><dt>Time zone</dt><dd>{{ $tenant->timezone }}</dd>
                <dt>Signed up</dt><dd>@time($tenant->created_at, 'j M Y')</dd><dt>Setup</dt><dd>{{ $tenant->onboarded_at ? 'Complete' : 'Not finished' }}</dd></dl>
                <h3 class="mt-4">Owners</h3>
                <ul class="list-unstyled m-0">@foreach ($owners as $owner)<li>{{ $owner->name }}<div class="soft small">{{ $owner->email }} · {{ $owner->hasPassword() ? ($owner->last_login_at ? 'last seen '.$owner->last_login_at->diffForHumans() : 'joined') : 'has not chosen a password' }}</div></li>@endforeach</ul>
            </div></section>
            <section class="panel"><div class="panel-head"><h2>Support access</h2></div>
                @if ($grants->isEmpty())<x-empty icon="life-preserver" title="No requests"><p>Nobody from the platform can enter this company without its approval.</p></x-empty>
                @else<ul class="log">@foreach ($grants as $grant)<li><div>{{ $grant->admin->name }}<div class="soft small">{{ $grant->levelLabel() }} · {{ $grant->requested_minutes }} minutes · {{ $grant->reason }}</div>
                    @if ($grant->isUsable() && $grant->platform_admin_id === auth('platform')->id())<form class="mt-2" method="post" action="{{ route('platform.support.enter', $grant) }}">@csrf<button class="btn btn-sm btn-primary">Enter</button></form>@endif</div>
                    <span><x-tag :tone="$grant->tone()">{{ ucfirst($grant->currentStatus()) }}</x-tag></span></li>@endforeach</ul>@endif</section>
            <section class="panel"><div class="panel-head"><h2>Activity</h2></div><x-activity :logs="$activity" /></section>
        </div>
    </div>

    @if ($status === TenantStatus::Pending)
        <x-modal id="approve" :title="'Approve '.$tenant->name">
            @if ($plans->isEmpty())<p>Create a plan first.</p><a class="btn btn-primary" href="{{ route('platform.plans.create') }}">New plan</a>@else
            <x-form :action="route('platform.tenants.status', $tenant)" scope="approve"><input type="hidden" name="action" value="approve">
                <x-plan-terms :plans="$plans" :plan="$tenant->requestedPlan?->is_active ? $tenant->requestedPlan->ulid : null" :interval="$suggested?->billing_interval->value ?? 'monthly'" :currency="$suggested?->currency" :amount="$suggested?->amount" />
                <x-switch name="trial" label="Start with the plan's free trial" :checked="true" />
                <p class="soft">The owner is emailed a link to choose a password.</p>
                <button class="btn btn-primary" type="submit">Approve company</button></x-form>@endif</x-modal>
        <x-modal id="reject" :title="'Reject '.$tenant->name"><x-form :action="route('platform.tenants.status', $tenant)" scope="reject"><input type="hidden" name="action" value="reject">
            <x-field name="reason" type="textarea" label="Reason" hint="Sent to the applicant. This cannot be undone." /><button class="btn btn-bad" type="submit">Reject sign-up</button></x-form></x-modal>
    @elseif ($status === TenantStatus::Active)
        <x-modal id="suspend" :title="'Suspend '.$tenant->name"><x-form :action="route('platform.tenants.status', $tenant)" scope="suspend"><input type="hidden" name="action" value="suspend">
            <p>Everyone is locked out on their next click. Data is kept, and you can reactivate at any time.</p>
            <x-field name="reason" type="textarea" label="Reason" hint="Sent to the owners." /><button class="btn btn-bad" type="submit">Suspend company</button></x-form></x-modal>
        <x-modal id="support" title="Request support access"><x-form :action="route('platform.support.request', $tenant)" scope="support">
            <x-field name="access_level" label="Access" :options="\App\Modules\Platform\Models\SupportAccessGrant::LEVELS" value="read_only" hint="Full access can change settings, but never accounts, roles or permissions." />
            <x-field name="minutes" label="Duration" :options="collect(config('platform.support_access_minutes'))->mapWithKeys(fn ($m) => [$m => $m < 60 ? $m.' minutes' : ($m / 60).' '.Str::plural('hour', $m / 60)])" value="60" />
            <x-field name="reason" type="textarea" label="Reason" hint="The company sees this before deciding." /><button class="btn btn-primary" type="submit">Send request</button></x-form></x-modal>
    @elseif ($status === TenantStatus::Suspended)
        <x-modal id="terminate" :title="'Terminate '.$tenant->name"><x-form :action="route('platform.tenants.status', $tenant)" scope="terminate"><input type="hidden" name="action" value="terminate">
            <div class="notice bad mb-3"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><p>This cannot be undone. The subscription ends now and the address stops working. Data is kept but nobody at the company can reach it.</p></div>
            <x-field name="reason" type="textarea" label="Reason" hint="Sent to the owners." /><x-field name="confirm" :label="'Type '.$tenant->slug.' to confirm'" autocomplete="off" /><button class="btn btn-bad" type="submit">Terminate company</button></x-form></x-modal>
    @elseif ($purgeFrom?->isPast() && ! $tenant->purged_at)
        <x-modal id="purge" :title="'Delete all data of '.$tenant->name"><x-form :action="route('platform.tenants.purge', $tenant)" method="delete" scope="purge">
            <div class="notice bad mb-3"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i><p>Shipments, accounts, books and files are deleted for good. Only your own invoices, payments and costs stay. Backups lose it as they expire.</p></div>
            <x-field name="confirm" :label="'Type '.$tenant->slug.' to confirm'" autocomplete="off" /><button class="btn btn-bad" type="submit">Delete all data</button></x-form></x-modal>
    @endif

    @if ($subscription)
        @include('platform.tenants._billing-forms')
        <x-modal id="renew" :title="$subscription->status === SubscriptionStatus::Trialing ? 'Activate subscription' : 'Record renewal'"><x-form :action="route('platform.tenants.subscription', $tenant)" scope="renew"><input type="hidden" name="action" value="renew"><input type="hidden" name="expected_period_end" value="{{ $subscription->current_period_end->toIso8601String() }}">
            @php $from = in_array($subscription->status, SubscriptionStatus::paying(), true) ? $subscription->current_period_end : now(); @endphp
            <p>For one period of {{ $subscription->nextPlan->name ?? $subscription->plan->name }} at <strong class="num">{{ $subscription->nextPrice() }}</strong>, from @time($from, 'j M Y') to @time($subscription->nextInterval()->advance($from), 'j M Y'). Discounts, tax and credit are worked out on its invoice, and this records what is left to pay.</p>
            <x-field name="method" label="How" :options="['bank' => 'Bank transfer', 'cash' => 'Cash', 'other' => 'Other']" /><x-field name="reference" label="Payment reference" hint="Bank transfer, receipt or contract number." /><button class="btn btn-primary" type="submit">Record payment</button></x-form></x-modal>
        <x-modal id="change" title="Change plan"><x-form :action="route('platform.tenants.subscription', $tenant)" scope="change"><input type="hidden" name="action" value="change">
            <p>New limits and price apply now.</p>
            <x-plan-terms :plans="$plans" :plan="$subscription->plan->ulid" :interval="$subscription->billing_interval->value" :currency="$subscription->currency" :amount="$subscription->amount" /><x-switch name="charge" label="Settle the difference" :checked="$subscription->status === SubscriptionStatus::Active" hint="An invoice for the rest of the period, or credit when the new price is lower. A new interval starts a new period today." /><x-field name="note" type="textarea" label="Note" optional hint="The company can see this." /><button class="btn btn-primary" type="submit">Change plan</button></x-form></x-modal>
        @if ($subscription->status === SubscriptionStatus::Trialing)<x-modal id="extend" title="Extend trial"><x-form :action="route('platform.tenants.subscription', $tenant)" scope="extend"><input type="hidden" name="action" value="extend"><x-field name="days" type="number" label="Extra days" value="7" min="1" max="90" /><x-field name="note" type="textarea" label="Note" optional /><button class="btn btn-primary" type="submit">Extend trial</button></x-form></x-modal>@endif
        @if ($subscription->status->givesAccess())<x-modal id="cancel" title="Cancel subscription"><x-form :action="route('platform.tenants.subscription', $tenant)" scope="cancel"><input type="hidden" name="action" value="cancel">
            <x-field name="when" label="When" :options="$subscription->status === SubscriptionStatus::Grace ? ['now' => 'Now'] : ['period_end' => 'At the end of the current period', 'now' => 'Now']" hint="Ending now locks the team out at once. Data is kept." /><x-field name="note" type="textarea" label="Note" optional hint="The company can see this." /><button class="btn btn-bad" type="submit">Cancel subscription</button></x-form></x-modal>@endif
        @foreach ($features as $key => $f)
            <x-modal :id="'limit-'.$key" :title="$f['label']"><x-form :action="route('platform.tenants.override', $tenant)" :scope="'limit-'.$key"><input type="hidden" name="feature" value="{{ $key }}">
                @if ($f['type'] === 'switch')
                    @php $now = $f['override'] ? ($f['override']->value ? 'unlimited' : 'value') : 'plan'; @endphp
                    <x-field name="mode" label="Setting" :options="['plan' => 'As in the plan ('.($subscription->plan->describeFeature($key)).')', 'unlimited' => 'On for this company', 'value' => 'Off for this company']" :value="$now" /><input type="hidden" name="value" value="0">
                @else
                    @php $now = $f['override'] ? ($f['override']->value === null ? 'unlimited' : 'value') : 'plan'; @endphp
                    <x-field name="mode" label="Setting" :options="['plan' => 'As in the plan ('.($subscription->plan->describeFeature($key)).')', 'value' => 'A set amount', 'unlimited' => 'Unlimited']" :value="$now" />
                    <x-field name="value" type="number" min="0" :label="'Amount'.($f['unit'] ? ' in '.$f['unit'] : '')" :value="$f['override']?->value" optional hint="Used with “A set amount”." />
                @endif
                <x-field name="reason" label="Reason" :value="$f['override']?->reason" optional hint="Required unless you return to the plan." /><x-field name="expires_at" type="date" label="Until" :value="$f['override']?->expires_at?->format('Y-m-d')" optional /><button class="btn btn-primary" type="submit">Save</button></x-form></x-modal>
        @endforeach
    @endif
</x-layouts.panel>
