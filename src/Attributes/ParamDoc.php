<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Text;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class ParamDoc
{
    public function __construct(
        public string|Text|null $description = null,
        public array|string|int|float|bool|null $examples = [],
        public bool $deprecated = false,
    ) {}
}
