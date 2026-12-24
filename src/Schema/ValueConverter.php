<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use BackedEnum;
use EasySwoole\HttpAnnotation\Enum\ParamType;

final class ValueConverter
{
    public static function convert(ParamType $type, mixed $value): string|int|float|bool
    {
        return match ($type) {
            ParamType::STRING => self::stringValue($value),
            ParamType::INT => self::intValue($value),
            ParamType::FLOAT => self::floatValue($value),
            ParamType::BOOL => match (is_string($value) ? strtolower($value) : $value) {
                false, 0, '0', 'false' => false,
                true, 1, '1', 'true' => true,
                default => throw new ConversionFailure('type.bool'),
            },
        };
    }

    /** @param class-string<BackedEnum> $class */
    public static function convertEnum(string $class, ParamType $type, mixed $value): BackedEnum
    {
        if ($value instanceof $class) {
            return $value;
        }
        if ($value instanceof \UnitEnum) {
            throw new ConversionFailure('type.enum');
        }
        $scalar = self::convert($type, $value);
        return $class::tryFrom($scalar) ?? throw new ConversionFailure('type.enum');
    }

    private static function stringValue(mixed $value): string
    {
        if (is_string($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return (string) $value;
        }
        throw new ConversionFailure('type.string');
    }

    private static function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ($number = filter_var($value, FILTER_VALIDATE_INT)) !== false) {
            return $number;
        }
        throw new ConversionFailure('type.int');
    }

    private static function floatValue(mixed $value): float
    {
        $number = is_string($value) ? filter_var($value, FILTER_VALIDATE_FLOAT) : $value;
        if (is_int($number) || (is_float($number) && is_finite($number))) {
            return (float) $number;
        }
        throw new ConversionFailure('type.float');
    }
}
