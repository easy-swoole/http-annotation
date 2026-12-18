<?php

namespace EasySwoole\HttpAnnotation;

use EasySwoole\Component\Context\ContextManager;
use EasySwoole\Component\Di;
use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\ReflectionCache;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Bean\PropertyAttribute;
use EasySwoole\HttpAnnotation\Runtime\AttributeCache;
use EasySwoole\HttpAnnotation\Exception\ParamError;
use EasySwoole\HttpAnnotation\Exception\RequestMethodNotAllow;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\MsgMap\DefaultMap;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;


abstract class AnnotationController extends Controller
{
    public function __hook(array|null $actionArg = [], array|null $onRequestArg = null)
    {
        try {
            $attributeInfo = AttributeCache::getInstance()->parseClass(static::class);
            if (!$this->runPreCalls($attributeInfo->globalPreCall, [
                $this->getActionName(), $this->request(), $this->response(),
            ])) {
                return;
            }

            $actionName = $this->getActionName();
            $apiTag = $attributeInfo->apiTag($actionName);
            if ($apiTag) {
                $this->checkRequestMethod($apiTag);
            }

            $onRequest = $attributeInfo->onRequest;
            $publicParams = $onRequest->onRequestParams;
            $requestParam = $apiTag?->requestParam ?? [];
            $actionParams = is_array($requestParam) ? $requestParam : [];
            $finalParams = $this->parseParameters($onRequest->effectiveParams($actionName, $actionParams));
            $this->validateParameters($publicParams, $actionParams, $finalParams);

            // 根参数独立于命名参数，在公共参数通过校验后再解析。
            $root = is_array($requestParam) ? null : $this->parseAndValidateRoot($requestParam, $finalParams);
            $onRequestArg = $this->buildPublicArguments($publicParams, $finalParams);
            $actionArg = $apiTag ? $this->buildActionArguments($actionParams, $finalParams, $root) : [];

            $preCalls = $attributeInfo->methodPreCall[$actionName] ?? [];
            if (!$this->runPreCalls($preCalls, [$this->request(), $this->response()])) {
                return;
            }
            $this->injectProperties($attributeInfo->propertyAttribute);
        } catch (Throwable $throwable) {
            $this->onException($throwable);
            return;
        }

        parent::__hook($actionArg, $onRequestArg);
    }

    // 类级回调在参数处理前执行，方法级回调在校验和传参组装后执行。
    private function runPreCalls(array $preCalls, array $args): bool
    {
        /** @var PreCall $preCall */
        foreach ($preCalls as $preCall) {
            if (call_user_func_array($preCall->call, $args) === false) {
                return false;
            }
        }
        return true;
    }

    private function checkRequestMethod(Api $api): void
    {
        $method = $this->request()->getMethod();
        if (empty($method)) {
            throw new RequestMethodNotAllow('request method is empty');
        }
        if ($method !== $api->allowMethod->name) {
            throw new RequestMethodNotAllow("{$method} method is not allow for this request");
        }
    }

    private function parseParameters(array $definitions): array
    {
        $params = [];
        foreach ($definitions as $name => $definition) {
            $params[$name] = clone $definition;
            $params[$name]->parsedValue($this->request());
        }
        return $params;
    }

    private function createValidateRequest(Param $param, array $params): ValidateRequest
    {
        $context = new ValidateRequest($param, $this->request(), $params, static::class, $this->getActionName());
        $context->validateMsgMapClass = $this->__getValidateRuleMapClass();
        return $context;
    }

    private function parseAndValidateRoot(ObjectParam|ListParam $definition, array $publicParams): ObjectParam|ListParam
    {
        $root = clone $definition;
        $context = $this->createValidateRequest($root, $publicParams);
        $root->parseRootValue($context->request, $context);
        AbstractValidator::validateParam($context, $context->validateMsgMapClass);
        return $root;
    }

    // 所有值先解析完成，再按公共参数、action 独有参数的顺序各校验一次。
    private function validateParameters(array $publicParams, array $actionParams, array $finalParams): void
    {
        foreach ($publicParams + $actionParams as $name => $definition) {
            if (!isset($finalParams[$name])) {
                continue;
            }
            $param = $finalParams[$name];
            if ($param->validate === [] && $param::class === Param::class) {
                continue;
            }
            $context = $this->createValidateRequest($param, $finalParams);
            AbstractValidator::validateParam($context, $context->validateMsgMapClass);
        }
    }

    private function buildPublicArguments(array $publicParams, array $finalParams): array
    {
        $args = [];
        foreach ($publicParams as $name => $definition) {
            if (isset($finalParams[$name])) {
                $args[$name] = $finalParams[$name]->parsedValue();
            }
        }
        return $args;
    }

    /** @param list<ReflectionParameter> $parameters */
    private function bindRootArguments(array $parameters, ObjectParam|ListParam $rootParam, array $finalPublicParams): array
    {
        $args = [];
        $rootBound = false;
        foreach ($parameters as $parameter) {
            $name = $parameter->name;
            $type = $parameter->getType();
            $matchesDtoType = $rootParam instanceof ObjectParam
                && $type instanceof ReflectionNamedType
                && !$type->isBuiltin()
                && $rootParam->class !== null
                && is_a($rootParam->class, $type->getName(), true);

            if ($matchesDtoType && !$rootBound) {
                $args[$name] = $rootParam->parsedValue();
                $rootBound = true;
                continue;
            }
            if (array_key_exists($name, $finalPublicParams)) {
                $args[$name] = $finalPublicParams[$name]->parsedValue();
                continue;
            }
            if (!$rootBound) {
                $args[$name] = $rootParam->parsedValue();
                $rootBound = true;
                continue;
            }
            throw new ParamError("method {$this->getActionName()}() require arg: {$name} , but not define in any controller annotation");
        }
        return $args;
    }

    private function buildActionArguments(array $actionParams, array $finalParams, ObjectParam|ListParam|null $root): array
    {
        $methodRef = ReflectionCache::getInstance()->allowMethodReflection(static::class, $this->getActionName());
        $parameters = $methodRef->getParameters();
        if (empty($parameters)) {
            return [];
        }
        if ($root !== null) {
            return $this->bindRootArguments($parameters, $root, $finalParams);
        }

        $type = $parameters[0]->getType();
        $paramKey = $parameters[0]->name;
        // 同名字段优先绑定；联合或交叉类型按名称绑定，不作为收集模式。
        if (count($parameters) === 1 && $type instanceof ReflectionNamedType
            && $type->getName() === 'array' && !array_key_exists($paramKey, $finalParams)) {
            return [$paramKey => $this->collectActionArguments($actionParams, $finalParams)];
        }
        return $this->bindNamedArguments($parameters, $finalParams);
    }

    // 收集模式仅包含 action 参数，并按配置省略没有实际传入的字段。
    private function collectActionArguments(array $definitions, array $finalParams): array
    {
        $args = [];
        foreach ($definitions as $definition) {
            $param = $finalParams[$definition->name];
            if ($param->ignorePassArgWhenNotSet && !$param->hasSet()) {
                continue;
            }
            $args[$param->name] = $param->parsedValue();
        }
        return $args;
    }

    /** @param list<ReflectionParameter> $parameters */
    private function bindNamedArguments(array $parameters, array $finalParams): array
    {
        $args = [];
        foreach ($parameters as $parameter) {
            $name = $parameter->name;
            if (!array_key_exists($name, $finalParams)) {
                throw new ParamError("method {$this->getActionName()}() require arg: {$name} , but not define in any controller annotation");
            }
            $args[$name] = $finalParams[$name]->parsedValue();
        }
        return $args;
    }

    private function injectProperties(array $properties): void
    {
        /** @var PropertyAttribute $propertyAttribute */
        foreach ($properties as $property => $propertyAttribute) {
            if ($propertyAttribute->di) {
                $this->{$property} = Di::getInstance()->get($propertyAttribute->di->key);
            }
            if ($propertyAttribute->context) {
                $this->{$property} = ContextManager::getInstance()->get($propertyAttribute->context->key);
            }
        }
    }

    protected function __getValidateRuleMapClass(): string
    {
        return DefaultMap::class;
    }
}
