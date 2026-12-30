<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use IvoWmg\Borica\BoricaServiceProvider;
use IvoWmg\Borica\Exceptions\OutcomeUnknownException;
use IvoWmg\Borica\Facades\Borica;
use IvoWmg\Borica\Signature\SignatureBuilder;
use IvoWmg\Borica\Signature\Signer;
use IvoWmg\Borica\Trtype;
use Orchestra\Testbench\TestCase;

/** The package inside Laravel: wiring, real keys, HTTP client and the log table. */
class LaravelTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function getPackageProviders($app): array
    {
        return [BoricaServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $key = @openssl_pkey_new(['private_key_bits' => 2048]);

        if ($key === false) {
            $this->markTestSkipped('openssl cannot generate a key here (no openssl.cnf).');
        }

        openssl_pkey_export($key, $private);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('borica.terminal', 'V1800001');
        $app['config']->set('borica.merchant_id', '1600000001');
        $app['config']->set('borica.merchant_name', 'Shop');
        $app['config']->set('borica.url', 'https://gateway.invalid/cgi_link');
        $app['config']->set('borica.private_key', $this->file($private));
        $app['config']->set('borica.public_key', $this->file(openssl_pkey_get_details($key)['key']));
    }

    protected function setUp(): void
    {
        parent::setUp();

        (require __DIR__.'/../database/migrations/create_borica_logs_table.php.stub')->up();
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);

        parent::tearDown();
    }

    private function file(string $contents): string
    {
        file_put_contents($this->files[] = (string) tempnam(sys_get_temp_dir(), 'bk'), $contents);

        return (string) end($this->files);
    }

    public function test_a_charge_goes_out_comes_back_verified_and_is_logged(): void
    {
        Http::fake(function ($request) {
            $answer = ['ACTION' => '0', 'RC' => '00', 'MERCH_TOKEN_ID' => 'secret-token', 'RRN' => '123']
                + array_intersect_key($request->data(), array_flip(['TERMINAL', 'TRTYPE', 'ORDER', 'AMOUNT', 'CURRENCY', 'NONCE']));
            $answer['P_SIGN'] = app(Signer::class)->sign(SignatureBuilder::responseSource($answer));

            return Http::response($answer);
        });

        $this->assertTrue(Borica::charge('secret-token', '000042', '9.90', 'Subscription')->isSuccess());

        $rows = $this->app['db']->table('borica_logs')->orderBy('id')->get();
        $this->assertSame(['request', 'response'], $rows->pluck('direction')->all());
        $this->assertSame(['000042', '1', '00', '123'], [$rows[1]->order, $rows[1]->trtype, $rows[1]->rc, $rows[1]->rrn]);
        $this->assertEquals(9.9, $rows[1]->amount);
        $this->assertStringNotContainsString('secret-token', $rows->pluck('payload')->implode(''));
        $this->assertSame('yes', json_decode($rows[1]->payload, true)['verified']);
    }

    public function test_broken_utf8_does_not_lose_the_log_row(): void
    {
        Http::fake(['*' => Http::response("ACTION=3&RC=-17&STATUSMSG=\xC3\x28")]);
        Borica::status('000042', Trtype::SALE);

        $row = $this->app['db']->table('borica_logs')->where('direction', 'response')->first();
        $this->assertSame('-17', json_decode((string) $row->payload, true)['RC'] ?? null);
    }

    public function test_a_lost_connection_is_an_unknown_outcome(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        try {
            Borica::refund('000042', '1.00', 'R', 'I');
            $this->fail('No exception.');
        } catch (OutcomeUnknownException $e) {
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }
    }

    public function test_a_payment_goes_through_without_the_log_table(): void
    {
        $this->app['db']->connection()->getSchemaBuilder()->drop('borica_logs');
        Http::fake(['*' => Http::response(['ACTION' => '3', 'RC' => '-24'])]);

        $this->assertSame('-24', Borica::status('000042', Trtype::SALE)->rc());
    }

    public function test_old_log_rows_are_pruned(): void
    {
        foreach ([500, 10] as $days) {
            $this->app['db']->table('borica_logs')->insert(['direction' => 'request', 'created_at' => now()->subDays($days)]);
        }

        $this->artisan('borica:prune-logs')->expectsOutput('1 rows deleted.')->assertSuccessful();
        $this->assertSame(1, $this->app['db']->table('borica_logs')->count());
    }
}
