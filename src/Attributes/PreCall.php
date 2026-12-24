<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use Closure;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class PreCall
{
    public Closure $call;

    public function __construct(callable $func)
    {
        $this->call = Closure::fromCallable($func);
    }
}
