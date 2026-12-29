<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use BackedEnum;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlItem;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlText;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\RuleGroup;
use EasySwoole\Http\Message\UploadFile;
use stdClass;

final readonly class FieldDefinition
{
    public mixed $defaultValue;

    public function __construct(
        public string $name,
        public string $key,
        public string $type,
        public bool $nullable,
        public bool $isList,
        public ?ParamType $scalarType = null,
        public ?string $enumClass = null,
        public ?string $dtoClass = null,
        public ?string $itemClass = null,
        public string|array|object|null $preHandler = null,
        public array $treatAsMissing = [],
        public array $treatAsNull = [],
        public bool $hasDefault = false,
        mixed $defaultValue = null,
        bool $defaultValuePrepared = false,
        public ?RuleGroup $group = null,
        public ?RuleGroup $itemGroup = null,
        public ?array $sources = null,
        public XmlAttribute|XmlText|XmlItem|null $xml = null,
    ) {
        $this->defaultValue = $defaultValuePrepared || !$hasDefault
            ? $defaultValue
            : $this->prepareDefault($defaultValue);
        if ($this->sources !== null) {
            $this->assertSources($this->sources);
        }
    }

    public static function appendKey(string $prefix, string $key): string
    {
        if ($key === '' || strpbrk($key, '.[]') !== false) {
            return $prefix . '[' . json_encode(
                $key,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . ']';
        }
        return $prefix === '' ? $key : "$prefix.$key";
    }

    public function xmlKey(): string
    {
        return match (true) {
            $this->xml instanceof XmlAttribute => '@' . $this->key,
            $this->xml instanceof XmlText => '#text',
            default => $this->key,
        };
    }

    public function prepare(mixed $value, bool $missing): mixed
    {
        return $missing ? $this->defaultValue : $this->prepareInput($value);
    }

    private function convertOne(mixed $value): string|int|float|bool|BackedEnum
    {
        return $this->enumClass === null
            ? ValueConverter::convert($this->scalarType, $value)
            : ValueConverter::convertEnum($this->enumClass, $this->scalarType, $value);
    }

    // 仅枚举字段调用。准备规则输入时，列表中的 null 还要留给元素规则。
    public function enumValues(mixed $value): int|string|array|null
    {
        if (!$this->isList || $value === null) {
            return $value?->value;
        }
        return array_map(static fn(?BackedEnum $item) => $item?->value, $value);
    }

    public function shouldAutoCreate(bool $missing): bool
    {
        return $missing && !$this->nullable && $this->dtoClass !== null;
    }

    public function writeTo(AbstractDto $dto, mixed $value): void
    {
        $dto->{$this->name} = $value;
    }

    public function readFrom(AbstractDto $dto): mixed
    {
        return $dto->{$this->name};
    }

    public function withSources(array $sources): self
    {
        return new self(
            name: $this->name,
            key: $this->key,
            type: $this->type,
            nullable: $this->nullable,
            isList: $this->isList,
            scalarType: $this->scalarType,
            enumClass: $this->enumClass,
            dtoClass: $this->dtoClass,
            itemClass: $this->itemClass,
            preHandler: $this->preHandler,
            treatAsMissing: $this->treatAsMissing,
            treatAsNull: $this->treatAsNull,
            hasDefault: $this->hasDefault,
            defaultValue: $this->defaultValue,
            defaultValuePrepared: true,
            group: $this->group,
            itemGroup: $this->itemGroup,
            sources: $sources,
            xml: $this->xml,
        );
    }

    private function assertSources(array $sources): void
    {
        foreach ($sources as $source) {
            if (count($sources) > 1 && $source->isExclusive()) {
                throw new Annotation("Exclusive source $source->name");
            }
            if ($this->isList && !in_array($source, [
                ParamFrom::GET, ParamFrom::POST, ParamFrom::JSON, ParamFrom::XML, ParamFrom::HEADER,
            ], true)) {
                throw new Annotation("Invalid list source $source->name");
            }
            if ($source === ParamFrom::FILE && $this->type !== UploadFile::class) {
                throw new Annotation('Expected UploadFile for FILE');
            }
            if ($this->preHandler !== null && ($source === ParamFrom::FILE || $source === ParamFrom::RAW_POST)) {
                throw new Annotation("Invalid preHandler for $source->name");
            }
        }
    }

    private function prepareDefault(mixed $value): mixed
    {
        if ($value === null) {
            if (!$this->nullable) {
                throw new ConversionFailure('field.null');
            }
            return null;
        }
        if ($this->itemClass && $value !== []) {
            throw new Annotation('DTO list default must be empty');
        }
        self::checkDefault($value, $this->enumClass, $this->isList);
        $value = $this->prepareInput($value);
        if ($this->isList) {
            $this->assertNoNullItems($value);
        }
        return $value;
    }

    private static function checkDefault(mixed $value, ?string $enum, bool $list): void
    {
        if (is_array($value)) {
            foreach ($value as $i => $item) {
                try {
                    self::checkDefault($item, $list ? $enum : null, false);
                } catch (ConversionFailure $e) {
                    throw new ConversionFailure($e->messageKey, is_int($i) ? $i : null, $e);
                }
            }
        } elseif ((is_object($value) && (!$enum || !$value instanceof $enum))
            || (is_float($value) && !is_finite($value)) || is_resource($value)) {
            throw new ConversionFailure('Invalid default');
        }
    }

    private function prepareInput(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($this->isList) {
            $this->assertList($value);
            if ($this->scalarType !== null) {
                foreach ($value as $index => $item) {
                    if ($item === null) {
                        continue;
                    }
                    try {
                        $converted = $this->convertOne($item);
                    } catch (ConversionFailure $e) {
                        throw new ConversionFailure($e->messageKey, $index, $e);
                    }
                    // 仅在值或类型变化时写回，避免触发整份列表的写时复制。
                    if ($converted !== $item) {
                        $value[$index] = $converted;
                    }
                }
            }
            return $value;
        }
        if ($this->scalarType !== null) {
            return $this->convertOne($value);
        }
        if ($this->dtoClass !== null) {
            $this->assertObject($value);
            return $value;
        }
        if ($this->type === 'array') {
            return is_array($value) ? $value : throw new ConversionFailure('type.array');
        }
        return $value instanceof UploadFile ? $value : throw new ConversionFailure('type.object');
    }

    private function assertList(mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConversionFailure('type.list');
        }
    }

    public function assertObject(mixed $value): void
    {
        if (!$value instanceof stdClass && !(is_array($value) && !array_is_list($value))) {
            throw new ConversionFailure('type.object');
        }
    }

    public function assertNoNullItems(array $items): void
    {
        if ($this->scalarType !== null && ($index = array_search(null, $items, true)) !== false) {
            throw new ConversionFailure('field.null', $index);
        }
    }
}
