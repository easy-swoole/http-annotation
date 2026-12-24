<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Api
{
    public function __construct(
        public HttpMethod $allowMethod = HttpMethod::GET,
        public ParamFrom|array|null $paramFrom = null,
        public array $ignoreOnRequest = [],
        public string|Text|Markdown|null $description = null,
        public bool $deprecated = false,
    ) {}
}
