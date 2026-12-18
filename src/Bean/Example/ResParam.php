<?php

namespace EasySwoole\HttpAnnotation\Bean\Example;

use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class ResParam
{
    public ResParamType $paramType;

    public function __construct(
        public string $name = '',
        public mixed $exampleValue = null,
        ?ResParamType $paramType = null,
        public string|null|Text $description = null,
        public ?string $class = null,
        public ?string $itemClass = null,
    ) {
        if ($class !== null && $itemClass !== null) {
            throw new Annotation("ResParam {$name}: class and itemClass are mutually exclusive");
        }
        $dto = $class ?? $itemClass;
        if ($dto !== null) {
            $expected = $class !== null ? ResParamType::object : ResParamType::array;
            if ($paramType !== null && $paramType !== $expected) {
                throw new Annotation("ResParam {$name}: paramType must be {$expected->value} for DTO {$dto}");
            }
            DtoSchemaCache::assertValidDtoClass($dto, "ResParam {$name}");
            $paramType = $expected;
        }
        $this->paramType = $paramType ?? ResParamType::string;
    }
}
