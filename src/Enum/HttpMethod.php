<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Enum;

enum HttpMethod
{
    case GET; case POST; case PUT; case DELETE;
    case HEAD; case PATCH; case OPTIONS;
}
