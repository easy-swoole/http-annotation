<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation;

use EasySwoole\HttpAnnotation\Schema\ControllerScanner;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;

final class AnnotationChecker
{
    /** Returns the number of concrete annotation controllers checked, including those without ApiGroup. */
    public static function check(string $path): int
    {
        $count = 0;
        foreach (ControllerScanner::classes($path) as $class) {
            ControllerSchema::get($class);
            ++$count;
        }
        return $count;
    }
}
