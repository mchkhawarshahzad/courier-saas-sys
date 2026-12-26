<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Payout;
use App\Modules\Finance\Payments;
use App\Modules\Finance\Payouts;
use App\Modules\Identity\Models\Role;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\MessageMail;
use App\Modules\Messaging\Models\Message;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\ClosedDay;
use App\Modules\Support\Models\SupportSettings;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketEvent;
use App\Modules\Support\Models\TicketFile;
use App\Modules\Support\Models\TicketStep;
use App\Modules\Support\Notifications\TicketNotice;
use App\Modules\Support\Tickets;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Finance;
use Tests\TestCase;

class SupportTest extends TestCase
{
    use Finance, RefreshDatabase;

    private Tenant $t;

    private Branch $branch;

    private Merchant $m;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->t = $this->tenant();
        $this->branch = $this->branch($this->t, 'LHE');
        $this->rates($this->t);
        $this->m = $this->merchant($this->t, ['billing_type' => 'account']);
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
    }

    private function parcel(array $change = []): Shipment
    {
        return $this->ready($this->t, $this->branch, ['merchant' => $this->m->ulid, 'payment_method' => 'account', 'declared_value' => '8000', ...$change]);
    }

    private function app_(string $path = ''): string
    {
        return $this->url($this->t, "/app{$path}");
    }

    private function ticket(): Ticket
    {
        return $this->in($this->t, fn () => Ticket::query()->latest('id')->firstOrFail());
    }

    /** A ticket of the merchant about a parcel, with a claim on it. */
    private function claim(string $amount = '5000', ?Shipment $s = null, string $kind = 'damage'): Claim
    {
        $s ??= $this->parcel();

        return $this->in($this->t, function () use ($s, $amount, $kind) {
            $user = $this->portalUser($this->t, $this->m);

            return app(Claims::class)->submit(app(Tickets::class)->open(['topic' => 'shipment', 'subject' => 'Broken', 'body' => 'It is broken.', 'source' => 'portal'], $user, $s), $user, $kind, $amount, 'It is broken.');
        });
    }

    public function test_a_merchant_asks_and_support_answers_and_a_note_stays_inside(): void
    {
        $s = $this->parcel();
        [$nadia, $agent] = [$this->portalUser($this->t, $this->m), $this->staff($this->t, 'support_agent', 'Sam Agent')];
        $portal = $this->url($this->t, '/merchant/support');
        $this->signIn($this->t, $nadia)->get($this->url($this->t, "/merchant/shipments/{$s->ulid}"))->assertOk()->assertSee('Report a problem');
        $this->get("{$portal}/new?shipment={$s->ulid}")->assertOk()->assertSee($s->tracking_no);
        $this->post($portal, ['topic' => 'shipment', 'tracking_no' => 'NOT-MINE', 'subject' => 'Where?', 'body' => 'Where is it?'])->assertSessionHasErrors('tracking_no');
        $this->post($portal, ['topic' => 'shipment', 'tracking_no' => $s->tracking_no, 'subject' => 'Where is my parcel?', 'body' => 'It should be there.', 'files' => [UploadedFile::fake()->image('door.jpg')]])->assertRedirect();
        $ticket = $this->ticket();
        $this->assertSame(['portal', 'normal', 'open', $this->m->id, $s->id], [$ticket->source, $ticket->priority, $ticket->state, $ticket->merchant_id, $ticket->shipment_id]);
        $this->get("{$portal}/{$ticket->ulid}")->assertOk()->assertSee('It should be there.')->assertSee('door.jpg');

        $page = $this->app_("/support/{$ticket->ulid}");
        $this->signIn($this->t, $agent)->get($this->app_('/support'))->assertOk()->assertSee('Where is my parcel?');
        $this->get($page)->assertOk()->assertSee('It should be there.')->assertSee($s->tracking_no);
        $this->post("{$page}/messages", ['body' => 'SECRET driver lost it', 'then' => 'note', 'files' => [UploadedFile::fake()->image('inside.jpg')]])->assertSessionHas('status');
        $this->assertNull($this->ticket()->answered_at, 'A note is no answer.');
        $this->post("{$page}/messages", ['body' => 'It arrives tomorrow.', 'then' => 'waiting'])->assertSessionHas('status', 'Sent.');
        $this->put($page, ['priority' => 'high', 'assignee' => $agent->ulid])->assertSessionHas('status');
        $ticket = $this->ticket();
        $this->assertSame(['waiting', 'high', $agent->id], [$ticket->state, $ticket->priority, $ticket->assignee_id]);
        $this->assertNotNull($ticket->answered_at);
        $this->get($page)->assertSee('SECRET')->assertSee('Priority changed to High');

        [$ours, $inside] = $this->in($this->t, fn () => [TicketFile::query()->whereHas('message', fn ($q) => $q->where('is_internal', false))->sole(), TicketFile::query()->whereHas('message', fn ($q) => $q->where('is_internal', true))->sole()]);
        $this->signIn($this->t, $nadia)->get("{$portal}/{$ticket->ulid}")->assertOk()->assertSee('It arrives tomorrow.')->assertSee('Waiting for you')->assertDontSee('SECRET')->assertDontSee('inside.jpg')->assertDontSee('Priority changed');
        $this->get("{$portal}/{$ticket->ulid}/files/{$ours->ulid}")->assertOk();
        $this->get("{$portal}/{$ticket->ulid}/files/{$inside->ulid}")->assertNotFound();
        $told = $this->in($this->t, fn () => Message::query()->where('event', 'ticket.answered')->orderBy('id')->get());
        $this->assertSame(['inbox', 'email'], $told->pluck('channel')->all());
        $this->assertStringContainsString('It arrives tomorrow.', $told[0]->body);
        $this->assertStringNotContainsString('SECRET', $told->toJson());

        $this->post("{$portal}/{$ticket->ulid}", ['body' => 'Thank you, one more thing.'])->assertRedirect();
        $this->assertSame('open', $this->ticket()->state);
        Notification::assertSentTo($agent, TicketNotice::class);
    }

    public function test_nobody_sees_the_tickets_of_others(): void
    {
        $claim = $this->claim();
        $ticket = $this->ticket();
        $file = 'files/'.strtolower($ticket->ulid);
        $other = $this->merchant($this->t, ['business_name' => 'Other Shop']);
        $far = $this->branch($this->t, 'KHI', 'Karachi');
        $customer = $this->customer($this->t);
        $portal = $this->url($this->t, "/merchant/support/{$ticket->ulid}");

        foreach ([$this->portalUser($this->t, $other), $this->portalUser($this->t, $other, 'merchant_employee', 'Other Clerk')] as $user) {
            $this->signIn($this->t, $user)->get($portal)->assertNotFound();
            $this->post($portal, ['body' => 'Let me in'])->assertNotFound();
            $this->post("{$portal}/claims/{$claim->ulid}/withdraw")->assertNotFound();
            $this->get("{$portal}/{$file}")->assertNotFound();
            $this->get($this->url($this->t, '/merchant/support'))->assertOk()->assertDontSee('Broken');
        }

        $this->signIn($this->t, $customer)->get($this->url($this->t, "/account/support/{$ticket->ulid}"))->assertNotFound();
        $this->get($this->url($this->t, "/ticket/{$ticket->ulid}/".str_repeat('x', 40)))->assertNotFound();

        // Staff of another branch, until somebody gives it to them.
        $clerk = $this->staff($this->t, 'branch_manager', 'Karim Karachi');
        $this->assign($this->t, $clerk, [['branch' => $far->ulid, 'subtree' => false]]);
        $page = $this->app_("/support/{$ticket->ulid}");
        $this->signIn($this->t, $clerk)->get($page)->assertNotFound();
        $this->put($page, ['priority' => 'low'])->assertNotFound();
        $this->get($this->app_('/support'))->assertOk()->assertDontSee('Broken');
        $this->get($this->app_('/claims'))->assertOk()->assertDontSee($claim->number);
        $this->in($this->t, fn () => app(Tickets::class)->assign($ticket, $this->owner($this->t), $clerk));
        $this->get($page)->assertOk();

        // Another company.
        $b = $this->tenant('beta');
        $this->signIn($b, $this->owner($b))->get($this->url($b, "/app/support/{$ticket->ulid}"))->assertNotFound();
        $this->post($this->url($b, "/app/claims/{$claim->ulid}/decide"), ['decision' => 'approve', 'amount' => '1'])->assertNotFound();
        $this->get($this->url($b, '/app/support'))->assertOk()->assertDontSee('Broken');
        // Without the right.
        $this->signIn($this->t, $this->staff($this->t, 'cashier'))->get($page)->assertForbidden();
    }

    public function test_a_visitor_reads_and_answers_through_the_link_in_the_email(): void
    {
        $s = $this->parcel();
        $this->call_('post', $this->url($this->t, '/contact'), ['name' => 'Hira', 'email' => 'hira@example.com', 'topic' => 'shipment', 'tracking_no' => $s->tracking_no, 'message' => 'Can it come later in the day?'])->assertRedirect();
        $ticket = $this->ticket();
        $this->assertSame([$s->id, null, 'website'], [$ticket->shipment_id, $ticket->merchant_id, $ticket->source]);
        $link = $this->url($this->t, "/ticket/{$ticket->ulid}/{$ticket->visitor_key}");
        Mail::assertSent(MessageMail::class, fn (MessageMail $m) => $m->hasTo('hira@example.com') && $m->hasSubject("We have your message {$ticket->number}"));
        $this->assertStringContainsString($link, $this->in($this->t, fn () => Message::query()->where('event', 'ticket.received')->sole()->body));
        $this->in($this->t, fn () => app(Tickets::class)->staffAnswers($ticket, $this->owner($this->t), 'After five is fine.', [], 'solved'));
        // The number was known already. Who gets it and where was not, and is not told.
        $this->call_('get', $link)->assertOk()->assertSee('After five is fine.')->assertSee('Marked as solved')->assertDontSee('Rafiq')->assertDontSee('Juniper');
        $this->call_('post', $link, ['body' => 'Better after six.'])->assertRedirect($link);
        $this->assertSame('open', $this->ticket()->state);
        // Nobody can claim for a parcel of somebody else.
        $this->refused('Only the sender', $this->t, fn () => app(Claims::class)->submit($ticket, $this->owner($this->t), 'loss', '10', 'Gone'));

        // A closed one is not opened again: a new one follows it, with a link of its own.
        $this->in($this->t, fn () => Ticket::query()->update(['state' => 'closed', 'closed_at' => now()]));
        $this->call_('post', $link, ['body' => 'It came broken.'])->assertRedirect();
        $next = $this->ticket();
        $this->assertSame([$ticket->id, 'open'], [$next->follows_id, $next->state]);
        $this->assertNotSame($ticket->visitor_key, $next->visitor_key);
    }

    public function test_due_times_follow_the_priority_and_stop_while_the_customer_has_to_answer(): void
    {
        $this->in($this->t, function () {
            SupportSettings::current()->update(['working_hours' => [...array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], ['09:00', '17:00']), 'sat' => null, 'sun' => null]]);
            ClosedDay::create(['day' => '2027-01-08', 'name' => 'Stocktaking']);
        });
        $local = fn (string $time) => Carbon::parse($time, $this->t->timezone);
        $open = fn (string $topic) => $this->in($this->t, fn () => app(Tickets::class)->open(['topic' => $topic, 'subject' => 'S', 'body' => 'B', 'source' => 'portal'], $this->portalUser($this->t, $this->m)));
        $is = fn (string $time, Carbon $at) => $this->assertSame($local($time)->getTimestamp(), $at->getTimestamp(), $time.' is not '.$at->setTimezone($this->t->timezone));

        // Thursday afternoon, and Friday is off.
        $this->travelTo($local('2027-01-07 16:00'));
        $normal = $open('other');
        $is('2027-01-11 16:00', $normal->answer_due_at); // 8 hours
        $is('2027-01-13 16:00', $normal->solve_due_at);  // 24 hours
        $complaint = $open('complaint');
        $is('2027-01-11 12:00', $complaint->answer_due_at); // 4 hours
        $owner = $this->owner($this->t);
        $desk = fn ($do) => $this->in($this->t, fn () => $do(app(Tickets::class)));
        $desk(fn ($d) => $d->prioritise($normal, $owner, 'urgent'));
        $is('2027-01-07 17:00', $normal->refresh()->answer_due_at);
        $is('2027-01-11 16:00', $normal->solve_due_at);

        // Answered at once. The customer takes until Monday noon: one hour on Thursday and three on Monday do not count.
        $desk(fn ($d) => $d->staffAnswers($normal, $owner, 'Which one?', [], 'waiting'));
        $this->assertNull($normal->refresh()->due());
        $this->travelTo($local('2027-01-11 12:00'));
        $desk(fn ($d) => $d->customerAnswers($normal, null, 'The red one.', []));
        $this->assertSame(240, (int) $normal->refresh()->paused_minutes);
        $is('2027-01-12 12:00', $normal->solve_due_at);
        $is('2027-01-07 17:00', $normal->answer_due_at);
        $this->travelBack();
    }

    public function test_a_late_ticket_is_brought_to_the_people_named_once_for_each_step(): void
    {
        $manager = $this->staff($this->t, 'operations_manager', 'Mina Manager');
        $boss = $this->owner($this->t);
        $this->signIn($this->t, $boss)->get($this->app_('/support/rules'))->assertOk();
        $role = $this->in($this->t, fn () => Role::query()->where('key', 'operations_manager')->sole());
        $rules = ['policies' => array_fill_keys(['urgent', 'high', 'normal', 'low'], ['answer' => '1', 'solve' => '10']), 'liability' => '2000', 'days' => [['day' => '2030-01-01', 'name' => 'New year']], 'steps' => [
            ['about' => 'answer', 'after' => '0', 'who' => "role:{$role->ulid}"], ['about' => 'answer', 'after' => '2.5', 'who' => "user:{$boss->ulid}"], ['about' => 'solve', 'priority' => 'urgent', 'after' => '0', 'who' => "user:{$boss->ulid}"],
        ]];
        $this->put($this->app_('/support/rules'), ['policies' => ['low' => ['answer' => '9', 'solve' => '3']] + $rules['policies']] + $rules)->assertSessionHasErrors('policies.low.solve');
        $this->put($this->app_('/support/rules'), ['hours' => ['mon' => ['open' => '17:00', 'close' => '09:00']]] + $rules)->assertSessionHasErrors('hours.mon.close');
        $this->put($this->app_('/support/rules'), $rules)->assertSessionHasNoErrors()->assertSessionHas('status');
        $steps = $this->in($this->t, fn () => TicketStep::query()->pluck('id')->all());
        $this->put($this->app_('/support/rules'), $rules)->assertSessionHasNoErrors();
        $this->assertSame($steps, $this->in($this->t, fn () => TicketStep::query()->pluck('id')->all()), 'Unchanged steps stay the same ones.');
        $this->get($this->app_('/support/rules'))->assertSee('New year')->assertSee('2.5');

        $ticket = $this->in($this->t, fn () => app(Tickets::class)->open(['topic' => 'other', 'subject' => 'S', 'body' => 'B', 'source' => 'portal'], $this->portalUser($this->t, $this->m)));
        $watch = fn () => $this->artisan('tickets:watch')->assertSuccessful();
        $steps = fn () => $this->in($this->t, fn () => TicketEvent::query()->where('kind', 'escalated')->count());
        $watch();
        $this->assertSame(0, $steps());
        $this->travel(61)->minutes();
        $watch();
        $watch();
        $this->assertSame(1, $steps());
        Notification::assertSentToTimes($manager, TicketNotice::class, 1);
        Notification::assertNothingSentTo($boss);
        $this->travel(3)->hours();
        $watch();
        $watch();
        $this->assertSame(2, $steps());
        Notification::assertSentToTimes($boss, TicketNotice::class, 1);
        $this->get($this->app_('/support?view=late'))->assertSee($ticket->number);

        // Solved, and nobody came back.
        $this->in($this->t, fn () => app(Tickets::class)->staffAnswers($ticket, $boss, 'Done.', [], 'solved'));
        $this->travel(6)->days();
        $watch();
        $this->assertSame('solved', $ticket->refresh()->state);
        $this->travel(2)->days();
        $watch();
        $this->assertSame('closed', $ticket->refresh()->state);
        $this->assertSame(2, $steps(), 'A closed ticket is not late.');
        $this->refused('closed', $this->t, fn () => app(Tickets::class)->staffAnswers($ticket, $boss, 'More', [], 'open'));
    }

    public function test_a_claim_is_decided_and_paid_once_as_credit(): void
    {
        $s = $this->parcel();
        $this->in($this->t, fn () => SupportSettings::current()->update(['liability' => '3000']));
        [$nadia, $manager, $accountant] = [$this->portalUser($this->t, $this->m), $this->staff($this->t, 'operations_manager'), $this->staff($this->t, 'accountant')];
        $ask = ['topic' => 'complaint', 'tracking_no' => $s->tracking_no, 'subject' => 'Broken glass', 'body' => 'All six are broken.', 'kind' => 'damage'];
        $this->signIn($this->t, $nadia)->post($this->url($this->t, '/merchant/support'), $ask)->assertSessionHasErrors('amount');
        $this->post($this->url($this->t, '/merchant/support'), ['kind' => 'delay', 'amount' => '10'] + $ask)->assertSessionHas('error', 'This parcel is not late.');
        $this->assertSame(0, $this->in($this->t, fn () => Ticket::query()->count()), 'A refused claim leaves no ticket.');
        $this->post($this->url($this->t, '/merchant/support'), ['amount' => '5000'] + $ask)->assertRedirect();
        $this->post($this->url($this->t, '/merchant/support'), ['amount' => '5000'] + $ask)->assertSessionHas('error', 'There is a claim of this kind for the shipment already.');
        $claim = $this->in($this->t, fn () => Claim::query()->sole());
        $url = $this->app_("/claims/{$claim->ulid}");

        $this->signIn($this->t, $accountant)->post("{$url}/decide", ['decision' => 'approve', 'amount' => '3000'])->assertForbidden();
        $this->post("{$url}/pay", ['operation_id' => $this->id()])->assertSessionHas('error');
        $this->signIn($this->t, $manager)->get($this->app_("/support/{$this->ticket()->ulid}"))->assertOk()->assertSee('3,000.00');
        $this->post("{$url}/decide", ['decision' => 'decline'])->assertSessionHasErrors('note');
        $this->post("{$url}/decide", ['decision' => 'approve', 'amount' => '3000.01'])->assertSessionHas('error', fn ($e) => str_contains($e, '3,000.00'));
        $this->post("{$url}/decide", ['decision' => 'approve', 'amount' => '3000', 'note' => 'As agreed.'])->assertSessionHas('status');
        $this->post("{$url}/pay", ['operation_id' => $this->id()])->assertForbidden();
        $this->assertHolds(['claims' => '0.00'], $this->t);

        // An open invoice is paid first, and the rest stays as credit.
        $invoice = $this->in($this->t, fn () => app(Invoicing::class)->issue($this->m, 'PKR', $this->owner($this->t)));
        $rest = bcsub('3000', $this->in($this->t, fn () => $invoice->open()->amount()), 2);
        $this->signIn($this->t, $accountant)->get($this->app_("/support/{$this->ticket()->ulid}"))->assertOk()->assertSee('Credit the merchant');
        $this->post("{$url}/pay", ['operation_id' => $id = $this->id()])->assertSessionHas('status');
        $this->post("{$url}/pay", ['operation_id' => $id])->assertSessionHas('error');
        $this->assertHolds(['claims' => '3000.00', 'merchant_credit' => $rest, 'receivables' => '0.00'], $this->t);
        $this->assertTrue($this->in($this->t, fn () => Invoice::query()->sole()->open()->isZero()));
        $this->assertSame(1, $this->in($this->t, fn () => Payment::query()->where('method', 'claim')->count()));
        $this->refused('Take it back on the claim', $this->t, fn () => app(Payments::class)->reverse($this->owner($this->t), Payment::query()->sole(), 'No'));
        $this->get($this->app_('/claims'))->assertOk()->assertSee($claim->number)->assertSee('3,000.00');
        $this->signIn($this->t, $nadia)->get($this->url($this->t, "/merchant/support/{$this->ticket()->ulid}"))->assertSee('As agreed.')->assertSee('Paid');
        $this->assertSame(['claim.approved', 'claim.paid'], $this->in($this->t, fn () => Message::query()->where('channel', 'inbox')->where('event', 'like', 'claim.%')->orderBy('id')->pluck('event')->all()));

        // Taken back, everything is as it was, and it can be paid again.
        $this->signIn($this->t, $accountant)->post("{$url}/take-back", ['reason' => 'Wrong merchant'])->assertSessionHas('status');
        $this->assertHolds(['claims' => '0.00', 'merchant_credit' => '0.00', 'receivables' => bcsub('3000', $rest, 2)], $this->t);
        $this->assertSame('approved', $claim->refresh()->state);
        $this->post("{$url}/pay", ['operation_id' => $this->id()])->assertSessionHas('status');
        $this->assertHolds(['claims' => '3000.00', 'merchant_credit' => $rest], $this->t);
    }

    public function test_the_limit_counts_what_was_declared_insured_and_given_already(): void
    {
        $limit = fn (Claim $c) => $this->in($this->t, fn () => app(Claims::class)->limit($c)?->amount());
        $first = $this->claim();
        $this->assertSame(0, bccomp('8000', $limit($first), 4), 'Without a liability only the declared value limits it.');
        $this->in($this->t, fn () => SupportSettings::current()->update(['liability' => '3000']));
        $this->assertSame(0, bccomp('3000', $limit($first), 4));
        $insured = $this->claim('9000', $this->parcel(['insured' => true]));
        $this->assertSame(0, bccomp('8000', $limit($insured), 4));

        $owner = $this->owner($this->t);
        $this->in($this->t, fn () => app(Claims::class)->approve($first, $owner, '2000', null));
        $second = $this->claim('5000', $this->in($this->t, fn () => $first->shipment()->sole()), 'loss');
        $this->assertSame(0, bccomp('1000', $limit($second), 4));
        // The owner may go above it, and that is written down.
        $this->in($this->t, fn () => app(Claims::class)->approve($second, $owner, '1500', null));
        $this->assertDatabaseHas('audit_logs', ['action' => 'claim.approved']);
        $this->in($this->t, fn () => app(Claims::class)->decline($second, $owner, 'Found again.'));
        $this->assertSame(['declined', null], $this->in($this->t, fn () => [$second->refresh()->state, $second->approved]));
        // Declined, the same may be asked again.
        $this->claim('100', $this->in($this->t, fn () => $first->shipment()->sole()), 'loss');
    }

    public function test_a_customer_gets_the_money_itself(): void
    {
        $customer = $this->customer($this->t);
        $s = $this->ready($this->t, $this->branch, ['declared_value' => '900']);
        $this->in($this->t, fn () => $s->forceFill(['customer_id' => $customer->id])->saveQuietly());
        $this->signIn($this->t, $customer)->get($this->url($this->t, "/account/shipments/{$s->ulid}"))->assertOk()->assertSee('Report a problem');
        $this->post($this->url($this->t, '/account/support'), ['topic' => 'complaint', 'tracking_no' => $s->tracking_no, 'subject' => 'Gone', 'body' => 'It never came.', 'kind' => 'loss', 'amount' => '900'])->assertRedirect();
        $claim = $this->in($this->t, fn () => Claim::query()->sole());
        $this->get($this->url($this->t, '/account/support'))->assertOk()->assertSee('Gone');
        $this->in($this->t, fn () => app(Claims::class)->approve($claim, $this->owner($this->t), '500', null));
        $bank = $this->bank($this->t);
        $url = $this->app_("/claims/{$claim->ulid}");
        $this->signIn($this->t, $this->staff($this->t, 'accountant'))->post("{$url}/pay", ['operation_id' => $this->id()])->assertSessionHasErrors('from');
        $this->post("{$url}/pay", ['from' => "bank:{$bank->ulid}", 'payee' => 'Omid Sattar', 'reference' => 'TRX 7', 'operation_id' => $this->id()])->assertSessionHas('status', 'Paid.');
        $this->assertHolds(['claims' => '500.00'], $this->t);
        $payout = $this->in($this->t, fn () => Payout::query()->sole());
        $this->assertSame(['claim', 'paid', 'TRX 7'], [$payout->kind, $payout->status, $payout->reference]);
        $this->refused('Take it back on the claim', $this->t, fn () => app(Payouts::class)->fail($this->owner($this->t), $payout, 'No'));
        $this->post("{$url}/take-back", ['reason' => 'The bank refused it'])->assertSessionHas('status');
        $this->assertHolds(['claims' => '0.00'], $this->t);
        $this->assertSame('approved', $claim->refresh()->state);
        $this->signIn($this->t, $customer)->get($this->url($this->t, "/account/support/{$this->ticket()->ulid}"))->assertOk()->assertSee('500.00')->assertDontSee('bank refused');
    }

    public function test_staff_write_down_a_call_and_give_it_to_a_colleague(): void
    {
        $s = $this->parcel();
        $agent = $this->staff($this->t, 'support_agent', 'Sam Agent');
        $cashier = $this->staff($this->t, 'cashier', 'Cora Cashier');
        $this->signIn($this->t, $agent)->get($this->app_("/support/new?shipment={$s->tracking_no}"))->assertOk()->assertSee($s->tracking_no);
        $new = ['topic' => 'shipment', 'priority' => 'normal', 'subject' => 'New address', 'body' => 'Called: please bring it to the shop.'];
        $this->post($this->app_('/support'), $new)->assertSessionHas('error');
        $this->post($this->app_('/support'), ['tracking_no' => $s->tracking_no] + $new)->assertRedirect();
        $ticket = $this->ticket();
        $this->assertSame([$this->m->id, $agent->id, null], [$ticket->merchant_id, $ticket->assignee_id, $ticket->visitor_key]);
        // The merchant sees it in the portal and may go on there.
        $this->signIn($this->t, $this->portalUser($this->t, $this->m))->get($this->url($this->t, "/merchant/support/{$ticket->ulid}"))->assertOk()->assertSee('please bring it to the shop');
        $page = $this->app_("/support/{$ticket->ulid}");
        $this->signIn($this->t, $this->owner($this->t))->put($page, ['assignee' => $cashier->ulid])->assertSessionHas('error', 'Cora Cashier cannot answer tickets.');
        $colleague = $this->staff($this->t, 'support_agent', 'Ada Agent');
        $this->put($page, ['assignee' => $colleague->ulid])->assertSessionHas('status');
        Notification::assertSentTo($colleague, TicketNotice::class);
        $this->get($page)->assertSee('Given to Ada Agent');
        $this->get($this->app_("/shipments/{$s->ulid}"))->assertOk()->assertSee('New address');
    }
}
