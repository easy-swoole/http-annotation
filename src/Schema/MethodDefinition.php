<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

final readonly class MethodDefinition
{
    /** @param array<string, FieldDefinition> $fields */
    public function __construct(
        public string $name,
        public array $fields,
        public ?string $dtoClass = null,
    ) {}
}
