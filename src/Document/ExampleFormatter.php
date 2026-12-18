<?php

namespace EasySwoole\HttpAnnotation\Document;

use DOMDocument;
use DOMXPath;
use JsonException;

/** @internal 请求和响应示例共用的展示格式。 */
final class ExampleFormatter
{
    // 仅格式化展示，不修改 Example 对象的原始内容或实际发送的数据。
    public static function format(string $content): string
    {
        try {
            json_decode($content, flags: JSON_THROW_ON_ERROR);
            return self::formatJson($content);
        } catch (JsonException) {
            // 非 JSON 继续尝试 XML；普通文本和不完整示例原样展示。
        }
        if (!str_starts_with(ltrim($content), '<') || stripos($content, '<!DOCTYPE') !== false) {
            return $content;
        }
        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        if (!$document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return $content;
        }
        // 混合文本或显式保留空白的 XML 不插入缩进，避免改变文本含义。
        $xpath = new DOMXPath($document);
        if ($xpath->query('//*[text()[normalize-space(.) != ""] and *] | //*[@xml:space="preserve"]')->length > 0) {
            return $content;
        }
        $document->formatOutput = true;
        return rtrim($document->saveXML() ?: $content);
    }

    // JSON 已经过语法检查；只调整字符串外的空白，保留大整数、数字精度和重复键。
    private static function formatJson(string $content): string
    {
        $result = '';
        $depth = 0;
        $inString = false;
        $escaped = false;
        $previous = '';
        $length = strlen($content);
        for ($index = 0; $index < $length; $index++) {
            $char = $content[$index];
            if ($inString) {
                $result .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }
            if (str_contains(" \t\r\n", $char)) {
                continue;
            }
            if ($char === '"') {
                $inString = true;
                $result .= $char;
            } elseif ($char === '{' || $char === '[') {
                $depth++;
                $result .= $char;
                $next = $index + 1 + strspn($content, " \t\r\n", $index + 1);
                if (!in_array($content[$next] ?? '', ['}', ']'], true)) {
                    $result .= "\n" . str_repeat('    ', $depth);
                }
            } elseif ($char === '}' || $char === ']') {
                $depth--;
                if (!in_array($previous, ['{', '['], true)) {
                    $result .= "\n" . str_repeat('    ', $depth);
                }
                $result .= $char;
            } elseif ($char === ',') {
                $result .= ",\n" . str_repeat('    ', $depth);
            } elseif ($char === ':') {
                $result .= ': ';
            } else {
                $result .= $char;
            }
            $previous = $char;
        }
        return $result;
    }
}
