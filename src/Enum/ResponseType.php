<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Enum;

enum ResponseType: string
{
    case OBJECT = 'object';
    case ARRAY = 'array';
    case STRING = 'string';
    case INT = 'int';
    case BOOL = 'bool';
    case FLOAT = 'float';
}
