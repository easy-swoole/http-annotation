<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\Component\Singleton;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ExtendParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Attributes\Property\Context;
use EasySwoole\HttpAnnotation\Attributes\Property\Di;
use EasySwoole\HttpAnnotation\Bean\ClassAttribute;
use EasySwoole\HttpAnnotation\Bean\PropertyAttribute;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use ReflectionClass;

class AttributeCache
{
    use Singleton;

    private const forbidMethodList = [
        '__hook', '__destruct',
        '__clone', '__construct', '__call',
        '__callStatic', '__get', '__set',
        '__isset', '__unset', '__sleep',
        '__wakeup', '__toString', '__invoke',
        '__set_state', '__debugInfo',
        'onRequest'
    ];

    protected array $map = [];

    function parseClass(string $className):ClassAttribute
    {
        if(isset($this->map[$className])){
            return $this->map[$className];
        }
        $classInfo = new ClassAttribute();
        $reflectionClass = new ReflectionClass($className);

        $this->parseApiGroup($reflectionClass, $className, $classInfo);
        $this->parseGlobalPreCalls($reflectionClass, $classInfo);
        $this->parseMethods($reflectionClass, $className, $classInfo);
        $this->parseProperties($reflectionClass, $className, $classInfo);
        $this->parseOnRequest($reflectionClass, $className, $classInfo);
        $this->validateGetOnRequestParams($className, $classInfo);

        // 只缓存完整且通过校验的扫描结果。
        $this->map[$className] = $classInfo;
        return $classInfo;
    }

    private function parseApiGroup(ReflectionClass $reflectionClass, string $className, ClassAttribute $classInfo): void
    {
        $apiGroup = $reflectionClass->getAttributes(ApiGroup::class);
        if (empty($apiGroup)) {
            return;
        }
        try {
            /** @var ApiGroup $t */
            $t = $apiGroup[0]->newInstance();
            $t->relateClass = $reflectionClass->getName();
            if ($t->description) {
                $t->description->relateClass = $reflectionClass->getName();
            }
            $classInfo->apiGroup = $t;
        } catch (\Throwable $throwable) {
            throw new Annotation("{$throwable->getMessage()} in {$className} for ApiGroup attribute");
        }
    }

    private function parseGlobalPreCalls(ReflectionClass $reflectionClass, ClassAttribute $classInfo): void
    {
        foreach ($reflectionClass->getAttributes(PreCall::class) as $preCall) {
            try {
                /** @var PreCall $instance */
                $instance = $preCall->newInstance();
                $classInfo->globalPreCall[] = $instance;
            } catch (\Throwable $throwable) {
                throw new Annotation($throwable->getMessage());
            }
        }
    }

    private function parseMethods(ReflectionClass $reflectionClass, string $className, ClassAttribute $classInfo): void
    {
        foreach ($reflectionClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $methodItem) {
            if (in_array($methodItem->getName(), self::forbidMethodList, true) || $methodItem->isStatic()) {
                continue;
            }
            $api = $methodItem->getAttributes(Api::class);
            if (!empty($api)) {
                try {
                    /** @var Api $apiTag */
                    $apiTag = $api[0]->newInstance();
                    $apiTag->relateClass = $reflectionClass->getName();
                    $apiTag->relateMethod = $methodItem->getName();
                    if ($apiTag->description) {
                        $apiTag->description->relateClass = $reflectionClass->getName();
                        $apiTag->description->relateMethod = $methodItem->getName();
                    }
                    $apiTag->apiName = $methodItem->getName();
                    $classInfo->apis[$methodItem->getName()] = $apiTag;
                } catch (\Throwable $throwable) {
                    throw new Annotation(message: "{$throwable->getMessage()} in {$className} method {$methodItem->getName()}");
                }
            }
            foreach ($methodItem->getAttributes(PreCall::class) as $preCall) {
                try {
                    $classInfo->methodPreCall[$methodItem->getName()][] = $preCall->newInstance();
                } catch (\Throwable $throwable) {
                    throw new Annotation(message: $throwable->getMessage());
                }
            }
        }
    }

    private function parseProperties(ReflectionClass $reflectionClass, string $className, ClassAttribute $classInfo): void
    {
        $properties = $reflectionClass->getProperties(\ReflectionProperty::IS_PUBLIC | \ReflectionProperty::IS_PROTECTED);
        foreach ($properties as $propertyItem) {
            $attr = new PropertyAttribute();
            $di = $propertyItem->getAttributes(Di::class);
            if (!empty($di)) {
                try {
                    /** @var Di $diInstance */
                    $diInstance = $di[0]->newInstance();
                    $attr->di = $diInstance;
                } catch (\Throwable $throwable) {
                    throw new Annotation("{$throwable->getMessage()} in {$className} property {$propertyItem->getName()} for Di attribute");
                }
            }
            $context = $propertyItem->getAttributes(Context::class);
            if (!empty($context)) {
                if ($di) {
                    throw new Annotation("class {$className} property {$propertyItem->getName()} Di Attribute is already defined");
                }
                try {
                    /** @var Context $contextInstance */
                    $contextInstance = $context[0]->newInstance();
                    $attr->context = $contextInstance;
                } catch (\Throwable $throwable) {
                    throw new Annotation("{$throwable->getMessage()} in {$className} property {$propertyItem->getName()} for Context attribute");
                }
            }
            $classInfo->propertyAttribute[$propertyItem->getName()] = $attr;
        }
    }

    private function parseOnRequest(ReflectionClass $reflectionClass, string $className, ClassAttribute $classInfo): void
    {
        $onRequest = $reflectionClass->getMethod('onRequest');
        $extendParam = $onRequest->getAttributes(ExtendParam::class);
        if (!empty($extendParam)) {
            try {
                /** @var ExtendParam $t */
                $t = $extendParam[0]->newInstance();
                $classInfo->onRequest->extendParam = $t;
            } catch (\Throwable $throwable) {
                throw new Annotation(message: "{$throwable->getMessage()} for ExtendParam attribute in {$className} method onRequest");
            }
        }

        foreach ($onRequest->getAttributes(Param::class) as $param) {
            try {
                /** @var Param $instance */
                $instance = $param->newInstance();
                if (trim($instance->name) === '') {
                    throw new Annotation('onRequest param name must not be empty');
                }
                if (isset($classInfo->onRequest->onRequestParams[$instance->name])) {
                    throw new Annotation("onRequest param {$instance->name} define duplicate");
                }
                $classInfo->onRequest->onRequestParams[$instance->name] = $instance;
            } catch (\Throwable $throwable) {
                throw new Annotation(message: "{$throwable->getMessage()} for Param attribute in {$className} method onRequest");
            }
        }

        if ($classInfo->onRequest->extendParam) {
            $parentClass = $reflectionClass->getParentClass();
            if ($parentClass && $parentClass->isSubclassOf(AnnotationController::class)) {
                $parentAttribute = static::getInstance()->parseClass($parentClass->getName());
                $parentOnRequestParams = $parentAttribute->onRequest->onRequestParams;
                if (!empty($classInfo->onRequest->extendParam->parentParamsName)) {
                    /** @var Param $temp */
                    foreach ($parentOnRequestParams as $temp) {
                        if (!in_array($temp->name, $classInfo->onRequest->extendParam->parentParamsName)) {
                            unset($parentOnRequestParams[$temp->name]);
                        }
                    }
                }
                foreach ($parentOnRequestParams as $temp) {
                    // 子类定义优先
                    if (!isset($classInfo->onRequest->onRequestParams[$temp->name])) {
                        $classInfo->onRequest->onRequestParams[$temp->name] = $temp;
                    }
                }
            }
        }
    }

    // 继承与覆盖完成后，检查实际作用于 GET action 的公共参数。
    private function validateGetOnRequestParams(string $className, ClassAttribute $classInfo): void
    {
        foreach ($classInfo->apis as $actionName => $api) {
            if ($api->allowMethod !== HttpMethod::GET) {
                continue;
            }
            foreach ($classInfo->onRequest->onRequestParams as $param) {
                if (in_array($actionName, $param->ignoreAction, true)
                    || (is_array($api->requestParam) && isset($api->requestParam[$param->name]))) {
                    continue;
                }
                if (!in_array(ParamFrom::GET, $param->from, true)) {
                    $sources = implode(', ', array_map(static fn(ParamFrom $source): string => $source->name, $param->from));
                    throw new Annotation(
                        "class {$className}, action {$actionName}: Api allowMethod GET conflicts with onRequest param {$param->name} FROM [{$sources}]; "
                        . 'the applicable onRequest parameter must include ParamFrom::GET, be overridden by the action, or exclude this action via ignoreAction'
                    );
                }
            }
        }
    }
}
