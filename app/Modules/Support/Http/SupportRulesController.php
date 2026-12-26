<?php

namespace App\Modules\Support\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Support\Models\ClosedDay;
use App\Modules\Support\Models\SupportSettings;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketPolicy;
use App\Modules\Support\Models\TicketStep;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Working hours, due times, who is told, and the liability. */
class SupportRulesController
{
    public function edit(): View
    {
        return view('tenant.support.rules', [
            'settings' => SupportSettings::current(), 'days' => ClosedDay::query()->where('day', '>=', now()->subDays(30)->toDateString())->orderBy('day')->get(), 'policies' => TicketPolicy::all_(),
            'steps' => TicketStep::query()->with('role', 'user')->orderBy('about')->orderBy('after_minutes')->get(), 'who' => $this->who(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $d = $request->validate([
            'hours' => ['nullable', 'array'], 'hours.*.open' => ['nullable', 'date_format:H:i', 'required_with:hours.*.close'], 'hours.*.close' => ['nullable', 'date_format:H:i', 'required_with:hours.*.open', 'after:hours.*.open'],
            'days' => ['nullable', 'array', 'max:200'], 'days.*.day' => ['required', 'date_format:Y-m-d', 'distinct'], 'days.*.name' => ['required', 'string', 'max:80'],
            'policies' => ['required', 'array'], 'policies.*' => ['array:answer,solve'], 'policies.*.answer' => ['required', 'numeric', 'gt:0', 'max:1000'], 'policies.*.solve' => ['required', 'numeric', 'gt:0', 'max:5000'],
            'steps' => ['nullable', 'array', 'max:40'], 'steps.*.about' => ['required', Rule::in(array_keys(TicketStep::ABOUT))], 'steps.*.priority' => ['nullable', Rule::in(array_keys(Ticket::PRIORITIES))], 'steps.*.after' => ['required', 'numeric', 'min:0', 'max:1000'], 'steps.*.who' => ['required', Rule::in(array_keys(array_merge(...array_values($this->who()))))],
            'liability' => ['nullable', 'decimal:0,4', 'gt:0', 'lt:1000000000'],
        ], [], ['hours.*.close' => __('closing time'), 'hours.*.open' => __('opening time'), 'days.*.day' => __('day'), 'days.*.name' => __('name'), 'policies.*.answer' => __('hours'), 'policies.*.solve' => __('hours'), 'steps.*.who' => __('who is told'), 'steps.*.after' => __('hours')]);

        foreach ($d['policies'] as $priority => $p) {
            if (isset(Ticket::PRIORITIES[$priority]) && $p['solve'] < $p['answer']) {
                throw ValidationException::withMessages(["policies.{$priority}.solve" => __('The solution cannot be due before the answer.')]);
            }
        }

        $hours = [];

        foreach (array_keys(Branch::WEEKDAYS) as $day) {
            $open = $d['hours'][$day]['open'] ?? null;
            $hours[$day] = $open ? [$open, $d['hours'][$day]['close']] : null;
        }

        DB::transaction(function () use ($d, $hours, $audit) {
            $settings = SupportSettings::current();
            $before = ['hours' => $settings->working_hours, 'liability' => $settings->liability];
            $settings->update(['working_hours' => array_filter($hours) ? $hours : null, 'liability' => $d['liability'] ?? null]);

            foreach (array_intersect_key($d['policies'], Ticket::PRIORITIES) as $priority => $p) {
                TicketPolicy::query()->updateOrCreate(['priority' => $priority], ['answer_minutes' => (int) round($p['answer'] * 60), 'solve_minutes' => (int) round($p['solve'] * 60)]);
            }

            ClosedDay::query()->where('day', '>=', now()->subDays(30)->toDateString())->whereNotIn('day', array_column($d['days'] ?? [], 'day'))->delete();

            foreach ($d['days'] ?? [] as $day) {
                ClosedDay::query()->updateOrCreate(['day' => $day['day']], ['name' => $day['name']]);
            }

            $this->saveSteps($d['steps'] ?? []);
            $audit->record('support.rules', 'Changed the rules for support', $settings, $before, ['hours' => $settings->working_hours, 'liability' => $settings->liability, 'closed_days' => count($d['days'] ?? []), 'steps' => count($d['steps'] ?? [])]);
        });

        return back()->with('status', __('Saved. New due times count from the next change of a ticket.'));
    }

    /**
     * A step that stays as it was keeps its identity, so nobody is told twice.
     *
     * @param  array<int|string, array<string, string|null>>  $steps
     */
    private function saveSteps(array $steps): void
    {
        $kept = [];

        foreach ($steps as $s) {
            [$kind, $ulid] = explode(':', $s['who']);
            $kept[] = TicketStep::query()->firstOrCreate([
                'about' => $s['about'], 'priority' => $s['priority'] ?? null, 'after_minutes' => (int) round($s['after'] * 60),
                'role_id' => $kind === 'role' ? Role::query()->where('ulid', $ulid)->value('id') : null, 'user_id' => $kind === 'user' ? User::query()->where('ulid', $ulid)->value('id') : null,
            ])->id;
        }

        TicketStep::query()->whereNotIn('id', $kept)->delete();
    }

    /** @return array<string, array<string, string>> */
    private function who(): array
    {
        return [
            __('Roles') => Role::query()->where('audience', 'staff')->orderBy('name')->get()->mapWithKeys(fn ($r) => ["role:{$r->ulid}" => $r->name])->all(),
            __('People') => User::query()->staff()->where('is_active', true)->orderBy('name')->get()->mapWithKeys(fn ($u) => ["user:{$u->ulid}" => $u->name])->all(),
        ];
    }
}
