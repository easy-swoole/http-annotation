<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
readonly class Param
{
    public function __construct(
        public ParamFrom|array|null $from = null,
        public ?string $key = null,
        public string|array|object|null $preHandler = null,
        public array $validate = [],
        public array $treatAsMissing = [],
        public array $treatAsNull = [],
    ) {}
}
