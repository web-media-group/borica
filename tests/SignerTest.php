<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Tests;

use IvoWmg\Borica\Borica;
use IvoWmg\Borica\Exceptions\SignatureException;
use IvoWmg\Borica\Signature\Signer;
use IvoWmg\Borica\Trtype;
use PHPUnit\Framework\TestCase;

/**
 * The real RSA path.
 *
 * Generating a key pair needs an openssl.cnf, which is absent often enough on
 * Windows that these skip rather than fail there. CI on Linux runs them.
 */
class SignerTest extends TestCase
{
    private string $privateKeyPath = '';

    private string $publicKeyPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $key = @openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            $this->markTestSkipped('openssl cannot generate a key here (no openssl.cnf).');
        }

        openssl_pkey_export($key, $privatePem);

        $this->privateKeyPath = tempnam(sys_get_temp_dir(), 'bk').'.key';
        $this->publicKeyPath = tempnam(sys_get_temp_dir(), 'bk').'.pem';

        file_put_contents($this->privateKeyPath, $privatePem);
        file_put_contents($this->publicKeyPath, openssl_pkey_get_details($key)['key']);
    }

    protected function tearDown(): void
    {
        foreach ([$this->privateKeyPath, $this->publicKeyPath] as $path) {
            if ($path !== '') {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    private function signer(): Signer
    {
        return new Signer($this->privateKeyPath, $this->publicKeyPath);
    }

    public function test_it_signs_and_verifies_its_own_signature(): void
    {
        $source = '8V18000011141.003BGN6113920142020101308393232D41AAAFC7F8119A3BB7C4868E0B256F9-';
        $signature = $this->signer()->sign($source);

        $this->assertMatchesRegularExpression('/^[0-9A-F]+$/', $signature, 'P_SIGN is uppercase hex.');
        $this->assertTrue($this->signer()->verify($source, $signature));
    }

    /** One byte different in the source — the whole point of the dash rules. */
    public function test_a_different_source_does_not_verify(): void
    {
        $signature = $this->signer()->sign('…{NONCE}-');

        $this->assertFalse($this->signer()->verify('…{NONCE}1-', $signature));
    }

    public function test_it_reports_a_missing_private_key_rather_than_signing_nothing(): void
    {
        $signer = new Signer('/no/such/terminal.key', $this->publicKeyPath);

        $this->expectException(SignatureException::class);
        $signer->sign('anything');
    }

    /**
     * A deployment that lost its public key must stop, not wave callbacks
     * through unverified.
     */
    public function test_a_missing_public_key_is_an_error_not_a_false(): void
    {
        $signer = new Signer($this->privateKeyPath, '/no/such/apgw.cer');

        $this->expectException(SignatureException::class);
        $signer->verify('anything', 'DEADBEEF');
    }

    public function test_rubbish_in_p_sign_is_rejected_quietly(): void
    {
        $this->assertFalse($this->signer()->verify('anything', 'not hex'));
        $this->assertFalse($this->signer()->verify('anything', ''));
    }

    public function test_is_configured_reflects_the_files_on_disk(): void
    {
        $this->assertTrue($this->signer()->isConfigured());
        $this->assertFalse((new Signer('/nope.key', '/nope.pem'))->isConfigured());
    }

    /**
     * The one signature here that Borica made: P-OM-41 v7.0, §9.2.
     *
     * It covers the string WITHOUT the final dash, as that example prints it,
     * although Table 10 and the live gateway have the dash. So it proves the
     * algorithm and the encoding, and says nothing for or against the RFU slot.
     */
    public function test_it_verifies_a_signature_made_by_borica(): void
    {
        file_put_contents($this->publicKeyPath, <<<'PEM'
        -----BEGIN PUBLIC KEY-----
        MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAya0nWBwWR19j/B8STchu
        oADV295eP0nd0I3KWIeiiiPV4+xfzqOVguKOt086BrIRLAfTU46dURtwX3PaqiJw
        fXa8lpr1kQWCqQH6q/nl6t9A5OOBWF34pFvxgRL64QaQgUTwP+l4sx4p6JFKV41y
        itFrgnWaz9X/Y6SXGDTFKcRfDy1FrRTY6g+UTAJtPTUOA8yi53kSK2lO8P3+Bzr1
        paBVLjvsSt+uj4Jbz1ssY2IeHqaZm3vW4he6A20Z/ZGE/n1+YQoEqP4NIXVAjrlJ
        W+/Z5hvokGWEdf6Fmyz+gA3G+pgVIbiTovW2SgPBy0H6runURtYS6oM3FhPRGJ2Q
        uQIDAQAB
        -----END PUBLIC KEY-----
        PEM);

        $source = '112006S975398V18000011149.003BGN6154744120286012531521697E2F39EFCA1CAF1--'
            .'1420201012160009329EADBD70C0A5AFBAD3DF405902602F79';
        $signature = '6FF21243639A23946393023839C0B549C6794C516E4C077F65DD476B700C0A53A9A23F1517B9F8F955C4E8E519CFF1C9428B'
            .'32F0259E8EA2284B244B39AA8E4E4A251D840479CB3DDB988F25674D1BEB97A814DB04E846FC9795058E2BDC3A511CA503F1'
            .'5C71BD3F1687FF15FE9F8CA393555286CEB4A3B722683E1FFD7C30A6ED19C6EDB7D40A6356B12BD4C010DD43D596753CC6BA'
            .'52523EC5DB4E0BC48B8A99DDE2D1B946D504EA3A692C3E56DA3941E83F226EEEC109DAB36C3FEE70C89E2E54000E62AC53DB'
            .'43B72E75597DA735CF513BFFD8D4A61F5468C8A77C9704E9B9BD8AB5167BA1DAD0898CAF7BED831C7786F8E75100FB179657'
            .'B05CC4EDA87E';

        $this->assertTrue($this->signer()->verify($source, $signature));
        $this->assertFalse($this->signer()->verify($source.'-', $signature));
    }

    public function test_the_next_key_is_accepted_beside_the_current_one(): void
    {
        $signature = $this->signer()->sign('x');
        $other = tempnam(sys_get_temp_dir(), 'bk').'.pem';
        file_put_contents($other, openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key']);

        try {
            $this->assertFalse((new Signer($this->privateKeyPath, $other))->verify('x', $signature));
            $this->assertTrue((new Signer($this->privateKeyPath, $other, null, $this->publicKeyPath))->verify('x', $signature));
            $this->assertFalse((new Signer($this->privateKeyPath, $other, null, $this->publicKeyPath))->verify('y', $signature));
        } finally {
            @unlink($other);
        }
    }

    /** A wrong path to the next key must not wait for the day Borica switches. */
    public function test_an_unreadable_next_key_stops_the_first_request(): void
    {
        $signer = new Signer($this->privateKeyPath, $this->publicKeyPath, null, '/no/such/next.cer');

        $this->assertFalse($signer->isConfigured());
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('/no/such/next.cer');

        (new Borica(['terminal' => 'V1800001'], $signer))->status('000042', Trtype::SALE);
    }

    /** The key check before every request used to leave its own error for sign() to report. */
    public function test_a_bad_private_key_is_not_blamed_on_something_else(): void
    {
        (new Signer($this->privateKeyPath, $this->publicKeyPath))->verify('x', 'AA');

        try {
            (new Signer('/no/such.key', $this->publicKeyPath))->sign('x');
            $this->fail('No exception.');
        } catch (SignatureException $e) {
            $this->assertStringNotContainsString('signature length', $e->getMessage());
        }
    }
}
