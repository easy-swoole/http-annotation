<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use EasySwoole\HttpAnnotation\Bean\AbstractDto;

final readonly class RootDtoDefinition
{
    /**
     * @param class-string<AbstractDto> $class
     * @param array<string, FieldDefinition> $fields
     */
    public function __construct(public string $class, public array $fields) {}
}
