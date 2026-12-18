<?php

namespace EasySwoole\HttpAnnotation\Enum;

enum ParamFrom
{
    case GET;
    case POST;
    case XML;
    case JSON;
    case RAW_POST;
    case FILE;
    case DI;
    case CONTEXT;
    case COOKIE;
    case HEADER;//swoole header的key，全部都是小写

    public function bodyContentType(): ?ContentType
    {
        return match ($this) {
            self::POST => ContentType::FORM_URLENCODED,
            self::FILE => ContentType::FORM_DATA,
            self::JSON => ContentType::JSON,
            self::XML => ContentType::XML,
            self::RAW_POST => ContentType::RAW,
            self::GET, self::HEADER, self::COOKIE, self::DI, self::CONTEXT => null,
        };
    }

    public function isBodySource(): bool
    {
        return $this->bodyContentType() !== null;
    }

    public function supportsRootParam(): bool
    {
        return in_array($this, [self::GET, self::POST, self::COOKIE, self::JSON, self::XML], true);
    }

    public function toString():string
    {
        return $this->name;
    }
}
