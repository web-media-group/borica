<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Tests;

use IvoWmg\Borica\Borica;
use IvoWmg\Borica\Exceptions\BoricaException;
use IvoWmg\Borica\Exceptions\OutcomeUnknownException;
use IvoWmg\Borica\Exceptions\SignatureException;
use IvoWmg\Borica\HttpClient;
use IvoWmg\Borica\Logging\Logs;
use IvoWmg\Borica\MerchantInfo;
use IvoWmg\Borica\Mpay;
use IvoWmg\Borica\Responses\Response;
use IvoWmg\Borica\Signature\SignatureBuilder;
use IvoWmg\Borica\Signature\Signs;
use IvoWmg\Borica\Trtype;
use PHPUnit\Framework\TestCase;

/**
 * End to end bar the network and the RSA: build a request, hand the fields to
 * a gateway that answers them, read the reply back.
 *
 * The signer is faked so these stay about which source string gets signed
 * rather than about openssl. [[SignerTest]] covers the real algorithm.
 */
class BoricaTest extends TestCase
{
    private FakeSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->signer = new FakeSigner;
    }

    private function borica(?HttpClient $http = null): Borica
    {
        return new Borica($this->config(), $this->signer, $http);
    }

    /** @return array<string, string> */
    private function config(): array
    {
        return [
            'terminal' => 'V1800001',
            'merchant_id' => '1234567890',
            'merchant_name' => 'Test Shop',
            'merchant_url' => 'https://example.com',
            'email' => 'shop@example.com',
            'country' => 'BG',
            'currency' => 'EUR',
            'url' => 'https://gateway.invalid/cgi_link',
            'backref_url' => 'https://example.com/callback',
        ];
    }

    private function info(): MerchantInfo
    {
        return new MerchantInfo('a@b.bg', 'Ivan Petrov', 'Vitosha 1');
    }

    /** A callback: what the customer's browser brings back, signed by the gateway. */
    private function fromBrowser(array $data): Response
    {
        $data += ['TERMINAL' => 'V1800001', 'TRTYPE' => '1', 'ORDER' => '000042', 'AMOUNT' => '1.00', 'CURRENCY' => 'EUR'];
        $data['P_SIGN'] = $this->signer->sign(SignatureBuilder::responseSource($data));

        return $this->borica()->response($data);
    }

    /** A gateway that signs whatever it is told to say. */
    private function gateway(array $response): HttpClient
    {
        return new class($response, $this->signer) implements HttpClient
        {
            public array $received = [];

            public function __construct(private array $response, private FakeSigner $signer) {}

            public function post(string $url, array $fields): string
            {
                $this->received = $fields;

                $body = $this->response + [
                    'TERMINAL' => $fields['TERMINAL'],
                    'TRTYPE' => $fields['TRTYPE'],
                    'ORDER' => $fields['ORDER'],
                    'AMOUNT' => $fields['AMOUNT'] ?? '',
                    'CURRENCY' => $fields['CURRENCY'] ?? '',
                    'TIMESTAMP' => $fields['TIMESTAMP'] ?? '',
                    'NONCE' => $fields['NONCE'],
                ];

                $body['P_SIGN'] = $this->signer->sign(SignatureBuilder::responseSource($body));

                return json_encode($body);
            }
        };
    }

    public function test_a_registration_is_signed_and_verifiable(): void
    {
        $fields = $this->borica()->registration(
            trtype: Trtype::PREAUTH,
            order: '000042',
            amount: '25.5',
            description: 'Order 42',
            info: new MerchantInfo('a@b.bg', 'Иван Петров', 'бул. Витоша № 1'),
        );

        $this->assertSame('25.50', $fields['AMOUNT'], 'Two decimals, or RC -10.');
        $this->assertSame('EUR', $fields['CURRENCY']);
        $this->assertSame('000042', $fields['ORDER']);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{32}$/', $fields['NONCE']);
        $this->assertMatchesRegularExpression('/^\d{14}$/', $fields['TIMESTAMP']);

        $this->assertTrue($this->signer->verify(
            SignatureBuilder::requestSource($fields),
            $fields['P_SIGN']
        ));

        $info = MerchantInfo::decode($fields['M_INFO']);
        $this->assertSame('Ivan Petrov', $info['cardholderName']);
        $this->assertSame('bul. Vitosha No 1', $info['billAddrLine1']);
    }

    /** Six digits, always. A silent truncation here attaches money to the wrong order. */
    public function test_it_refuses_an_order_that_is_not_six_digits(): void
    {
        $this->expectException(BoricaException::class);

        $this->borica()->registration(Trtype::SALE, '42', '1.00', 'x', $this->info());
    }

    public function test_a_verified_success_is_reported_as_one(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00', 'RRN' => '028601253152']);

        $response = $this->borica($gateway)->complete('000042', '25.50', '028601253152', 'ABC');

        $this->assertTrue($response->isVerified());
        $this->assertTrue($response->isSuccess());
        $this->assertSame('028601253152', $response->rrn());
    }

    /** Success is ACTION 0 and RC 00. A duplicate is asked about: not trusted, and not cancelled. */
    public function test_action_one_with_rc_zero_is_a_duplicate_to_ask_about(): void
    {
        $response = $this->borica($this->gateway(['ACTION' => '1', 'RC' => '00']))->status('000042', Trtype::SALE);

        $this->assertFalse($response->isSuccess());
        $this->assertTrue($response->isDuplicate());
        $this->assertFalse($response->isFinalFailure());
        $this->assertFalse($response->isSettledFailure(1000));
        $this->assertTrue($response->needsStatusCheck());
    }

    /** Tables 6, 8 and 9 mark these mandatory for 21, 22 and 24. */
    public function test_management_requests_carry_every_mandatory_field(): void
    {
        $calls = [
            '21' => fn ($b) => $b->complete('000042', '1.00', 'R', 'I'),
            '22' => fn ($b) => $b->reverse('000042', '1.00', 'R', 'I'),
            '24' => fn ($b) => $b->refund('000042', '1.00', 'R', 'I', 'Връщане'),
        ];

        foreach ($calls as $trtype => $call) {
            $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
            $call($this->borica($gateway));
            $sent = $gateway->received;

            foreach (['TERMINAL', 'AMOUNT', 'CURRENCY', 'ORDER', 'DESC', 'MERCHANT', 'MERCH_NAME', 'ADDENDUM',
                'AD.CUST_BOR_ORDER_ID', 'RRN', 'INT_REF', 'TIMESTAMP', 'NONCE', 'P_SIGN'] as $field) {
                $this->assertNotEmpty($sent[$field] ?? '', $field.' is missing from TRTYPE '.$trtype);
            }

            $this->assertSame((string) $trtype, $sent['TRTYPE']);
            $this->assertSame($trtype === 24 ? 'Връщане' : 'Order 000042', $sent['DESC']);
        }
    }

    /** The customer pressed Back, then went on and paid. Only a late status check settles it. */
    public function test_a_negative_code_is_settled_only_by_a_late_status_check(): void
    {
        $answer = ['ACTION' => '3', 'RC' => '-19'];

        $callback = $this->fromBrowser($answer);
        $this->assertTrue($callback->isVerified());
        $this->assertFalse($callback->isFinalFailure());
        $this->assertTrue($callback->needsStatusCheck());
        $this->assertFalse($callback->isSettledFailure(1000), 'Only a status check can settle it.');

        $status = $this->borica($this->gateway($answer))->status('000042', Trtype::SALE);
        $this->assertFalse($status->isSettledFailure(960));
        $this->assertTrue($status->isSettledFailure(961));
        $this->assertFalse($status->isSettledFailure(86400), 'The gateway has forgotten by then.');
    }

    /** §6.5: "-20 Invalid amount" on a completion. No browser, no Back button: it is over. */
    public function test_a_direct_refusal_of_an_operation_is_final_at_once(): void
    {
        $answer = ['ACTION' => '3', 'RC' => '-20'];

        $this->assertTrue($this->borica($this->gateway($answer))->complete('000042', '1.00', 'R', 'I')->isFinalFailure());
        $this->assertTrue($this->borica($this->gateway($answer))->refund('000042', '1.00', 'R', 'I')->isFinalFailure());
        $this->assertTrue($this->borica($this->gateway($answer))->charge('tok', '000042', '1.00', 'x')->isFinalFailure());

        $this->assertFalse($this->fromBrowser($answer)->isFinalFailure(), 'A callback can still change.');
        $this->assertFalse($this->borica($this->gateway($answer))->status('000042', Trtype::SALE)->isFinalFailure());
    }

    /** A broken link says nothing about whether the money moved. */
    public function test_an_operation_in_doubt_is_not_final(): void
    {
        foreach (['-3', '-4', '-5', '-17', '-21', '-24', '-31', '-48'] as $rc) {
            $response = $this->borica($this->gateway(['ACTION' => '3', 'RC' => $rc]))->charge('tok', '000042', '1.00', 'x');

            $this->assertFalse($response->isFinalFailure(), $rc);
            $this->assertTrue($response->needsStatusCheck(), $rc);
        }
    }

    /** ACTION 21: the gateway is retrying with strong authentication by itself. */
    public function test_a_soft_decline_is_not_final_while_the_gateway_retries(): void
    {
        $response = $this->borica($this->gateway(['ACTION' => '21', 'RC' => '1A']))->status('000042', Trtype::SALE);

        $this->assertFalse($response->isFinalFailure());
        $this->assertFalse($response->isSettledFailure(60));
        $this->assertTrue($response->isSettledFailure(961));
    }

    public function test_an_unverified_answer_settles_nothing(): void
    {
        $response = $this->borica()->response(['ACTION' => '2', 'RC' => '05', 'TRTYPE' => '90']);

        $this->assertFalse($response->isFinalFailure());
        $this->assertFalse($response->isSettledFailure(1000));
        $this->assertTrue($response->needsStatusCheck());
    }

    public function test_the_issuers_message_to_the_cardholder_is_exposed(): void
    {
        $this->assertSame('Call us', $this->borica()->response(['CARDHOLDERINFO' => ' Call us '])->cardholderInfo());
        $this->assertNull($this->borica()->response(['CARDHOLDERINFO' => ''])->cardholderInfo());
    }

    public function test_a_tampered_response_does_not_verify(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $response = $this->borica($gateway)->complete('000042', '25.50', 'R', 'I');

        $tampered = $response->all();
        $tampered['AMOUNT'] = '2550.00';

        $this->assertFalse($this->borica()->response($tampered)->isVerified());
    }

    /**
     * A signature proves the sender, not the sum. This is the check that stops
     * a genuinely signed reply for 1.00 from authorizing an order of 100.00.
     */
    public function test_amount_is_checked_separately_from_the_signature(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $response = $this->borica($gateway)->complete('000042', '1.00', 'R', 'I');

        $this->assertTrue($response->isSuccess());
        $this->assertFalse($response->matches('100.00', 'EUR'));
        $this->assertTrue($response->matches('1.00', 'EUR'));
    }

    /** Borica works to two decimals; a three-decimal column must not cause a false mismatch. */
    public function test_amount_comparison_tolerates_a_third_decimal(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $response = $this->borica($gateway)->complete('000042', '40.67', 'R', 'I');

        $this->assertTrue($response->matches('40.670', 'EUR'));
        $this->assertTrue($response->matches(40.674, 'EUR'));
    }

    public function test_in_progress_codes_are_not_failures(): void
    {
        foreach (['-31', '-33', '-39', '-40'] as $rc) {
            $response = $this->borica($this->gateway(['ACTION' => '0', 'RC' => $rc]))
                ->complete('000042', '1.00', 'R', 'I');

            $this->assertTrue($response->isInProgress(), $rc.' must read as in progress');
            $this->assertFalse($response->isFinalFailure(), $rc.' must never reach the cancel path');
        }
    }

    /**
     * -24 reads like a hard error and is not one. Of 131 production orders
     * that saw it, seven went on to pay: cancelling here would have taken
     * their money and cancelled their order.
     */
    public function test_minus_twenty_four_is_not_a_final_failure(): void
    {
        $response = $this->borica($this->gateway(['ACTION' => '3', 'RC' => '-24']))
            ->complete('000042', '1.00', 'R', 'I');

        $this->assertTrue($response->isInProgress());
        $this->assertFalse($response->isFinalFailure());
        $this->assertFalse($response->isSuccess());
    }

    /** Positive codes are the issuer's answer, and final. */
    public function test_issuer_declines_are_final(): void
    {
        foreach (['05' => '2', '51' => '2', '54' => '2', '65' => '2', '1A' => '2', 'N7' => '2', 'R0' => '2'] as $rc => $action) {
            $response = $this->borica($this->gateway(['ACTION' => $action, 'RC' => $rc]))
                ->complete('000042', '1.00', 'R', 'I');

            $this->assertTrue($response->isFinalFailure(), 'RC '.$rc.' must be final');
            $this->assertFalse($response->needsStatusCheck());
        }
    }

    /** An abandoned payment page expires as -20 about fifteen minutes in. */
    public function test_an_expired_transaction_is_settled_by_a_status_check(): void
    {
        $response = $this->borica($this->gateway(['ACTION' => '2', 'RC' => '-20']))->status('000042', Trtype::SALE);

        $this->assertFalse($response->isFinalFailure());
        $this->assertTrue($response->isSettledFailure(1000));
        $this->assertStringContainsString('abandoned', $response->message());
    }

    public function test_duplicates_are_neither_success_nor_final_failure(): void
    {
        $response = $this->borica($this->gateway(['ACTION' => '0', 'RC' => '-21']))
            ->complete('000042', '1.00', 'R', 'I');

        $this->assertTrue($response->isDuplicate());
        $this->assertFalse($response->isSuccess());
        $this->assertFalse($response->isFinalFailure());
    }

    /** The MIT signature carries the token; the initial one cannot. */
    public function test_a_tokenized_charge_signs_with_the_token(): void
    {
        $token = 'ABCDEF01-2345-6789-ABCD-EF0123456789';
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);

        $this->borica($gateway)->charge($token, '000042', '19.99', 'Subscription');

        $sent = $gateway->received;
        $this->assertSame($token, $sent['MERCH_TOKEN_ID']);
        $this->assertSame('M', $sent['MERCH_TRAN_STATE']);
        $this->assertArrayNotHasKey('MK_TOKEN', $sent, 'MK_TOKEN belongs to the initial transaction only.');

        $this->assertTrue(
            $this->signer->verify(SignatureBuilder::requestSource($sent, $token), $sent['P_SIGN']),
            'An MIT signed without the token is answered RC -17.'
        );
    }

    public function test_the_initial_tokenized_request_asks_for_a_token(): void
    {
        $fields = $this->borica()->initialTokenized('000042', '0.01', 'Trial', $this->info());

        $this->assertSame('MERCH', $fields['MK_TOKEN']);
        $this->assertSame('S', $fields['MERCH_TRAN_STATE']);
        $this->assertArrayNotHasKey('MERCH_TOKEN_ID', $fields);
        $this->assertTrue($this->signer->verify(
            SignatureBuilder::requestSource($fields),
            $fields['P_SIGN']
        ));
    }

    public function test_a_status_request_omits_amount_and_signs_over_four_fields(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);

        $this->borica($gateway)->status('000042', Trtype::SALE);

        $sent = $gateway->received;
        $this->assertArrayNotHasKey('AMOUNT', $sent);
        $this->assertTrue($this->signer->verify(
            SignatureBuilder::statusRequestSource($sent),
            $sent['P_SIGN']
        ));
    }

    public function test_a_response_without_a_signature_is_not_verified(): void
    {
        $this->assertFalse($this->borica()->response(['ACTION' => '0', 'RC' => '00'])->isVerified());
    }

    /** Nothing that identifies a card may reach a log. */
    public function test_secrets_are_kept_out_of_the_loggable_payload(): void
    {
        $response = $this->borica()->response([
            'ACTION' => '0', 'RC' => '00', 'P_SIGN' => 'DEAD',
            'CARD' => '4111111111111111', 'MERCH_TOKEN_ID' => 'tok',
        ]);

        $this->assertSame(['ACTION', 'RC'], array_values(array_intersect(array_keys($response->loggable()), ['ACTION', 'RC', 'P_SIGN', 'PAN'])));
        $this->assertStringNotContainsString('411111', json_encode($response->loggable()));
    }

    /** Borica signs for every merchant with one key: a genuine reply to somebody else's terminal is not ours. */
    public function test_a_reply_to_another_terminal_is_not_verified(): void
    {
        $paid = ['ACTION' => '0', 'RC' => '00'];

        $this->assertTrue($this->fromBrowser($paid)->isSuccess());

        foreach (['V9999999', ''] as $terminal) {
            $foreign = $this->fromBrowser($paid + ['TERMINAL' => $terminal]);

            $this->assertFalse($foreign->isVerified());
            $this->assertFalse($foreign->isSuccess());
        }
    }

    public function test_a_callback_is_tied_to_the_attempt_it_answers(): void
    {
        $request = $this->borica()->registration(Trtype::SALE, '000042', '1.00', 'x', $this->info());
        $paid = ['ACTION' => '0', 'RC' => '00', 'NONCE' => $request['NONCE']];

        $this->assertTrue($this->fromBrowser($paid)->answers($request));
        $this->assertFalse($this->fromBrowser(['NONCE' => str_repeat('A', 32)] + $paid)->answers($request));
        $this->assertFalse($this->fromBrowser(['AMOUNT' => '0.50'] + $paid)->answers($request));
        $this->assertFalse($this->fromBrowser(['ORDER' => '000043'] + $paid)->answers($request));
        $this->assertFalse($this->fromBrowser($paid)->answers(['NONCE' => ''] + $request), 'Not stored means not checked.');

        $refused = ['ACTION' => '3', 'RC' => '-19', 'AMOUNT' => '', 'CURRENCY' => 'USD'];
        $this->assertTrue($this->fromBrowser($refused + $paid)->answers($request), 'A refusal may come without the sum.');
        $this->assertFalse($this->fromBrowser(['NONCE' => 'B'] + $refused + $paid)->answers($request));
    }

    public function test_a_field_sent_as_an_array_is_a_forgery(): void
    {
        $response = $this->borica()->response(['ORDER' => ['x'], 'RC' => '00', 'ACTION' => '0', 'P_SIGN' => 'AA']);

        $this->assertFalse($response->isVerified());
        $this->assertSame('', $response->order());
    }

    public function test_an_amount_that_is_not_a_plain_number_is_refused(): void
    {
        foreach (['10,50', '1 250.00', '1,250.00', 'abc', '', '-5', '1e3', "1.00\n"] as $amount) {
            $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);

            try {
                $this->borica($gateway)->complete('000042', $amount, 'R', 'I');
                $this->fail('Accepted: '.$amount);
            } catch (BoricaException) {
                $this->assertSame([], $gateway->received);
            }
        }

        $this->assertSame('40.67', $this->borica()->registration('1', '000042', '40.674', 'x', $this->info())['AMOUNT']);
        $this->assertFalse($this->fromBrowser(['AMOUNT' => '10.00'])->matches('10,50', 'EUR'));
    }

    /** There is one attempt at each: a request that must fail is not sent. */
    public function test_an_operation_without_its_mandatory_fields_is_not_sent(): void
    {
        foreach ([['42', '1.00', 'R', 'I'], ['000042', '1.00', '', 'I'], ['000042', '1.00', 'R', ' '], ['000042', '0.00', 'R', 'I']] as $arguments) {
            $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);

            try {
                $this->borica($gateway)->refund(...$arguments);
                $this->fail('Sent: '.implode('|', $arguments));
            } catch (BoricaException) {
                $this->assertSame([], $gateway->received);
            }
        }
    }

    public function test_a_broken_connection_is_an_unknown_outcome(): void
    {
        $broken = new class implements HttpClient
        {
            public function post(string $url, array $fields): string
            {
                throw new \LogicException('timed out');
            }
        };

        $this->expectException(OutcomeUnknownException::class);
        $this->expectExceptionMessage('TRTYPE 1, ORDER 000042');

        $this->borica($broken)->charge('tok', '000042', '1.00', 'x');
    }

    /** The key used to be read after the charge: money taken, and an error that looked like nothing was sent. */
    public function test_nothing_is_sent_when_the_answer_could_not_be_verified(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $signer = $this->signerFailingAfter(0);

        try {
            (new Borica($this->config(), $signer, $gateway))->charge('tok', '000042', '1.00', 'x');
            $this->fail('Sent without a readable key.');
        } catch (SignatureException) {
            $this->assertSame([], $gateway->received);
        }

        $this->expectException(SignatureException::class);
        (new Borica($this->config(), $signer))->registration('1', '000042', '1.00', 'x', $this->info());
    }

    public function test_a_key_lost_after_sending_is_an_unknown_outcome_and_is_logged(): void
    {
        $log = new class implements Logs
        {
            public array $rows = [];

            public function record(string $direction, array $fields, bool $verified = true): void
            {
                $this->rows[] = [$direction, $verified];
            }
        };

        try {
            (new Borica($this->config(), $this->signerFailingAfter(1), $this->gateway(['ACTION' => '0', 'RC' => '00']), $log))
                ->charge('tok', '000042', '1.00', 'x');
            $this->fail('No exception.');
        } catch (OutcomeUnknownException) {
            $this->assertSame([[Logs::REQUEST, true], [Logs::RESPONSE, false]], $log->rows);
        }
    }

    private function signerFailingAfter(int $verifications): Signs
    {
        return new class($verifications) implements Signs
        {
            public function __construct(private int $left) {}

            public function sign(string $source): string
            {
                return 'AA';
            }

            public function verify(string $source, string $pSign): bool
            {
                if ($this->left-- <= 0) {
                    throw new SignatureException('no key');
                }

                return false;
            }
        };
    }

    public function test_a_blank_description_does_not_cost_the_attempt(): void
    {
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $this->borica($gateway)->refund('000042', '1.00', 'R', 'I', ' ');
        $this->assertSame('Order 000042', $gateway->received['DESC']);

        $this->expectExceptionMessage('MERCH_NAME is mandatory');
        (new Borica(['merchant_name' => ''] + $this->config(), $this->signer, $gateway))->refund('000042', '1.00', 'R', 'I');
    }

    public function test_the_shop_number_follows_order_for_the_bank_statement(): void
    {
        $fields = $this->borica()->registration('1', '000035', '1.00', 'x', $this->info(), orderNumber: '2000035');
        $this->assertSame('0000352000035', $fields['AD.CUST_BOR_ORDER_ID']);
        $this->assertSame('000035', $fields['ORDER']);

        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $this->borica($gateway)->refund('000035', '1.00', 'R', 'I', orderNumber: '2000035');
        $this->assertSame('0000352000035', $gateway->received['AD.CUST_BOR_ORDER_ID']);

        foreach (['1;2', 'Поръчка', '12345678901234567'] as $number) {
            try {
                $this->borica()->registration('1', '000035', '1.00', 'x', $this->info(), orderNumber: $number);
                $this->fail('Accepted: '.$number);
            } catch (BoricaException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_mpay_is_sent_only_when_asked_and_stays_out_of_the_signature(): void
    {
        $this->assertArrayNotHasKey('MPAY', $this->borica()->registration('1', '000042', '1.00', 'x', $this->info()));

        $fields = $this->borica()->registration('1', '000042', '1.00', 'x', $this->info(), mpay: Mpay::GOOGLE_PAY);
        $this->assertSame('G', $fields['MPAY']);
        $this->assertSame(SignatureBuilder::requestSource($fields), end($this->signer->signed));

        $this->expectException(BoricaException::class);
        $this->borica()->registration('1', '000042', '1.00', 'x', $this->info(), mpay: 'X');
    }

    public function test_the_shopper_is_not_told_a_duplicate_was_approved(): void
    {
        $this->assertSame('Payment approved.', $this->fromBrowser(['ACTION' => '0', 'RC' => '00'])->customerMessage());

        foreach ([['1', '00'], ['3', '-32'], ['3', '-21']] as [$action, $rc]) {
            $this->assertStringContainsString('checking', $this->fromBrowser(['ACTION' => $action, 'RC' => $rc])->customerMessage());
        }
    }

    /** A 502 after the card was charged used to look like an ordinary refusal. */
    public function test_an_operation_without_a_verified_answer_is_an_unknown_outcome(): void
    {
        $answers = [
            '<html>502 Bad Gateway</html>',
            '',
            '{"ACTION":"0","RC":"00","TERMINAL":"V1800001","P_SIGN":"AA"}',
            '{"ACTION":"3","RC":"-17"}',
        ];

        foreach ($answers as $body) {
            $borica = $this->borica(new class($body) implements HttpClient
            {
                public function __construct(private string $body) {}

                public function post(string $url, array $fields): string
                {
                    return $this->body;
                }
            });

            foreach ([
                fn () => $borica->charge('tok', '000042', '1.00', 'x'),
                fn () => $borica->complete('000042', '1.00', 'R', 'I'),
                fn () => $borica->reverse('000042', '1.00', 'R', 'I'),
                fn () => $borica->refund('000042', '1.00', 'R', 'I'),
                fn () => $borica->revokeToken('tok', '000042'),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Returned for: '.$body);
                } catch (OutcomeUnknownException $e) {
                    $this->assertFalse($e->response->isVerified());
                }
            }

            $this->assertFalse($borica->status('000042', Trtype::SALE)->isVerified(), 'Asking again is safe.');
        }
    }

    public function test_the_offset_is_the_shops_and_the_language_is_optional(): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            $fields = $this->borica()->registration('1', '000042', '1.00', 'x', $this->info());
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertContains($fields['MERCH_GMT'], ['+02', '+03']);
        $this->assertArrayNotHasKey('LANG', $fields);
        $this->assertSame('EN', $this->borica()->registration('1', '000042', '1.00', 'x', $this->info(), language: 'en')['LANG']);

        $this->expectException(BoricaException::class);
        $this->borica()->registration('1', '000042', '1.00', 'x', $this->info(), language: 'DE');
    }

    public function test_the_token_stays_out_of_stack_traces(): void
    {
        $before = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->borica($this->gateway([]))->charge('secret-token', '42', '1.00', 'x');
            $this->fail('No exception.');
        } catch (BoricaException $e) {
            $this->assertStringNotContainsString('secret-token', print_r(array_column($e->getTrace(), 'args'), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    /** What is known to be wrong before sending is not an unknown outcome, and leaves no "request" in the log. */
    public function test_a_misconfigured_package_sends_and_logs_nothing(): void
    {
        $log = new class implements Logs
        {
            public array $rows = [];

            public function record(string $direction, array $fields, bool $verified = true): void
            {
                $this->rows[] = $direction;
            }
        };
        $gateway = $this->gateway(['ACTION' => '0', 'RC' => '00']);
        $refund = fn (Borica $borica) => $borica->refund('000042', '1.00', 'R', 'I');
        $status = fn (Borica $borica) => $borica->status('000042', Trtype::SALE);

        foreach ([
            [[], null, $refund],
            [['url' => ''], $gateway, $refund],
            [['currency' => ''], $gateway, $refund],
            [['terminal' => ''], $gateway, $status],
            [['terminal' => ''], $gateway, fn (Borica $borica) => $borica->revokeToken('tok', '000042')],
            [[], $gateway, fn (Borica $borica) => $borica->status('000042', '')],
            [[], $gateway, fn (Borica $borica) => $borica->charge('tok', '000042', '0.004', 'x')],
            [['timezone' => 'Sofia'], $gateway, fn (Borica $borica) => $borica->charge('tok', '000042', '1.00', 'x')],
        ] as $i => [$config, $http, $call]) {
            try {
                $call(new Borica($config + $this->config(), $this->signer, $http, $log));
                $this->fail('Sent: '.$i);
            } catch (BoricaException $e) {
                $this->assertNotInstanceOf(OutcomeUnknownException::class, $e, (string) $i);
            }
        }

        $this->assertSame([], $gateway->received);
        $this->assertSame([], $log->rows);
    }

    public function test_the_optional_settings_may_be_absent(): void
    {
        $config = array_diff_key($this->config(), array_flip(['merchant_url', 'email', 'country', 'backref_url']));
        $fields = (new Borica(['timezone' => ''] + $config, $this->signer))->registration('1', '000042', '1.00', 'x', $this->info());

        $this->assertArrayNotHasKey('BACKREF', $fields);
        $this->assertContains($fields['MERCH_GMT'], ['+02', '+03']);
    }

    /** The README hands it to a queued job. */
    public function test_a_response_survives_the_queue(): void
    {
        $response = $this->fromBrowser(['ACTION' => '0', 'RC' => '00']);

        $this->assertEquals($response, unserialize(serialize($response)));
    }
}
