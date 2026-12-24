<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Bean\Example;

use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Exception\Annotation;

trait ExampleBody
{
    public function getContentType(): ContentType|string|null
    {
        return $this->contentType ?? static::DEFAULT_CONTENT_TYPE;
    }

    public function getBody(): ?string
    {
        return match (true) {
            $this->body === null => null,
            is_string($this->body) => $this->body,
            $this->body instanceof Text => $this->body->toString(),
            default => $this->encodeArray($this->body),
        };
    }

    protected function encodeArray(array $data): string
    {
        return match (static::DEFAULT_CONTENT_TYPE) {
            ContentType::JSON => json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR,
            ),
            ContentType::FORM_URLENCODED => http_build_query($data, '', '&'),
            default => throw new Annotation('当前示例类型不支持数组正文'),
        };
    }
}
