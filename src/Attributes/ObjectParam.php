<?php

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\IsObject;
use EasySwoole\HttpAnnotation\Validator\Required;

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
class ObjectParam extends Param
{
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
            DtoSchemaCache::assertValidDtoClass($this->class, "ObjectParam {$this->name}");
        }
    }

    /** @internal 供 DtoSchemaCache 从 PHP 属性类型自动补全 DTO 类名。 */
    public function setDtoClass(string $class): void
    {
        DtoSchemaCache::assertValidDtoClass($class, "ObjectParam {$this->name}");
        $this->class = $class;
    }

    /** @internal */
    public function validateStructure(ValidateRequest $validateRequest, string $validateMsgMapClass): void
    {
        if ($this->class === null) {
            throw new Annotation("ObjectParam {$this->name} must specify a DTO class");
        }
        $data = $this->parsedValue();
        $path = $validateRequest->parameterPath ?? $this->name;

        // 默认值等场景下若已是目标 DTO 实例，直接视为合法对象。
        if ($data instanceof $this->class) {
            return;
        }
        // JSON 关联数组解码下，空对象 {} 与空列表 [] 均为 []，此处兼容空对象。
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            AbstractValidator::fail(new IsObject(), $validateRequest, $validateMsgMapClass, $path);
        }
        if ($validateRequest->depth >= ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation('ObjectParam/ListParam nesting must not exceed ' . ValidateRequest::MAX_NESTING_DEPTH . ' levels');
        }

        $definitions = DtoSchemaCache::getInstance()->getFields($this->class);
        $params = [];
        $explicitKeys = [];
        $hitSource = $this->hitSource();
        foreach ($definitions as $fieldName => $definition) {
            $param = clone $definition;
            $keyExists = array_key_exists($fieldName, $data);
            $explicitKeys[$fieldName] = $keyExists;
            $hasSet = $keyExists && $data[$fieldName] !== null;
            $param->parseValue($data[$fieldName] ?? null, $hasSet, $hitSource);
            // 显式传入 null 时保持 hasSet=false（与单层 Required 语义一致），同时保留 null 不被默认值覆盖。
            if ($keyExists && $data[$fieldName] === null) {
                $param->setParsedValue(null);
            }
            $params[$fieldName] = $param;
        }

        // 先解析全部兄弟字段，再逐个校验，支持跨字段规则；未知字段在数组模式下原样保留。
        foreach ($params as $fieldName => $param) {
            $context = new ValidateRequest(
                $param,
                $validateRequest->request,
                $params,
                $validateRequest->callClass,
                $validateRequest->callMethod
            );
            $context->parameterPath = $path === '' ? $fieldName : $path . '.' . $fieldName;
            $context->depth = $validateRequest->depth + 1;
            AbstractValidator::validateParam($context, $validateMsgMapClass);

            // 非可空 DTO 属性收到显式 null 且未被跳过规则豁免时，在校验阶段直接拒绝，避免进入 action 后未初始化或被默认值静默覆盖。
            if (!$this->asArray
                && $explicitKeys[$fieldName]
                && $param->parsedValue() === null
                && !DtoSchemaCache::getInstance()->isFieldNullable($this->class, $fieldName)
                && !AbstractValidator::shouldSkipValidation($context)
            ) {
                AbstractValidator::fail(new Required(), $context, $validateMsgMapClass, $context->parameterPath);
            }

            if ($param->ignorePassArgWhenNotSet && !$explicitKeys[$fieldName]) {
                unset($data[$fieldName]);
            } else {
                $data[$fieldName] = $param->parsedValue();
            }
        }

        if ($this->asArray) {
            $this->setParsedValue($data);
        } else {
            $this->setParsedValue(DtoSchemaCache::getInstance()->hydrate($this->class, $data));
        }
    }
}
