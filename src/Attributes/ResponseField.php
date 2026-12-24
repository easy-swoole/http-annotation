<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Enum\ResponseType;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ResponseField
{
    public function __construct(
        public string $name = '',
        public ResponseType|string|null $type = null,
        public ResponseType|string|null $items = null,
        public string|Text|null $description = null,
        public array|string|int|float|bool|null $examples = [],
        public bool $deprecated = false,
    ) {}
}
