<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Bean\Description;

final readonly class Markdown
{
    public function __construct(private string $path) {}

    public function toString(): string
    {
        return (new Text($this->path, isFile: true))->toString();
    }
}
