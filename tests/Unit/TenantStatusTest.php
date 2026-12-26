<?php

namespace Tests\Unit;

use App\Tenancy\Enums\TenantStatus;
use PHPUnit\Framework\TestCase;

class TenantStatusTest extends TestCase
{
    public function test_every_pair_of_statuses(): void
    {
        $allowed = ['pending>active', 'pending>rejected', 'active>suspended', 'active>terminated', 'suspended>active', 'suspended>terminated'];

        foreach (TenantStatus::cases() as $from) {
            foreach (TenantStatus::cases() as $to) {
                $this->assertSame(in_array("{$from->value}>{$to->value}", $allowed, true), $from->canBecome($to), "{$from->value} → {$to->value}");
            }
        }
    }
}
