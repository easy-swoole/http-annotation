<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Enum;

use EasySwoole\HttpAnnotation\Exception\Annotation;

enum ParamFrom
{
    case GET; case POST; case JSON; case XML; case COOKIE; case HEADER;
    case ROUTE; case RAW_POST; case FILE; case DI; case CONTEXT;

    public function allowsMethodDefault(): bool
    {
        return match ($this) {
            self::GET, self::POST, self::COOKIE, self::JSON, self::XML => true,
            default => false,
        };
    }

    public function isExclusive(): bool
    {
        return match ($this) {
            self::ROUTE, self::RAW_POST, self::FILE, self::DI, self::CONTEXT => true,
            default => false,
        };
    }

    public function isInjected(): bool
    {
        return $this === self::DI || $this === self::CONTEXT;
    }

    public function isBodySource(): bool
    {
        return match ($this) {
            self::POST, self::FILE, self::JSON, self::XML, self::RAW_POST => true,
            default => false,
        };
    }

    /** @return list<self> */
    public static function normalize(self|array $input, string $location): array
    {
        $sources = is_array($input) ? array_values($input) : [$input];
        if ($sources === []) {
            throw new Annotation("Empty sources at $location");
        }
        $seen = [];
        foreach ($sources as $source) {
            if (!$source instanceof self) {
                throw new Annotation("Invalid source at $location");
            }
            if (isset($seen[$source->name])) {
                throw new Annotation("Duplicate $source->name at $location");
            }
            $seen[$source->name] = true;
        }
        return $sources;
    }
}
