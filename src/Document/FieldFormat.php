<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use BackedEnum;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Exception\Annotation;

final class FieldFormat
{
    public static function normalizeExamples(array|string|int|float|bool|null $examples): array
    {
        $result = [];
        foreach (is_array($examples) ? $examples : [$examples] as $key => $value) {
            $result[] = [
                'description' => is_string($key) ? $key : null,
                'value' => $value,
                'text' => self::text($value),
            ];
        }
        return $result;
    }

    /** @param class-string<BackedEnum> $class */
    public static function enumCases(string $class): array
    {
        return array_map(
            static fn(BackedEnum $case) => [
                'name' => $case->name, 'value' => $case->value, 'text' => self::text($case->value),
            ],
            $class::cases(),
        );
    }

    /** @return array{value: mixed, text: string} */
    public static function matchValue(mixed $value): array
    {
        if ($value instanceof \BackedEnum) {
            return [
                'value' => $value->value,
                'text' => (new \ReflectionClass($value))->getShortName() . '::' . $value->name,
            ];
        }
        if (is_object($value)) {
            throw new Annotation('匹配值中的对象只支持有值枚举');
        }
        if (!is_array($value)) {
            return ['value' => $value, 'text' => self::text($value)];
        }

        $list = array_is_list($value);
        $values = $parts = [];
        foreach ($value as $key => $item) {
            $entry = self::matchValue($item);
            $values[$key] = $entry['value'];
            $parts[] = ($list ? '' : self::text((string) $key) . ': ') . $entry['text'];
        }
        $body = implode(', ', $parts);
        return ['value' => $values, 'text' => $list ? "[$body]" : '{' . $body . '}'];
    }

    public static function text(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public static function description(string|Text|Markdown|null $description): array
    {
        return [
            'description' => is_object($description) ? $description->toString() : $description,
            'isMarkdown' => $description instanceof Markdown,
        ];
    }
}
