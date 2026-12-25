<?php

namespace Tests\Mobile;

use App\Modules\Shipments\Models\Shipment;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\Api;
use Tests\Support\Finance;
use Tests\TestCase;

/** The three clients that merchants download, and the examples on the page, against this server over HTTP. */
class ApiClientsTest extends TestCase
{
    use Api, DatabaseTruncation, Finance;

    private const PORT = 8198;

    private string $dir;

    /** @var list<Process> */
    private array $running = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/clients-'.getmypid());
        File::ensureDirectoryExists($this->dir);
        File::copyDirectory(resource_path('clients'), $this->dir);
        $this->running[] = $server = new Process([PHP_BINARY, '-d', 'opcache.jit_buffer_size=0', '-S', '127.0.0.1:'.self::PORT, base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], public_path(), ['PHP_CLI_SERVER_WORKERS' => '4', ...array_filter($_ENV, is_string(...))]);
        $server->start();
    }

    protected function tearDown(): void
    {
        foreach ($this->running as $p) {
            $p->stop(2);
        }
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** In front of the server: names the company, and breaks every first try, as a bad connection does. */
    private function proxy(string $host): string
    {
        File::put("{$this->dir}/proxy.mjs", <<<'JS'
            import http from 'node:http';
            const seen = new Map();
            http.createServer((q, a) => {
                const id = `${q.method} ${q.url} ${q.headers['idempotency-key'] ?? ''}`;
                const n = (seen.get(id) ?? 0) + 1;
                seen.set(id, n);
                if (n === 1 && q.method === 'GET') { q.resume(); a.writeHead(503, { 'Retry-After': '0' }).end('<h1>Busy</h1>'); return; }
                const up = http.request({ host: '127.0.0.1', port: Number(process.argv[2]), path: q.url, method: q.method, headers: { ...q.headers, host: process.argv[3] } }, (r) => {
                    // The server has done it, but the answer gets lost.
                    if (n === 1 && q.method === 'POST') { r.resume(); r.on('end', () => q.socket.destroy()); return; }
                    a.writeHead(r.statusCode, r.headers); r.pipe(a);
                });
                q.pipe(up);
            }).listen(0, '127.0.0.1', function () { console.log(this.address().port); });
            JS);
        $this->running[] = $p = new Process(['node', "{$this->dir}/proxy.mjs", (string) self::PORT, $host], $this->dir);
        $p->setTimeout(null)->start();
        $p->waitUntil(fn ($type, $out) => is_numeric(trim($out)));

        return 'http://127.0.0.1:'.trim($p->getOutput()).'/api/v1';
    }

    public function test_the_clients_and_the_examples_on_the_page_work(): void
    {
        $this->platformReady();
        $t = $this->tenant('alpha');
        $branch = $this->branch($t, 'LHE');
        $this->rates($t);
        $merchant = $this->merchant($t, ['billing_type' => 'account']);
        $this->key($t, $merchant, ['shipments.read', 'shipments.write']);
        $page = $this->call_('get', $this->url($t, '/developers'))->assertOk()->getContent();
        preg_match_all('#<pre class="code"[^>]*>(.*?)</pre>#s', $page, $found);
        $examples = array_map(html_entity_decode(...), array_values(array_filter($found[1], fn ($e) => str_contains($e, 'label.pdf'))));
        $this->assertCount(3, $examples);
        $base = $this->proxy('alpha.courier.test');
        $run = [
            'php' => [PHP_BINARY, "<?php\n%s\ntry { \$courier->post('/shipments', ['service' => 'none']); } catch (CourierError \$e) { echo \"\\n\", \$e->status, ' ', \$e->errorCode, ' ', isset(\$e->errors['service']) ? 'service' : '', \"\\n\"; }\necho count(iterator_to_array(\$courier->each('/shipments', ['limit' => 1]), false)), \"\\n\", Courier::event(\$argv[1], \$argv[2], 'whsec_test')['type'], \"\\n\";\ntry { Courier::event(\$argv[1].' ', \$argv[2], 'whsec_test'); } catch (CourierError \$e) { echo \$e->getMessage(); }"],
            'mjs' => ['node', "%s\ntry { await courier.post('/shipments', { service: 'none' }); } catch (e) { console.log(e.status, e.code, 'service' in e.errors ? 'service' : ''); }\nlet n = 0; for await (const s of courier.each('/shipments', { limit: 1 })) n++;\nconsole.log(n); console.log(Courier.event(process.argv[2], process.argv[3], 'whsec_test').type);\ntry { Courier.event(process.argv[2] + ' ', process.argv[3], 'whsec_test'); } catch (e) { console.log(e.message); }"],
            'py' => ['python3', "%s\nimport sys\nfrom courier import CourierError\ntry:\n    courier.post('/shipments', {'service': 'none'})\nexcept CourierError as e:\n    print(e.status, e.code, 'service' if 'service' in e.errors else '')\nprint(len(list(courier.each('/shipments', {'limit': 1}))))\nprint(Courier.event(sys.argv[1].encode(), sys.argv[2], 'whsec_test')['type'])\ntry:\n    Courier.event(sys.argv[1].encode() + b' ', sys.argv[2], 'whsec_test')\nexcept CourierError as e:\n    print(e)"],
        ];
        $event = '{"id":"1","type":"shipment.booked","data":{"city":"کراچی"}}';
        $time = time();
        $signature = "t={$time},v1=".hash_hmac('sha256', "{$time}.{$event}", 'whsec_test');
        $n = 0;

        foreach ($run as $extension => [$program, $rest]) {
            // Each its own order, or the second would get the answer of the first.
            $code = str_replace(['order-1001', $t->url('/api/v1')], ["order-{$extension}", $base], $examples[$n++]);
            $this->assertStringContainsString($base, $code);
            File::put("{$this->dir}/try.{$extension}", sprintf($rest, $code));
            File::delete("{$this->dir}/label.pdf");
            $p = new Process([$program, "try.{$extension}", $event, $signature], $this->dir, ['COURIER_KEY' => $this->token, 'http_proxy' => '', 'HTTP_PROXY' => '', 'NO_PROXY' => '127.0.0.1', 'no_proxy' => '127.0.0.1'], null, 60);
            $p->run();
            $s = $this->in($t, fn () => Shipment::query()->latest('id')->first());
            $this->assertSame([$s?->tracking_no, '422 invalid service', (string) $n, 'shipment.booked', 'The signature is wrong'], preg_split('/\R/', trim($p->getOutput())), $extension.$p->getErrorOutput());
            $this->assertStringStartsWith('%PDF', File::get("{$this->dir}/label.pdf"));
            $this->assertSame($n, $this->in($t, fn () => Shipment::query()->count()), "{$extension}: the lost answer must not book twice.");
        }
    }
}
