<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Enum;

enum ParamType
{
    case STRING; case INT; case FLOAT; case BOOL;
}
