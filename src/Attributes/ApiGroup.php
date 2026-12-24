<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ApiGroup
{
    public function __construct(
        public string $groupName,
        public string|Text|Markdown|null $description = null,
    ) {}
}
