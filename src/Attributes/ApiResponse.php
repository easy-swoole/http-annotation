<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\ResponseType;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ApiResponse
{
    public function __construct(
        public string|array|ResponseType|null $schema = null,
        public ResponseType|string|null $items = null,
        public ?int $statusCode = null,
        public ContentType|string|null $contentType = null,
        public array $headers = [],
        public string|Text|Markdown|null $description = null,
    ) {}
}
