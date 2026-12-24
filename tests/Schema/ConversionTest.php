<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Schema;

use EasySwoole\HttpAnnotation\Enum\ParamType as Type;
use EasySwoole\HttpAnnotation\Schema\{ValueConverter, ConversionFailure};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConversionTest extends TestCase
{
    public static function conversions(): iterable
    {
        yield [Type::INT, ' 1 ', 1];
        yield [Type::INT, '+0', 0];
        yield [Type::INT, (string) PHP_INT_MAX, PHP_INT_MAX];
        yield [Type::FLOAT, '1e3', 1000.0];
        yield [Type::FLOAT, 0, 0.0];
        yield [Type::STRING, '007', '007'];
        yield [Type::STRING, 2, '2'];
        yield [Type::BOOL, 'FaLsE', false];
        yield [Type::BOOL, 1, true];
        yield [Type::BOOL, '0', false];
    }

    #[DataProvider('conversions')]
    public function testConversion(Type $type, mixed $input, mixed $expected): void
    {
        self::assertSame($expected, ValueConverter::convert($type, $input));
    }

    public static function invalid(): iterable
    {
        foreach (['01', '1.0', 1.0, true, '1e3', PHP_INT_MAX . '0'] as $value) {
            yield [Type::INT, $value];
        }
        foreach (['', true, '1e999', '-INF', NAN, INF] as $value) {
            yield [Type::FLOAT, $value];
        }
        foreach ([true, false, [], new \stdClass(), INF] as $value) {
            yield [Type::STRING, $value];
        }
        foreach ([' false ', '', 'yes', 2, 1.0, 'off'] as $value) {
            yield [Type::BOOL, $value];
        }
    }

    #[DataProvider('invalid')]
    public function testConversionFailure(Type $type, mixed $input): void
    {
        $this->expectException(ConversionFailure::class);
        $this->expectExceptionMessage('type.' . strtolower($type->name));
        ValueConverter::convert($type, $input);
    }
}
