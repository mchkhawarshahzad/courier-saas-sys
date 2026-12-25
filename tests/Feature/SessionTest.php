<?php

namespace Tests\Feature;

use App\Core\Http\StartSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SessionTest extends TestCase
{
    private const ID = 'abcdefghijklmnopqrstuvwxyzabcdefghijklmn';

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['redis' => ['redis'], 'file' => ['file']];
    }

    #[DataProvider('stores')]
    public function test_a_slow_background_request_does_not_wipe_a_message_saved_meanwhile(string $driver): void
    {
        config(['session.driver' => $driver, 'session.lottery' => [0, 100]]);
        $this->stored()->flush();
        $this->request([], fn (Store $s) => $s->put('kept', 'yes'));

        // The price of a parcel is still being worked out while the booking is saved.
        $this->request(['HTTP_ACCEPT' => 'application/json'], fn () => $this->request(['HTTP_ACCEPT' => 'application/json'], fn (Store $s) => $s->flash('status', 'Booked.')));
        $this->assertSame('Booked.', $this->stored()->get('status'));
        // A page that reads its live parts again does not use the message up either.
        $this->request(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], fn () => null);
        $this->request(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], fn () => null);

        $seen = null;
        $this->request([], function (Store $s) use (&$seen) {
            $seen = $s->get('status');
        });
        $this->assertSame('Booked.', $seen);
        $this->assertNull($this->stored()->get('status'), 'A page shows the message once.');
        $this->assertSame('yes', $this->stored()->get('kept'));
        $this->stored()->flush();
    }

    public function test_the_application_uses_it(): void
    {
        $this->assertInstanceOf(StartSession::class, app(FrameworkStartSession::class));
    }

    /** One request with a session store of its own, as in a PHP process of its own. */
    private function request(array $headers, callable $work): void
    {
        $request = Request::create('/', server: $headers, cookies: [config('session.cookie') => self::ID]);
        (new StartSession(new SessionManager($this->app)))->handle($request, function (Request $request) use ($work) {
            $work($request->session());

            return new Response;
        });
    }

    private function stored(): Store
    {
        $store = (new SessionManager($this->app))->driver();
        $store->setId(self::ID);
        $store->start();

        return $store;
    }
}
