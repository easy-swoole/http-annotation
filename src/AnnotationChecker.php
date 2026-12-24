<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation;

use EasySwoole\HttpAnnotation\Schema\ControllerScanner;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;

final class AnnotationChecker
{
    public static function check(string $path): void
    {
        foreach (ControllerScanner::classes($path) as $class) {
            ControllerSchema::get($class);
        }
    }
}
