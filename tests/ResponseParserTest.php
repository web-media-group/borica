<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Tests;

use IvoWmg\Borica\Responses\ResponseParser;
use PHPUnit\Framework\TestCase;

class ResponseParserTest extends TestCase
{
    public function test_it_reads_every_shape_the_gateway_has_used(): void
    {
        $expected = ['ACTION' => '0', 'RC' => '00', 'STATUSMSG' => 'Approved'];
        $json = json_encode($expected);

        foreach ([
            $json,
            "\n ".$json." \n",
            '<html><body><div>'.$json.'</div></body></html>',
            '<style>a { color: red }</style><div class="x">'.$json.'</div><script>if (a) { b() }</script>',
            http_build_query($expected),
            "ACTION = 0\r\nRC=00\r\nSTATUSMSG=Approved",
        ] as $body) {
            $this->assertSame($expected, ResponseParser::parse($body), $body);
        }
    }

    public function test_what_is_not_an_answer_has_no_result(): void
    {
        foreach (['', '   ', '<html>502 Bad Gateway</html>', '<style>a{b:c}</style><p class="x">502</p>', 'null', '{"ACTION":'] as $body) {
            $this->assertArrayNotHasKey('RC', ResponseParser::parse($body), $body);
        }
    }

    public function test_values_are_strings_and_nesting_is_dropped(): void
    {
        $this->assertSame(['RC' => '-17', 'RRN' => ''], ResponseParser::parse('{"RC":-17,"RRN":null,"ORDER":["x"]}'));
    }
}
