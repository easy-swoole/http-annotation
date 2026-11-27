<?php

namespace EasySwoole\HttpAnnotation\Attributes;

use Attribute;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Bean\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\IsObject;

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
        $errorPath = $path !== '' ? $path : 'body';

        // 默认值等场景下若已是目标 DTO 实例，直接视为合法对象。
        if ($data instanceof $this->class) {
            return;
        }
        // JSON 关联数组解码下，空对象 {} 与空列表 [] 均为 []，此处兼容空对象。
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $rule = new IsObject();
            $msg = $rule->errorMsg($errorPath, $validateMsgMapClass);
            $ex = new ParamValidateFail("{$msg} in {$validateRequest->callClass} method {$validateRequest->callMethod}");
            $ex->setFailRule($rule);
            $ex->setParamName($errorPath);
            throw $ex;
        }
        if ($validateRequest->depth >= ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation('ObjectParam/ListParam nesting must not exceed ' . ValidateRequest::MAX_NESTING_DEPTH . ' levels');
        }

        $definitions = DtoSchemaCache::getInstance()->getFields($this->class);
        $params = [];
        $hitSource = $this->hitSource();
        foreach ($definitions as $fieldName => $definition) {
            $param = clone $definition;
            $param->parseValue($data[$fieldName] ?? null, isset($data[$fieldName]), $hitSource);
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

            if ($param->ignorePassArgWhenNotSet && !$param->hasSet()) {
                unset($data[$fieldName]);
            } else {
                $data[$fieldName] = $param->parsedValue();
            }
        }

        if ($this->asArray) {
            $this->setParsedValue($data);
        } else {
            $this->setParsedValue(DtoSchemaCache::getInstance()->hydrate($this->class, $data, $params));
        }
    }
}
