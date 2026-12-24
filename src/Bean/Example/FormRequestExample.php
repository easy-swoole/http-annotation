<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Bean\Example;

use EasySwoole\HttpAnnotation\Enum\ContentType;

final readonly class FormRequestExample extends RequestExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::FORM_URLENCODED;
}
