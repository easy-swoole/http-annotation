<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use DOMDocument;
use DOMElement;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlItem;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlText;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Schema\DtoSchema;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use stdClass;

final class XmlInput
{
    private ?DOMElement $root = null;

    public function __construct(private readonly string $body, private readonly ValidationMessage $messages) {}

    public static function key(FieldDefinition $field): string
    {
        return match (true) {
            $field->xml instanceof XmlAttribute => '@' . $field->key,
            $field->xml instanceof XmlText => '#text',
            default => $field->key,
        };
    }

    public function read(FieldDefinition $field, string $method): mixed
    {
        $root = $this->root ??= $this->parse($method);
        if (!$field->xml instanceof XmlText && !$field->xml instanceof XmlAttribute && trim(self::text($root)) !== '') {
            $this->fail($method, null, 'parse.xml');
        }
        return $this->extract($root, $field, $method, ArgumentBinder::path('', self::key($field)));
    }

    private function parse(string $method): DOMElement
    {
        $doc = new DOMDocument();
        $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
        if (defined('LIBXML_NO_XXE')) {
            $flags |= LIBXML_NO_XXE;
        }
        // Even without error collection, libxml retains the last parse error.
        $cleanBuffer = libxml_get_last_error() === false;
        try {
            $loaded = $this->body !== '' && $doc->loadXML($this->body, $flags);
        } finally {
            if ($cleanBuffer) {
                libxml_clear_errors();
            }
        }
        if (!$loaded || $doc->doctype !== null || !$doc->documentElement
            || ($doc->documentElement->childElementCount && trim(self::text($doc->documentElement)) !== '')
            || (new \DOMXPath($doc))->evaluate(
                'boolean(//namespace::*[name()!="xml"] | //*[contains(name(),":")] | //@*[contains(name(),":")])'
            )) {
            $this->fail($method, null, 'parse.xml');
        }
        return $doc->documentElement;
    }

    private static function text(DOMElement $node): string
    {
        $result = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $result .= $child->nodeValue;
            }
        }
        return $result;
    }

    private function extract(DOMElement $node, FieldDefinition $field, string $method, string $path): mixed
    {
        if ($field->xml instanceof XmlAttribute) {
            return $node->hasAttribute($field->key) ? $node->getAttribute($field->key) : null;
        }
        if ($field->xml instanceof XmlText) {
            if ($node->childElementCount) {
                $this->fail($method, $path);
            }
            return self::text($node);
        }
        $matches = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === $field->key) {
                $matches[] = $child;
            }
        }
        if (!$matches) {
            return null;
        }
        if (!$field->isList || $field->xml instanceof XmlItem) {
            if (count($matches) > 1) {
                $this->fail($method, $path);
            }
            $element = $matches[0];
            if (!$field->isList) {
                return $this->map($element, $field->dtoClass, $field->type === 'array', $method, $path);
            }
            if (trim(self::text($element)) !== '') {
                $this->fail($method, $path, 'type.list');
            }
            $matches = [];
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    if ($child->tagName !== $field->xml->name) {
                        $this->fail($method, $path, 'type.list');
                    }
                    $matches[] = $child;
                }
            }
        }
        $items = [];
        foreach ($matches as $i => $child) {
            $items[] = $this->map($child, $field->itemClass, false, $method, $path . "[$i]");
        }
        return $items;
    }

    private function map(DOMElement $node, ?string $dto, bool $array, string $method, string $path): string|stdClass
    {
        $text = self::text($node);
        if ($node->childElementCount && trim($text) !== '') {
            $this->fail($method, $path);
        }
        if (!$dto && !$array) {
            if ($node->childElementCount) {
                $this->fail($method, $path);
            }
            return $text;
        }
        $values = [];
        if ($array) {
            if (trim($text) !== '') {
                $this->fail($method, $path, 'type.array');
            }
            foreach ($node->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                $key = $child->tagName;
                $sub = ArgumentBinder::path($path, $key);
                if (isset($values[$key])) {
                    $this->fail($method, $sub);
                }
                $values[$key] = $this->map($child, null, $child->childElementCount > 0, $method, $sub);
            }
        } else {
            foreach (DtoSchema::get($dto) as $field) {
                $key = self::key($field);
                $value = $this->extract($node, $field, $method, ArgumentBinder::path($path, $key));
                if ($value !== null) {
                    $values[$key] = $value;
                }
            }
            if (trim($text) !== '' && !isset($values['#text'])) {
                $this->fail($method, $path, 'type.object');
            }
        }
        return (object) $values;
    }

    private function fail(string $method, ?string $path, string $key = 'input.xml'): never
    {
        throw $this->messages->failure($method, [ParamFrom::XML], $path, $key);
    }
}
