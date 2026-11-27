<?php

namespace EasySwoole\HttpAnnotation\Attributes;

use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Bean\Example\ExampleInterface;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\Annotation;

#[\Attribute]
class Api
{
    public string $relateClass;
    public string $relateMethod;
    public string $apiName;
    /** 根据 requestParam 的请求体来源自动推导，供文档展示与在线调试使用。 */
    public ?ContentType $acceptContentType = null;

    function __construct(
        public HttpMethod                      $allowMethod = HttpMethod::GET,
        public bool                            $registerRouter = false,
        public array|ObjectParam|ListParam     $requestParam = [],
        /**
         * @var array<ResParam>
         */
        public array                           $responseParam = [],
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
        $withoutBody = in_array($this->allowMethod, [HttpMethod::GET, HttpMethod::HEAD], true);
        $bodySources = [ParamFrom::POST, ParamFrom::JSON, ParamFrom::XML, ParamFrom::RAW_POST, ParamFrom::FILE];
        $detectedTypes = [];
        $hasFile = false;
        $hasPost = false;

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
            // Param 构造阶段已将 from 归一化为非空 ParamFrom 列表，此处校验并自动推导请求体内容类型。
            foreach ($item->from as $source) {
                if (!in_array($source, $bodySources, true)) {
                    continue;
                }
                if ($withoutBody) {
                    $label = $item->name !== '' ? $item->name : 'root';
                    throw new Annotation("param {$label} FROM {$source->name} is not allowed for {$this->allowMethod->name}");
                }
                if ($source === ParamFrom::FILE) {
                    $hasFile = true;
                    $detectedTypes['FORM'] = ContentType::FORM_DATA;
                } elseif ($source === ParamFrom::POST) {
                    $hasPost = true;
                    $detectedTypes['FORM'] = $hasFile ? ContentType::FORM_DATA : ContentType::FORM_URLENCODED;
                } else {
                    $type = match ($source) {
                        ParamFrom::JSON => ContentType::JSON,
                        ParamFrom::XML => ContentType::XML,
                        ParamFrom::RAW_POST => ContentType::RAW,
                    };
                    $detectedTypes[$type->name] = $type;
                }
            }
            if (!$isRootParam) {
                if(isset($temp[$item->name])){
                    throw new Annotation("param {$item->name} define duplicate");
                }
                $temp[$item->name] = $item;
            }
        }
        if (count($detectedTypes) > 1) {
            $types = implode(', ', array_map(static fn(ContentType $t): string => $t->name, $detectedTypes));
            throw new Annotation("conflicting request body sources for {$this->allowMethod->name}: [{$types}]");
        }
        $this->acceptContentType = $detectedTypes !== []
            ? ($hasFile && $hasPost ? ContentType::FORM_DATA : reset($detectedTypes))
            : null;
        if (!$isRootParam) {
            $this->requestParam = $temp;
        }
        // 响应字段只接受 ResParam，配置错误在定义阶段发现，保留声明顺序。
        $responseNames = [];
        foreach ($this->responseParam as $index => $param) {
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
}
