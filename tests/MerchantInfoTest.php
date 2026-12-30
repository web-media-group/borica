<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Tests;

use IvoWmg\Borica\MerchantInfo;
use IvoWmg\Borica\Support\Latin;
use PHPUnit\Framework\TestCase;

class MerchantInfoTest extends TestCase
{
    public function test_it_carries_exactly_the_four_expected_fields(): void
    {
        $info = new MerchantInfo('a@b.bg', 'Ivan Petrov', 'Vitosha 1', 'Vitosha 2');

        $this->assertSame(
            ['email', 'cardholderName', 'billAddrLine1', 'shipAddrLine1'],
            array_keys($info->toArray())
        );
    }

    /** Cyrillic in these fields is answered with RC -19. */
    public function test_cyrillic_is_transliterated(): void
    {
        $info = new MerchantInfo('a@b.bg', 'Иван Петров', 'бул. Витоша 1');

        $this->assertSame('Ivan Petrov', $info->toArray()['cardholderName']);
        $this->assertSame('bul. Vitosha 1', $info->toArray()['billAddrLine1']);
    }

    /** Characters the table does not cover survive transliteration and fail just as hard. */
    public function test_leftover_non_ascii_is_stripped(): void
    {
        $this->assertSame('No 5', Latin::convert('№ 5'));
        $this->assertSame('Sofiya - Tsentar', Latin::convert('София — Център'));
        $this->assertSame('"Vitosha"', Latin::convert('„Витоша"'));
        $this->assertSame('', Latin::convert('日本語'));
    }

    public function test_shipping_falls_back_to_billing(): void
    {
        $info = new MerchantInfo('a@b.bg', 'Ivan', 'Vitosha 1');

        $this->assertSame('Vitosha 1', $info->toArray()['shipAddrLine1']);
    }

    /** Truncation happens after conversion, when the byte count has settled. */
    public function test_fields_are_truncated_to_their_limits(): void
    {
        $info = new MerchantInfo('a@b.bg', str_repeat('Щ', 40), str_repeat('я', 40));

        $this->assertLessThanOrEqual(
            MerchantInfo::CARDHOLDER_NAME_MAX,
            strlen($info->toArray()['cardholderName'])
        );
        $this->assertLessThanOrEqual(
            MerchantInfo::ADDRESS_MAX,
            strlen($info->toArray()['billAddrLine1'])
        );
    }

    public function test_it_round_trips_through_base64(): void
    {
        $info = new MerchantInfo('a@b.bg', 'Ivan Petrov', 'Vitosha 1');

        $this->assertSame($info->toArray(), MerchantInfo::decode($info->encode()));
    }

    public function test_decoding_rubbish_yields_an_empty_array(): void
    {
        $this->assertSame([], MerchantInfo::decode('not base64 at all !!'));
        $this->assertSame([], MerchantInfo::decode(base64_encode('{not json')));
    }

    public function test_empty_values_are_dropped_rather_than_sent_blank(): void
    {
        $info = new MerchantInfo('a@b.bg', '日本語', 'Vitosha 1');

        $this->assertArrayNotHasKey('cardholderName', $info->toArray());
    }

    public function test_extra_fields_are_opt_in(): void
    {
        $info = (new MerchantInfo('a@b.bg', 'Ivan', 'Vitosha 1'))
            ->with('threeDSRequestorChallengeInd', '01');

        $this->assertSame('01', $info->toArray()['threeDSRequestorChallengeInd']);
    }

    /** The shape comes from the specification: an object, not a string. */
    public function test_a_phone_can_stand_in_for_the_email(): void
    {
        $info = (new MerchantInfo(null, 'Ivan Petrov', 'Vitosha 1'))->withPhone('+359', '893 999 888');
        $sent = MerchantInfo::decode($info->encode());

        $this->assertSame(['cc' => '359', 'subscriber' => '893999888'], $sent['mobilePhone']);
        $this->assertArrayNotHasKey('email', $sent);
        $this->assertSame([], $info->missing());
    }

    public function test_it_names_the_mandatory_data_that_is_missing(): void
    {
        $this->assertSame([], (new MerchantInfo('a@b.bg', 'Иван', 'София'))->missing());
        $this->assertSame(
            ['contact', 'cardholderName', 'address'],
            (new MerchantInfo('', '王', ' '))->withPhone('359', '')->missing()
        );
    }

    public function test_foreign_letters_keep_their_base(): void
    {
        foreach ([
            'José Müller' => 'Jose Muller',
            "Jose\u{0301}" => 'Jose',
            'Рыбаков Пётр' => 'Rybakov Pyotr',
            'Łukasz Ørsted Şahin' => 'Lukasz Orsted Sahin',
            'Weiß' => 'Weiss',
            'Щърков' => 'Shtarkov',
        ] as $name => $expected) {
            $this->assertSame($expected, Latin::convert($name));
        }
    }

    /** Transliterated, it could be somebody else's address. */
    public function test_an_email_that_is_not_latin_is_left_out(): void
    {
        foreach (['иван@abv.bg', 'a b@abv.bg', ' '] as $email) {
            $info = new MerchantInfo($email, 'Ivan', 'Vitosha 1');

            $this->assertArrayNotHasKey('email', $info->toArray());
            $this->assertSame(['contact'], $info->missing());
        }
    }

    public function test_a_phone_loses_its_leading_zeros(): void
    {
        $info = (new MerchantInfo(null, 'Ivan', 'Vitosha 1'))->withPhone('00359', '0893 999 888');

        $this->assertSame(['cc' => '359', 'subscriber' => '893999888'], $info->toArray()['mobilePhone']);
    }

    public function test_a_field_added_later_wins_over_an_empty_one(): void
    {
        $info = (new MerchantInfo(null, 'Ivan', 'Vitosha 1'))->with('email', 'a@b.bg');

        $this->assertSame('a@b.bg', $info->toArray()['email']);
    }
}
