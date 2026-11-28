<?php

namespace EasySwoole\HttpAnnotation\Document;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Runtime\AttributeCache;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\ClassAttribute;
use EasySwoole\HttpAnnotation\Bean\Description\AbstractDescription;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\ParserDown\ParserDown;
use EasySwoole\Utility\File;
use PhpToken;
use ReflectionClass;
use DOMDocument;
use DOMXPath;
use JsonException;
use UnitEnum;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;

class Document
{
    private const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private Config $config;
    public function __construct(
        private string $controllerPath,
        private string $controllerNameSpace = 'App\HttpController'
    )
    {
        if(!(is_file($controllerPath) || is_dir($controllerPath))){
            throw new Annotation("{$controllerPath} not exist");
        }

        $this->controllerNameSpace = trim($this->controllerNameSpace, '\\');
        $this->config = new Config();
    }

    public function getConfig():Config
    {
        return $this->config;
    }

    /**
     * 仅当定义了ApiGroup的控制器才会被扫描进去
     */
    function scanAllApiGroup():array
    {
        $documentMap = [];
        if(is_dir($this->controllerPath)){
            $files = File::scanDirectory($this->controllerPath)['files'];
        }else{
            $files = [$this->controllerPath];
        }
        foreach ($files as $file){
            $class = $this->parseFileDeclaredClasses($file);
            if(empty($class)){
               continue;
            }
            $class = $class[0];
            $ref = new ReflectionClass($class);
            if(!$ref->isSubclassOf(AnnotationController::class)){
                continue;
            }
            $classAttribute = AttributeCache::getInstance()->parseClass($class);
            $apiGroup = $classAttribute->apiGroup;
            if(empty($apiGroup)){
                continue;
            }
            if(isset($documentMap[$apiGroup->groupName])){
                /** @var ApiGroup $old */
                $old = $documentMap[$apiGroup->groupName]['apiGroup'];
                throw new Annotation("apiGroupName {$apiGroup->groupName} is already defined in {$old->relateClass},redefine in {$apiGroup->relateClass} again");
            }

            $documentMap[$apiGroup->groupName] = [
                'apiGroup' => $apiGroup,
                'classAttribute'=>$classAttribute
            ];
        }
        return $documentMap;
    }

    /**
     * 解析单个 PHP 文件中声明的具名类（排除匿名类），供文档扫描加载控制器。
     * @return list<string>
     */
    private function parseFileDeclaredClasses(string $file): array
    {
        $tokens = PhpToken::tokenize(file_get_contents($file));
        $classes = [];
        $count = count($tokens);
        $currentNamespace = '';

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->id === T_NAMESPACE) {
                $namespaceParts = [];
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j]->isIgnorable()) {
                        continue;
                    }
                    if (in_array($tokens[$j]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $namespaceParts[] = $tokens[$j]->text;
                    }
                    if ($tokens[$j]->text === ';' || $tokens[$j]->text === '{') {
                        $i = $j;
                        break;
                    }
                }
                $currentNamespace = implode('', $namespaceParts);
                continue;
            }

            if ($token->id === T_CLASS) {
                $isAnonymous = false;
                for ($j = $i - 1; $j >= 0; $j--) {
                    if ($tokens[$j]->isIgnorable()) {
                        continue;
                    }
                    if ($tokens[$j]->id === T_NEW) {
                        $isAnonymous = true;
                    }
                    break;
                }
                if ($isAnonymous) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j]->isIgnorable()) {
                        continue;
                    }
                    if ($tokens[$j]->id === T_STRING) {
                        $className = $tokens[$j]->text;
                        $classes[] = $currentNamespace ? $currentNamespace . '\\' . $className : $className;
                        $i = $j;
                    }
                    break;
                }
            }
        }

        return $classes;
    }

    function scan2ArrayMap():array
    {
        $map = $this->scanAllApiGroup();
        $documentMap = [];

        foreach ($map as $apiGroupName => $apiGroupInfo){
            $apiGroupNamePaths = explode('.', $apiGroupName);
            $temp = &$documentMap;

            foreach ($apiGroupNamePaths as $apiGroupNamePath){
                if(!isset($temp[$apiGroupNamePath])){
                    $temp[$apiGroupNamePath] = [
                        'apiList'=>[],
                        'children'=>[],
                        'apiGroupName'=>$apiGroupName,
                        'description'=>null,
                        'descriptionHtml'=>'',
                        'onRequestParams'=>[]
                    ];
                }
                $currentGroup = &$temp[$apiGroupNamePath];
                $temp = &$currentGroup['children'];
            }

            /** @var ApiGroup $apiGroup */
            $apiGroup = $apiGroupInfo['apiGroup'];
            /** @var ClassAttribute $classAttribute */
            $classAttribute = $apiGroupInfo['classAttribute'];
            if($apiGroup->description){
                $currentGroup['description'] = $apiGroup->description->toString();
                $currentGroup['descriptionHtml'] = $this->renderDescription($apiGroup->description);
            }
            $onRequestParams = $classAttribute->onRequest->onRequestParams;
            $currentGroup['onRequestParams'] = $this->buildRequestParams($onRequestParams);

            /**
             * @var  $apiName
             * @var Api $api
             */
            foreach ($classAttribute->apis as $apiName => $api){
                $currentGroup['apiList'][$apiName] = $this->buildApiInfo($api, $apiName);
            }

            // 每次外层循环结束，清理临时引用避免污染
            unset($currentGroup);
            unset($temp);
        }

        return $documentMap;
    }

    /**
     * 返回完整的接口文档 HTML，由调用方输出或保存。
     */
    function scan2html(): string
    {
        $documentMap = $this->scan2ArrayMap();
        $template = $this->readTemplate();
        $descriptionHtml = $this->renderDescription($this->config->getDescription());
        return strtr($template, [
            '{{$introduction}}' => '<h1>' . $this->escape($this->config->getProjectName()) . '</h1>' . $descriptionHtml,
            '{{$sideBar}}' => $this->buildMenu($documentMap),
            '{{$docData}}' => json_encode($this->normalizeJson($documentMap), self::JSON_FLAGS),
            '{{$config}}' => json_encode([
                'projectName' => $this->config->getProjectName(),
                'host' => $this->config->getHost(),
                'hasDescription' => $this->config->getDescription() !== null,
            ], self::JSON_FLAGS),
        ]);
    }

    // 请求参数与响应参数使用不同的数据结构，分别构建以避免字段含义混淆。
    private function buildRequestParams(array $params, ?array $sources = null, int $depth = 0, string $pathPrefix = '', array $visitedClasses = []): array
    {
        if ($depth > ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation('ObjectParam/ListParam nesting must not exceed ' . ValidateRequest::MAX_NESTING_DEPTH . ' levels');
        }
        $result = [];
        /** @var Param $param */
        foreach ($params as $paramName => $param){
            $displayName = $pathPrefix === '' ? $paramName : $pathPrefix . '.' . $paramName;
            $result[$paramName] = [
                'type'=>$param->type?->name,
                'from'=>$sources ?? array_map(static fn(ParamFrom $source): string => $source->name, $param->from),
                'description'=>$param->description ? $param->description->toString() : null,
                'defaultValue'=>$param->value,
                'ignoreAction'=>$param->ignoreAction,
                'deprecated'=>$param->deprecated,
            ];
            $validateRules = [];
            /** @var AbstractValidator $validateRule */
            foreach ($param->validate as $validateRule){
                $validateRules[$validateRule::ruleName()] = [
                    'msg'=>$validateRule->errorMsg($displayName, $this->config->getValidateMsgMap()),
                    'args'=>$validateRule->getRuleArgs()
                ];
            }
            $result[$paramName]['validateRules'] = $validateRules;

            if ($param instanceof ObjectParam) {
                $result[$paramName]['type'] = 'object';
                if ($param->class !== null && !isset($visitedClasses[$param->class])) {
                    $nextVisited = $visitedClasses;
                    $nextVisited[$param->class] = true;
                    $result[$paramName]['children'] = $this->buildRequestParams(
                        DtoSchemaCache::getInstance()->getFields($param->class),
                        $result[$paramName]['from'],
                        $depth + 1,
                        $displayName,
                        $nextVisited
                    );
                }
            } elseif ($param instanceof ListParam) {
                $result[$paramName]['type'] = 'array';
                $itemTemplate = $param->getItemTemplate();
                if ($itemTemplate !== null) {
                    $itemName = $displayName . '[]';
                    $result[$paramName]['items'] = $this->buildRequestParams(
                        [$itemName => $itemTemplate],
                        $result[$paramName]['from'],
                        $depth + 1,
                        '',
                        $visitedClasses
                    )[$itemName];
                }
            }
        }
        return $result;
    }

    // 文档路径只参与输出，不回写 AttributeCache 中的 Api 定义。
    private function buildRequestPath(string $className, string $apiName): string
    {
        $path = substr($className, strlen($this->controllerNameSpace));
        $path = str_replace('\\', '/', $path);
        $paths = explode('/', $path);
        $tailController = $paths[count($paths) - 1];
        if (strtolower($tailController) == 'index') {
            array_pop($paths);
        }
        $paths = array_map('lcfirst', $paths);
        $requestPath = implode('/', $paths);
        if (strtolower($apiName) != 'index') {
            $requestPath = "{$requestPath}/{$apiName}";
        } else {
            $requestPath = "{$requestPath}/";
        }
        return $requestPath;
    }

    private function buildApiInfo(Api $api, string $apiName): array
    {
        $info = [
            'apiName'=>$apiName,
            'deprecated'=>$api->deprecated,
            'allowMethod'=>$api->allowMethod->name,
            'acceptContentType'=>$api->acceptContentType?->name,
            'requestPath'=>$this->buildRequestPath($api->relateClass, $apiName),
            'requestParams'=>[],
            'responseParams'=>[],
            'requestExamples'=>[],
            'responseExamples'=>[
                'success'=>[],
                'fail'=>[]
            ],
            'description'=>$api->description ? $api->description->toString() : null,
            'descriptionHtml'=>$this->renderDescription($api->description),
        ];
        if ($api->requestParam instanceof ObjectParam) {
            $sources = array_map(static fn(ParamFrom $source): string => $source->name, $api->requestParam->from);
            $info['requestParams'] = $this->buildRequestParams(
                DtoSchemaCache::getInstance()->getFields($api->requestParam->class),
                $sources,
                0,
                '',
                [$api->requestParam->class => true]
            );
        } elseif ($api->requestParam instanceof ListParam) {
            $info['requestParams'] = $this->buildRequestParams(['body' => $api->requestParam]);
            if (isset($info['requestParams']['body'])) {
                $info['requestParams']['body']['isRoot'] = true;
            }
        } else {
            $info['requestParams'] = $this->buildRequestParams($api->requestParam);
        }
        $info['responseParams'] = $this->buildResponseParams($api->responseParam);
        foreach ($api->requestExamples as $example) {
            $info['requestExamples'][] = $this->formatExample($example->toString());
        }
        foreach ($api->responseExamples as $example) {
            if($example->isSuccessResponse()){
                $info['responseExamples']['success'][] = $this->formatExample($example->toString());
            }else{
                $info['responseExamples']['fail'][] = $this->formatExample($example->toString());
            }
        }
        return $info;
    }

    // 仅格式化展示，不修改 Example 对象的原始内容或实际发送的数据。
    private function formatExample(string $content): string
    {
        try {
            json_decode($content, flags: JSON_THROW_ON_ERROR);
            return $this->formatJson($content);
        } catch (JsonException) {
            // 非 JSON 继续尝试 XML；普通文本和不完整示例原样展示。
        }
        if (!str_starts_with(ltrim($content), '<') || stripos($content, '<!DOCTYPE') !== false) {
            return $content;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $document->preserveWhiteSpace = false;
            if (!$document->loadXML($content, LIBXML_NONET)) {
                return $content;
            }
            // 混合文本或显式保留空白的 XML 不插入缩进，避免改变文本含义。
            $xpath = new DOMXPath($document);
            if ($xpath->query('//*[text()[normalize-space(.) != ""] and *] | //*[@xml:space="preserve"]')->length > 0) {
                return $content;
            }
            $document->formatOutput = true;
            return rtrim($document->saveXML() ?: $content);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    // JSON 已经过语法检查；只调整字符串外的空白，保留大整数、数字精度和重复键。
    private function formatJson(string $content): string
    {
        $result = '';
        $depth = 0;
        $inString = false;
        $escaped = false;
        $previous = '';
        $length = strlen($content);
        for ($index = 0; $index < $length; $index++) {
            $char = $content[$index];
            if ($inString) {
                $result .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }
            if (str_contains(" \t\r\n", $char)) {
                continue;
            }
            if ($char === '"') {
                $inString = true;
                $result .= $char;
            } elseif ($char === '{' || $char === '[') {
                $depth++;
                $result .= $char;
                $next = $index + 1 + strspn($content, " \t\r\n", $index + 1);
                if (!in_array($content[$next] ?? '', ['}', ']'], true)) {
                    $result .= "\n" . str_repeat('    ', $depth);
                }
            } elseif ($char === '}' || $char === ']') {
                $depth--;
                if (!in_array($previous, ['{', '['], true)) {
                    $result .= "\n" . str_repeat('    ', $depth);
                }
                $result .= $char;
            } elseif ($char === ',') {
                $result .= ",\n" . str_repeat('    ', $depth);
            } elseif ($char === ':') {
                $result .= ': ';
            } else {
                $result .= $char;
            }
            $previous = $char;
        }
        return $result;
    }

    private function buildResponseParams(array $params): array
    {
        $result = [];
        /** @var ResParam $param */
        foreach ($params as $param) {
            $result[] = [
                'name' => $param->name,
                'exampleValue' => $param->exampleValue,
                'type' => $param->paramType->value,
                'description' => is_string($param->description)
                    ? $param->description : $param->description?->toString(),
            ];
        }
        return $result;
    }

    private function normalizeJson(mixed $value): mixed
    {
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->normalizeJson($item);
            }
        }
        return $value;
    }

    private function buildMenu(array $infoMap, array $path = []): string
    {
        $html = '<ul>';
        foreach ($infoMap as $name => $info) {
            $groupPath = [...$path, (string)$name];
            $children = $this->buildMenu($info['children'], $groupPath);
            // 保留包含有效子菜单的父分组，只隐藏整棵子树都没有接口的节点。
            if (empty($info['apiList']) && $children === '<ul></ul>') {
                continue;
            }
            $pathAttribute = $this->escape(json_encode($groupPath, self::JSON_FLAGS));
            $html .= '<li class="menu-group"><button type="button" class="group-toggle" aria-expanded="false" data-path="'
                . $pathAttribute . '"><span class="menu-arrow" aria-hidden="true">▸</span> '
                . $this->escape((string)$name) . '</button><ul hidden>';
            foreach (array_keys($info['apiList']) as $apiName) {
                $html .= '<li><a href="#" data-path="' . $pathAttribute . '" data-api="'
                    . $this->escape((string)$apiName) . '">' . $this->escape((string)$apiName) . '</a></li>';
            }
            if (!empty($info['children'])) {
                // 子分组的 li 直接嵌入当前分组的列表，支持任意层级。
                $html .= substr($children, 4, -5);
            }
            $html .= '</ul></li>';
        }
        return $html . '</ul>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // 源码分文件维护，生成时内联到模板，输出仍为独立 HTML。
    private function readTemplate(): string
    {
        $template = $this->readTemplateFile(__DIR__ . '/doc.tpl');
        return preg_replace_callback(
            '/\{\{\$asset:([a-z0-9-]+\.(?:css|js))\}\}/',
            fn(array $match): string => $this->readTemplateFile(__DIR__ . '/assets/' . $match[1]),
            $template
        );
    }

    private function readTemplateFile(string $path): string
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new Annotation("Unable to read document template file {$path}");
        }
        return $content;
    }

    private function renderDescription(?AbstractDescription $description): string
    {
        if ($description === null) {
            return '';
        }
        $text = $description->toString();
        if ($description instanceof Markdown) {
            return (new ParserDown())->text($text);
        }
        return '<pre>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
    }

}
