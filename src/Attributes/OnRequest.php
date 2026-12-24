<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;

#[Attribute(Attribute::TARGET_METHOD)]
readonly class OnRequest
{
    public function __construct(
        public ?int $order = null,
        public ParamFrom|array|null $paramFrom = null,
    ) {}
}
