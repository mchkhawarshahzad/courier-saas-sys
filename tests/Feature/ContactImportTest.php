<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\Operations;
use Tests\TestCase;

class ContactImportTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->t = $this->tenant();
        $this->signIn($this->t, $this->owner($this->t));
    }

    private function upload(string $kind, string $text)
    {
        return $this->call_('post', $this->url($this->t, '/app/merchants/import'), ['kind' => $kind, 'file' => UploadedFile::fake()->createWithContent('list.csv', $text)]);
    }

    public function test_merchants_and_customers_come_from_a_file_once(): void
    {
        $this->call_('get', $this->url($this->t, '/app/merchants/import'))->assertOk();
        $this->call_('get', $this->url($this->t, '/app/merchants/import/merchants.csv'))->assertOk();
        $file = "Business Name;contact_name;phone;line1;city\nBloom;Sana;+92 300 1111111;1 Mall;Lahore\nCedar;Ali;+92 300 2222222;2 Mall;Lahore\n";
        $this->upload('merchants', $file)->assertSessionHas('status');
        $this->upload('merchants', $file."Dune;Zara;+92 300 3333333;3 Mall;Karachi\n")->assertSessionHas('status', '1 added. 2 were here already.');
        $this->upload('customers', "name,email\nOmid,Omid@Post.example\nOmid,omid@post.example\n")->assertSessionHas('status');
        $this->in($this->t, function () {
            $this->assertSame(['Bloom', 'Cedar', 'Dune'], Merchant::query()->where('status', 'active')->orderBy('business_name')->pluck('business_name')->all());
            $this->assertSame(['omid@post.example'], User::query()->where('type', 'customer')->pluck('email')->all());
        });
    }

    public function test_one_wrong_row_stops_the_whole_file_and_says_which(): void
    {
        $this->upload('merchants', "business_name,contact_name,phone,line1,city,country\nBloom,Sana,+92 300 1111111,1 Mall,Lahore,PK\nCedar,,nope,2 Mall,Lahore,Q1\n")->assertSessionHas('problems', fn ($p) => count($p) === 3 && str_starts_with($p[0], 'Row 3'));
        $this->upload('merchants', "name\nBloom\n")->assertSessionMissing('status');
        $this->in($this->t, fn () => $this->assertSame(0, Merchant::query()->count()));
        $this->signIn($this->t, $this->staff($this->t, 'auditor'));
        $this->upload('customers', "name,email\nA,a@b.example\n")->assertForbidden();
    }
}
