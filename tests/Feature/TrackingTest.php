<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Operations;
use Tests\TestCase;

class TrackingTest extends TestCase
{
    use Operations, RefreshDatabase;

    public function test_anyone_can_track_without_learning_who_is_involved(): void
    {
        $this->platformReady();
        $tenant = $this->tenant();
        $this->rates($tenant);
        $lahore = $this->branch($tenant, 'LHE');
        $karachi = $this->branch($tenant, 'KHI', 'Karachi');
        $s = $this->book($tenant, $lahore, ['cod_amount' => '1234.56', 'order_ref' => 'SECRET-1', 'instructions' => 'Ring twice', 'receiver' => ['email' => 'rafiq@example.com']]);
        $this->move($tenant, $s, 'received_origin', $lahore);
        $this->move($tenant, $s, 'sorting', $lahore, ['remarks' => 'Internal note']);
        $this->move($tenant, $s, 'damaged', null, ['remarks' => 'Fell off the belt']);

        $page = $this->call_('get', $this->url($tenant, '/track?n='.strtolower($s->tracking_no).'%0AZZZ999'))->assertOk()
            ->assertSee($s->tracking_no)->assertSee('Received at our branch')->assertSee('Lahore')->assertSee('Karachi')->assertSee('We do not know this number');

        foreach (['Rafiq', 'Sana', 'Mall Road', '5550101', 'rafiq@example.com', 'SECRET-1', '1,234.56', 'Ring twice', 'Internal note', 'Fell off', 'Damaged', 'Being checked', 'Alpha Owner', $s->ulid] as $private) {
            $page->assertDontSee($private);
        }

        $many = implode(',', array_map(fn ($i) => "NUM{$i}000", range(10, 25)));
        $this->call_('get', $this->url($tenant, "/track?n={$many}"))->assertSee('Only the first 10 numbers')->assertDontSee('NUM20000</h2>', false);
        $this->call_('get', $this->url($tenant, '/track?n[]=x'))->assertOk();
        $this->call_('get', $this->url($tenant, '/track?n=%3Cscript%3E'))->assertOk()->assertDontSee('<script>alert', false);
        $this->assertNotNull($karachi);
    }

    public function test_guessing_numbers_is_slowed_down(): void
    {
        $this->platformReady();
        $tenant = $this->tenant();

        for ($i = 0; $i < 30; $i++) {
            $this->call_('get', $this->url($tenant, "/track?n=TRK{$i}0000"))->assertOk();
        }

        $this->call_('get', $this->url($tenant, '/track?n=TRK99999'))->assertTooManyRequests();
    }
}
