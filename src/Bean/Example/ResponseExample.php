<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Bean\Example;

use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Enum\ContentType;

readonly class ResponseExample
{
    use ExampleBody;

    public const DEFAULT_CONTENT_TYPE = null;

    public function __construct(
        public array|string|Text|null $body = null,
        public ?int $statusCode = null,
        public ContentType|string|null $contentType = null,
        public array $headers = [],
        public string|Text|Markdown|null $description = null,
    ) {}
}
