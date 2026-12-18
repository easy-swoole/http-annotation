<?php

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Runtime\DtoReflection;
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\IsList;
use EasySwoole\HttpAnnotation\Validator\IsObject;
use EasySwoole\HttpAnnotation\Validator\Required;

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
class ObjectParam extends Param
{
    private bool $createArrayWhenMissing = false;

    public function __construct(
        string                  $name = '',
        ParamFrom|array         $from = ParamFrom::GET,
        array                   $validate = [],
        mixed                   $value = null,
        bool                    $deprecated = false,
        string|null|Text        $description = null,
        array                   $ignoreAction = [],
        bool                    $ignorePassArgWhenNotSet = false,
        public ?string          $class = null,
        public bool             $asArray = false,
    ) {
        parent::__construct(
            name: $name,
            from: $from,
            validate: $validate,
            value: $value,
            deprecated: $deprecated,
            description: $description,
            type: ParamType::OBJECT,
            ignoreAction: $ignoreAction,
            ignorePassArgWhenNotSet: $ignorePassArgWhenNotSet,
        );
        if ($this->class !== null) {
            DtoReflection::assertValidDtoClass($this->class, "ObjectParam {$this->name}");
        }
    }

    /** @internal 供 DtoSchemaCache 从 PHP 属性类型自动补全 DTO 类名。 */
    public function setDtoClass(string $class): void
    {
        DtoReflection::assertValidDtoClass($class, "ObjectParam {$this->name}");
        $this->class = $class;
    }

    /** @internal 非可空数组的缺省值等外层跳过规则执行后再创建。 */
    public function deferArrayCreationWhenMissing(): void
    {
        $this->createArrayWhenMissing = true;
    }

    /** @internal */
    public function validateStructure(ValidateRequest $validateRequest, string $validateMsgMapClass): void
    {
        if ($this->class === null) {
            throw new Annotation("ObjectParam {$this->name} must specify a DTO class");
        }
        // 仅改变结构校验的局部输入，兄弟字段仍能读到未传时的原值。
        $data = $this->createArrayWhenMissing && $this->fieldMissing() ? [] : $this->validationValue();

        // 只有对象模式允许直接交付 DI、Context 等来源提供的 DTO 实例。
        if (!$this->asArray && $data instanceof $this->class) {
            return;
        }
        // JSON 关联数组解码下，空对象 {} 与空列表 [] 均为 []，此处兼容空对象。
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $path = $validateRequest->parameterPath ?? $this->name;
            AbstractValidator::fail(new IsObject(), $validateRequest, $validateMsgMapClass, $path);
        }
        if ($validateRequest->depth >= ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation('ObjectParam/ListParam nesting must not exceed ' . ValidateRequest::MAX_NESTING_DEPTH . ' levels');
        }

        $schema = DtoSchemaCache::getInstance();
        $params = $this->parseFields($schema->getFields($this->class), $data);
        $data = $this->validateFields($params, $data, $validateRequest, $validateMsgMapClass);
        $this->setValidatedValue($this->asArray ? $data : $schema->hydrate($this->class, $data));
    }

    /** @return array<string, Param> 先解析所有兄弟字段，供跨字段规则读取。 */
    private function parseFields(array $definitions, array $data): array
    {
        $params = [];
        $hitSource = $this->hitSource();
        foreach ($definitions as $name => $definition) {
            $params[$name] = clone $definition;
            $params[$name]->parseField($data, $hitSource);
        }
        return $params;
    }

    /** @param array<string, Param> $params */
    private function validateFields(array $params, array $data, ValidateRequest $parent, string $validateMsgMapClass): array
    {
        $path = $parent->parameterPath ?? $this->name;
        foreach ($params as $fieldName => $param) {
            $context = $parent->forChild($param, $path === '' ? $fieldName : $path . '.' . $fieldName, $params);
            $missing = $param->fieldMissing();
            $validated = AbstractValidator::validateParam($context, $validateMsgMapClass);
            if (!$validated && $param instanceof self) {
                $this->applySkippedObjectValue($param, $missing);
            }

            // 省略只影响交付，不能绕过字段和子字段校验。
            if ($missing && $param->ignorePassArgWhenNotSet) {
                continue;
            }

            $value = $param->parsedValue();
            if (!$this->asArray && $value === null) {
                $this->assertNullAssignable($context, $fieldName, $validated, $missing, $validateMsgMapClass);
            } elseif (!$this->asArray && !$validated && !is_array($value)) {
                $this->checkSkippedArrayField($context, $missing, $validateMsgMapClass);
            }
            $data[$fieldName] = $value;
        }
        // 在输入上更新声明过的字段，数组模式仍保留未知字段。
        return $data;
    }

    private function applySkippedObjectValue(self $param, bool $missing): void
    {
        if ($missing && $param->createArrayWhenMissing) {
            // 跳过时只交付空数组，不展开子字段默认值。
            $param->setValidatedValue([]);
        } elseif (!$this->asArray && !$param->asArray) {
            $param->setValidatedValue(null);
        }
    }

    // 跳过后只检查能否写入数组属性，不再校验数组结构。
    private function checkSkippedArrayField(ValidateRequest $context, bool $missing, string $validateMsgMapClass): void
    {
        $param = $context->validateParam;
        $isList = $param instanceof ListParam;
        if (!$isList && !($param instanceof self && $param->asArray)) {
            return;
        }
        if ($missing) {
            throw new Annotation("DTO {$this->class} field {$context->parameterPath} requires an array default when validation is skipped");
        }
        AbstractValidator::fail($isList ? new IsList() : new IsObject(), $context, $validateMsgMapClass);
    }

    private function assertNullAssignable(
        ValidateRequest $context,
        string $fieldName,
        bool $validated,
        bool $missing,
        string $validateMsgMapClass
    ): void
    {
        if (DtoSchemaCache::getInstance()->isFieldNullable($this->class, $fieldName)) {
            return;
        }
        $param = $context->validateParam;
        $structured = $param instanceof self || $param instanceof ListParam;
        if ($missing && $structured) {
            throw new Annotation("DTO {$this->class} field {$context->parameterPath} requires a non-null default or a nullable property when validation is skipped");
        }
        if (!$missing && ($validated || $structured)) {
            AbstractValidator::fail(new Required(), $context, $validateMsgMapClass, $context->parameterPath);
        }
    }
}
