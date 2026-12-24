<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Bean\Description;

use EasySwoole\HttpAnnotation\Exception\Annotation;

readonly class Text
{
    public function __construct(private string $text, private bool $isFile = false) {}

    public function toString(): string
    {
        if (!$this->isFile) {
            return $this->text;
        }
        if (!is_file($this->text) || !is_readable($this->text) || ($content = file_get_contents($this->text)) === false) {
            throw new Annotation("Cannot read $this->text");
        }
        return $content;
    }
}
