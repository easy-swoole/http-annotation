<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Enum\ParamType;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class ListItems
{
    public function __construct(
        public ParamType|string|null $type = null,
        public array $validate = [],
    ) {}
}
