<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\Component\Singleton;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ExtendParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Attributes\Property\Context;
use EasySwoole\HttpAnnotation\Attributes\Property\Di;
use EasySwoole\HttpAnnotation\Bean\ClassAttribute;
use EasySwoole\HttpAnnotation\Bean\ClassOnRequest;
use EasySwoole\HttpAnnotation\Bean\PropertyAttribute;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use ReflectionAttribute;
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
        $this->parseOnRequest($reflectionClass, $classInfo->onRequest);
        $this->resolveContentTypes($className, $classInfo);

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
            throw new Annotation("{$throwable->getMessage()} in {$className} for ApiGroup attribute", previous: $throwable);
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
                throw new Annotation($throwable->getMessage(), previous: $throwable);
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
                    throw new Annotation(message: "{$throwable->getMessage()} in {$className} method {$methodItem->getName()}", previous: $throwable);
                }
            }
            foreach ($methodItem->getAttributes(PreCall::class) as $preCall) {
                try {
                    $classInfo->methodPreCall[$methodItem->getName()][] = $preCall->newInstance();
                } catch (\Throwable $throwable) {
                    throw new Annotation(message: $throwable->getMessage(), previous: $throwable);
                }
            }
        }
    }

    private function parseProperties(ReflectionClass $reflectionClass, string $className, ClassAttribute $classInfo): void
    {
        $properties = $reflectionClass->getProperties(\ReflectionProperty::IS_PUBLIC | \ReflectionProperty::IS_PROTECTED);
        foreach ($properties as $propertyItem) {
            $di = $propertyItem->getAttributes(Di::class);
            $context = $propertyItem->getAttributes(Context::class);
            if (!$di && !$context) {
                continue;
            }
            $attr = new PropertyAttribute();
            if (!empty($di)) {
                try {
                    /** @var Di $diInstance */
                    $diInstance = $di[0]->newInstance();
                    $attr->di = $diInstance;
                } catch (\Throwable $throwable) {
                    throw new Annotation("{$throwable->getMessage()} in {$className} property {$propertyItem->getName()} for Di attribute", previous: $throwable);
                }
            }
            if (!empty($context)) {
                if ($di) {
                    throw new Annotation("class {$className} property {$propertyItem->getName()} Di Attribute is already defined");
                }
                try {
                    /** @var Context $contextInstance */
                    $contextInstance = $context[0]->newInstance();
                    $attr->context = $contextInstance;
                } catch (\Throwable $throwable) {
                    throw new Annotation("{$throwable->getMessage()} in {$className} property {$propertyItem->getName()} for Context attribute", previous: $throwable);
                }
            }
            $classInfo->propertyAttribute[$propertyItem->getName()] = $attr;
        }
    }

    private function parseOnRequest(ReflectionClass $reflectionClass, ClassOnRequest $definition): void
    {
        $onRequest = $reflectionClass->getMethod('onRequest');
        $className = $onRequest->getDeclaringClass()->getName();
        $extendParam = $onRequest->getAttributes(ExtendParam::class);
        if (!empty($extendParam)) {
            try {
                /** @var ExtendParam $t */
                $t = $extendParam[0]->newInstance();
                $definition->extendParam = $t;
            } catch (\Throwable $throwable) {
                throw new Annotation(message: "{$throwable->getMessage()} for ExtendParam attribute in {$className} method onRequest", previous: $throwable);
            }
        }

        foreach ($onRequest->getAttributes(Param::class, ReflectionAttribute::IS_INSTANCEOF) as $param) {
            try {
                /** @var Param $instance */
                $instance = $param->newInstance();
                if (trim($instance->name) === '') {
                    throw new Annotation('onRequest param name must not be empty');
                }
                if ($instance instanceof ObjectParam && $instance->class === null) {
                    throw new Annotation("ObjectParam {$instance->name} must specify a DTO class");
                }
                if (isset($definition->onRequestParams[$instance->name])) {
                    throw new Annotation("onRequest param {$instance->name} define duplicate");
                }
                $definition->onRequestParams[$instance->name] = $instance;
            } catch (\Throwable $throwable) {
                throw new Annotation(message: "{$throwable->getMessage()} for Param attribute in {$className} method onRequest", previous: $throwable);
            }
        }

        if (!$definition->extendParam) {
            return;
        }
        // 继承的是声明此方法的父类公共参数，不提前扫描或校验父类 action。
        $parent = $onRequest->getDeclaringClass()->getParentClass();
        if (!$parent || !$parent->isSubclassOf(AnnotationController::class)) {
            return;
        }
        $inherited = new ClassOnRequest();
        $this->parseOnRequest($parent, $inherited);
        $names = $definition->extendParam->parentParamsName;
        foreach ($inherited->onRequestParams as $param) {
            if (!$names || in_array($param->name, $names, true)) {
                $definition->onRequestParams[$param->name] ??= $param;
            }
        }
    }

    // 普通 action 的同名参数覆盖公共参数，根对象的内部字段独立于公共参数。
    private function resolveContentTypes(string $className, ClassAttribute $classInfo): void
    {
        $publicParams = $classInfo->onRequest->onRequestParams;
        if (!$publicParams) {
            return;
        }
        foreach ($classInfo->apis as $actionName => $api) {
            $params = is_array($api->requestParam) ? $api->requestParam : [$api->requestParam];
            foreach ($publicParams as $name => $param) {
                if (in_array($actionName, $param->ignoreAction, true)
                    || (is_array($api->requestParam) && isset($api->requestParam[$name]))) {
                    continue;
                }
                $params[] = $param;
            }
            try {
                $api->acceptContentType = $api->resolveContentType($params);
            } catch (Annotation $error) {
                throw new Annotation("class {$className}, action {$actionName}: {$error->getMessage()}", previous: $error);
            }
        }
    }
}
