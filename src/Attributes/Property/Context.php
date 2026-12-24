<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes\Property;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Context
{
    public function __construct(public string $key) {}
}
