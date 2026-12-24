<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Bean\Example\RequestExample;
use EasySwoole\HttpAnnotation\Bean\Example\ResponseExample;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ApiExample
{
    public function __construct(
        public ?string $title = null,
        public string|Text|Markdown|null $description = null,
        public ?RequestExample $request = null,
        public ?ResponseExample $response = null,
    ) {}
}
