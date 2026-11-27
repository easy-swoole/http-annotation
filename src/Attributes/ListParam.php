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
use EasySwoole\HttpAnnotation\Validator\IsList;
use Psr\Http\Message\ServerRequestInterface;

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
class ListParam extends Param
{
    private ?Param $itemTemplate = null;

    public function __construct(
        string                  $name = '',
        ParamFrom|array         $from = ParamFrom::GET,
        array                   $validate = [],
        mixed                   $value = null,
        bool                    $deprecated = false,
        string|null|Text        $description = null,
        array                   $ignoreAction = [],
        bool                    $ignorePassArgWhenNotSet = false,
        public ?string          $itemClass = null,
        public ?ParamType       $itemType = null,
        public array            $itemValidate = [],
        public ?ListParam       $itemList = null,
        public bool             $asArray = false,
    ) {
        parent::__construct(
            name: $name,
            from: $from,
            validate: $validate,
            value: $value,
            deprecated: $deprecated,
            description: $description,
            type: ParamType::ARRAY,
            ignoreAction: $ignoreAction,
            ignorePassArgWhenNotSet: $ignorePassArgWhenNotSet,
        );

        $modes = (int)($this->itemClass !== null)
            + (int)($this->itemType !== null || $this->itemValidate !== [])
            + (int)($this->itemList !== null);
        if ($modes > 1) {
            throw new Annotation("ListParam {$this->name}: itemClass, itemType/itemValidate, and itemList are mutually exclusive");
        }

        if ($this->itemClass !== null) {
            DtoSchemaCache::assertValidDtoClass($this->itemClass, "ListParam {$this->name}");
            $this->itemTemplate = new ObjectParam(name: '[]', class: $this->itemClass, asArray: $this->asArray);
        } elseif ($this->itemList !== null) {
            $this->itemTemplate = $this->itemList;
        } elseif ($this->itemType !== null || $this->itemValidate !== []) {
            // 复用 Param 对验证器类型、同名规则及互斥规则的定义检查。
            $this->itemTemplate = new Param(name: '[]', type: $this->itemType, validate: $this->itemValidate);
        }
    }

    /** @internal 供文档生成读取元素模板。 */
    public function getItemTemplate(): ?Param
    {
        return $this->itemTemplate;
    }

    public function parsedValue(?ServerRequestInterface $request = null)
    {
        $wasUnparsed = $request !== null && !$this->hasSet();
        $value = parent::parsedValue($request);
        if ($wasUnparsed && $this->hasSet()) {
            $value = $this->normalizeXmlSingleItem($value);
        }
        return $value;
    }

    /** @internal */
    public function parseRootValue(ServerRequestInterface $request): mixed
    {
        $wasUnparsed = !$this->hasSet();
        $value = parent::parseRootValue($request);
        if ($wasUnparsed && $this->hasSet()) {
            $value = $this->normalizeXmlSingleItem($value);
        }
        return $value;
    }

    /** @internal */
    public function parseValue(mixed $value, bool $hasSet = true, ?ParamFrom $hitSource = null): void
    {
        parent::parseValue($value, $hasSet, $hitSource);
        if ($hasSet) {
            $this->normalizeXmlSingleItem(parent::parsedValue());
        }
    }

    /**
     * XML 同名子节点仅出现 1 次时，SimpleXML 解码会退化为标量或关联数组；
     * 在明确声明为 ListParam 且来源为 XML 时，将其归一化为单元素列表。
     */
    private function normalizeXmlSingleItem(mixed $value): mixed
    {
        if ($this->hitSource() !== ParamFrom::XML) {
            return $value;
        }
        if ($value === null || $value === []) {
            return $value;
        }
        if (!is_array($value) || !array_is_list($value)) {
            $wrapped = [$value];
            $this->setParsedValue($wrapped);
            return $wrapped;
        }
        return $value;
    }

    /** @internal */
    public function validateStructure(ValidateRequest $validateRequest, string $validateMsgMapClass): void
    {
        $data = $this->parsedValue();
        $path = $validateRequest->parameterPath ?? $this->name;
        $errorPath = $path !== '' ? $path : 'body';
        if (!is_array($data) || !array_is_list($data)) {
            $rule = new IsList();
            $msg = $rule->errorMsg($errorPath, $validateMsgMapClass);
            $ex = new ParamValidateFail("{$msg} in {$validateRequest->callClass} method {$validateRequest->callMethod}");
            $ex->setFailRule($rule);
            $ex->setParamName($errorPath);
            throw $ex;
        }
        if ($validateRequest->depth >= ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation('ObjectParam/ListParam nesting must not exceed ' . ValidateRequest::MAX_NESTING_DEPTH . ' levels');
        }
        if ($this->itemTemplate === null) {
            return;
        }

        $hitSource = $this->hitSource();
        foreach ($data as $index => $value) {
            $itemParam = clone $this->itemTemplate;
            $itemParam->parseValue($value, $value !== null, $hitSource);
            $context = new ValidateRequest(
                $itemParam,
                $validateRequest->request,
                [],
                $validateRequest->callClass,
                $validateRequest->callMethod
            );
            $context->parameterPath = $path . '[' . $index . ']';
            $context->depth = $validateRequest->depth + 1;
            AbstractValidator::validateParam($context, $validateMsgMapClass);
            $data[$index] = $itemParam->parsedValue();
        }
        $this->setParsedValue($data);
    }

    public function __clone()
    {
        parent::__clone();
        if ($this->itemTemplate !== null) {
            $this->itemTemplate = clone $this->itemTemplate;
        }
    }
}
