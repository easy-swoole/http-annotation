<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

final readonly class MethodDefinition
{
    /** @var array<string, FieldDefinition> Ordinary parameters share one validation scope. */
    public array $fields;

    /** @param array<string, FieldDefinition|RootDtoDefinition> $parameters In signature order. */
    public function __construct(public string $name, public array $parameters)
    {
        $this->fields = array_filter($parameters, static fn($p) => $p instanceof FieldDefinition);
    }

    /** @return iterable<string, FieldDefinition> Qualified PHP names are only used for scan errors. */
    public function requestFields(): iterable
    {
        foreach ($this->parameters as $name => $parameter) {
            if ($parameter instanceof RootDtoDefinition) {
                foreach ($parameter->fields as $property => $field) {
                    yield "$name.$property" => $field;
                }
            } else {
                yield $name => $parameter;
            }
        }
    }
}
