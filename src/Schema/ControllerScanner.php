<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\Http\ReflectionCache;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ControllerScanner
{
    /** @return iterable<class-string<AnnotationController>> */
    public static function classes(string $path): iterable
    {
        if (is_file($path)) {
            $files = [$path];
        } elseif (is_dir($path)) {
            $files = [];
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $files[] = $file->getPathname();
                }
            }
            sort($files, SORT_STRING);
        } else {
            throw new Annotation("Missing scan path $path");
        }

        $seen = [];
        foreach ($files as $file) {
            $source = file_get_contents($file);
            if ($source === false) {
                throw new Annotation("Cannot read $file");
            }
            foreach (self::candidateNames($source) as $class) {
                if (!is_subclass_of($class, AnnotationController::class)) {
                    continue;
                }
                $reflection = ReflectionCache::getClassReflection($class);
                $name = $reflection->getName();
                if (!$reflection->isAbstract() && !isset($seen[$name]) && $reflection->getFileName() === realpath($file)) {
                    $seen[$name] = true;
                    yield $name;
                }
            }
        }
    }

    /** @return iterable<string> */
    private static function candidateNames(string $source): iterable
    {
        $namespace = '';
        $previous = null;
        foreach (\PhpToken::tokenize($source, TOKEN_PARSE) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($previous === T_NAMESPACE) {
                $namespace = $token->text === '{' ? '' : $token->text . '\\';
            } elseif ($previous === T_CLASS && $token->id === T_STRING) {
                yield $namespace . $token->text;
            }
            $previous = $token->id;
        }
    }
}
