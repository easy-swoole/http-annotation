<?php

namespace EasySwoole\HttpAnnotation\Attributes;

use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Bean\Example\ExampleInterface;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Exception\Annotation;

#[\Attribute]
class Api
{
    public string $relateClass;
    public string $relateMethod;
    public string $apiName;
    /** @var array<ResParam>|ResParam */
    public array|ResParam $responseParam;
    /** 根据生效的请求体来源自动推导，供文档展示与在线调试使用。 */
    public ?ContentType $acceptContentType = null;

    function __construct(
        public HttpMethod                      $allowMethod = HttpMethod::GET,
        public array|ObjectParam|ListParam     $requestParam = [],
        /**
         * @var array<ResParam>|class-string|ResParam
         */
        array|string|ResParam                  $responseParam = [],
        /**
         * @var array<ExampleInterface>
         */
        public array                           $requestExamples = [],
        /**
         * @var array<ExampleInterface>
         */
        public array                           $responseExamples = [],
        public string|null|Markdown|Text       $description = null,
        public bool                            $deprecated = false,
    ){
        $isRootParam = $this->requestParam instanceof ObjectParam || $this->requestParam instanceof ListParam;
        $paramList = $isRootParam ? [$this->requestParam] : $this->requestParam;

        $temp = [];
        /** @var Param $item */
        foreach ($paramList as $item){
            if (!$item instanceof Param) {
                throw new Annotation('requestParam must contain Param instances');
            }
            if (!$isRootParam && trim($item->name) === '') {
                throw new Annotation('requestParam param name must not be empty');
            }
            if ($item instanceof ObjectParam && $item->class === null) {
                throw new Annotation('ObjectParam in Api requestParam must specify a DTO class');
            }
            if(!empty($item->ignoreAction)){
                throw new Annotation('ignoreAction cannot set in controller action,only onRequest method allowed');
            }
            if ($isRootParam) {
                foreach ($item->from as $source) {
                    if (!$source->supportsRootParam()) {
                        throw new Annotation("root requestParam does not support FROM {$source->name}");
                    }
                }
            } else {
                if (isset($temp[$item->name])) {
                    throw new Annotation("param {$item->name} define duplicate");
                }
                $temp[$item->name] = $item;
            }
        }
        $this->acceptContentType = $this->resolveContentType($paramList);
        if (!$isRootParam) {
            $this->requestParam = $temp;
        }
        $this->responseParam = $this->normalizeResponseParams($responseParam);
        foreach (['requestExamples', 'responseExamples'] as $property) {
            foreach ($this->{$property} as $index => $example) {
                if (!$example instanceof ExampleInterface) {
                    $type = get_debug_type($example);
                    throw new Annotation("{$property}[{$index}] must be an ExampleInterface instance, {$type} given");
                }
            }
        }
        if(is_string($this->description)){
            $this->description = new Text($this->description);
        }
    }

    /** @internal 直接构造时校验 action，控制器扫描时复用此方法校验合并后的参数。 */
    public function resolveContentType(array $params): ?ContentType
    {
        $type = null;
        foreach ($params as $param) {
            foreach ($param->from as $source) {
                $next = $source->bodyContentType();
                if ($next === null || $next === $type) {
                    continue;
                }
                $label = $param->name !== '' ? $param->name : 'root';
                if (!$this->allowMethod->allowsRequestBody()) {
                    throw new Annotation("param {$label} FROM {$source->name} is not allowed for {$this->allowMethod->name}");
                }
                if ($type === null) {
                    $type = $next;
                } elseif (($type === ContentType::FORM_DATA && $next === ContentType::FORM_URLENCODED)
                    || ($type === ContentType::FORM_URLENCODED && $next === ContentType::FORM_DATA)) {
                    $type = ContentType::FORM_DATA;
                } else {
                    throw new Annotation("conflicting request body sources for {$this->allowMethod->name}: [{$type->name}, {$next->name}] at param {$label} FROM {$source->name}");
                }
            }
        }
        return $type;
    }

    // 根 DTO 只检查类名，属性和嵌套路径在生成文档时展开。
    private function normalizeResponseParams(array|string|ResParam $params): array|ResParam
    {
        if (is_string($params)) {
            return new ResParam(class: $params);
        }
        if ($params instanceof ResParam) {
            if ($params->name === '') {
                if ($params->class === null && $params->itemClass === null) {
                    throw new Annotation('root responseParam must specify class or itemClass');
                }
                return $params;
            }
            $params = [$params];
        }
        $responseNames = [];
        foreach ($params as $index => $param) {
            if (!$param instanceof ResParam) {
                $type = get_debug_type($param);
                throw new Annotation("responseParam[{$index}] must be a ResParam instance, {$type} given");
            }
            if (trim($param->name) === '') {
                throw new Annotation("responseParam[{$index}] name must not be empty");
            }
            if (isset($responseNames[$param->name])) {
                throw new Annotation("responseParam {$param->name} define duplicate");
            }
            $responseNames[$param->name] = true;
        }
        return $params;
    }
}
