<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Text;

final class MoneyTest extends TestCase
{
    public function testNumberTokensFormatExactlyWithoutAFloat(): void
    {
        $cases = [
            '0.1' => '0.100000',
            '1234.56789' => '1234.567890',
            '0.000001' => '0.000001',
            '0.0000005' => '0.000001',
            '0.0000004' => '0.000000',
            '1e-6' => '0.000001',
            '1E+2' => '100.000000',
            '-0.5' => '-0.500000',
            '-0.0000001' => '0.000000',
            '123456789012345678.123456' => '123456789012345678.123456',
            '99.9999999' => '100.000000',
            '5' => '5.000000',
        ];
        foreach ($cases as $token => $want) {
            self::assertSame($want, Money::fromNumberText((string) $token), (string) $token);
        }
        self::assertNull(Money::fromNumberText('1e999'));
        self::assertNull(Money::fromNumberText('abc'));
    }

    public function testServerStringsAreKeptPaddedNeverRounded(): void
    {
        self::assertSame('0.950000', Money::from('0.95'));
        self::assertSame('12.000000', Money::from('12'));
        self::assertSame('0.1234567', Money::from('0.1234567'));
        self::assertSame('1.000000', Money::from(1));
        self::assertSame('0.100000', Money::from(0.1));
        self::assertNull(Money::from('1,5'));
        self::assertNull(Money::from(null));
        self::assertNull(Money::from(['1']));
    }

    public function testJsonDecodeMarksFractionalNumbersOnlyAndUnmarkGivesExactText(): void
    {
        [$ok, $v] = Json::decode('{"a":0.1,"b":2,"c":"0.5 \"quoted 1.5\"","d":[1.25,-3e2],"e":{"x":"1.0"},"big":12345678901234567890}');
        self::assertTrue($ok);
        self::assertTrue(Json::isMarked($v['a']));
        self::assertSame('0.100000', Money::from($v['a']));
        self::assertSame(2, $v['b']);
        self::assertSame('0.5 "quoted 1.5"', $v['c'], 'numbers inside strings are untouched');
        self::assertSame('-300.000000', Money::from($v['d'][1]));
        self::assertSame('1.0', $v['e']['x']);
        self::assertSame('12345678901234567890', $v['big'], 'big ints come back as strings');
        $raw = Json::unmark($v);
        self::assertSame('0.1', $raw['a']);
        self::assertSame(['1.25', '-3e2'], $raw['d']);
        self::assertSame('-300.000000', Money::from($raw['d'][1]), 'an exponent text still reads as money');
        self::assertSame([false, null], Json::decode('not json'));
        self::assertSame([false, null], Json::decode(''));
        self::assertSame([false, null], Json::decode('<html>502 Bad Gateway 1.5</html>'));
    }

    public function testIsDecimalString(): void
    {
        foreach (['0.950000', '12', '0.1'] as $ok) {
            self::assertTrue(Money::isDecimalString($ok), $ok);
        }
        foreach (['', '-1.0', '1e3', ' 1.0', '1.', '.5', 0.95, 1, null] as $bad) {
            self::assertFalse(Money::isDecimalString($bad), var_export($bad, true));
        }
    }

    public function testTextFoldWorksWithAndWithoutIntlAndMbstring(): void
    {
        foreach ([true, false] as $useExtensions) {
            self::assertSame('cafe creme', Text::fold('  Café   CRÈME ', $useExtensions));
            self::assertSame('pokemon cards', Text::fold('Pokémon Cards', $useExtensions));
            self::assertSame('sdk bench', Text::fold('SDK Bench', $useExtensions));
            self::assertSame('strasse', Text::fold('Straße', $useExtensions));
        }
    }
}
