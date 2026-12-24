<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation;

use EasySwoole\HttpAnnotation\Attributes\Property\Di;
use EasySwoole\HttpAnnotation\Binding\ArgumentBinder;
use EasySwoole\HttpAnnotation\Binding\RequestInput;
use EasySwoole\HttpAnnotation\Binding\ValidationMessage;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Exception\RequestMethodNotAllow;
use EasySwoole\HttpAnnotation\Schema\ActionDefinition;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\Http\AbstractInterface\Controller;

abstract class AnnotationController extends Controller
{
    protected function validationMessages(): array
    {
        return [];
    }

    protected function __executeAction(?string $action): void
    {
        $schema = ControllerSchema::get(static::class);
        $definition = $schema->findApi($action);
        if ($definition === null) {
            $this->actionNotFound($action);
            return;
        }

        if (!$this->runClassPreCall($schema, $action)) {
            return;
        }
        $this->checkRequestMethod($definition->api->allowMethod);
        $this->injectProperties($schema);

        $messages = new ValidationMessage($this->validationMessages(...));
        $binder = new ArgumentBinder(new RequestInput($this->request(), $messages), $messages);
        foreach ($definition->onRequests as $method) {
            $args = $binder->arguments($method);
            if ($this->{$method->name}(...$args) === false) {
                return;
            }
        }
        if ($this->onRequest($action) === false) {
            return;
        }

        $method = $definition->method;
        $args = $binder->arguments($method);
        if (!$this->runMethodPreCall($definition)) {
            return;
        }
        $this->{$method->name}(...$args);
    }

    private function checkRequestMethod(HttpMethod $allowed): void
    {
        $actual = $this->request()->getMethod();
        if ($actual !== $allowed->name) {
            throw new RequestMethodNotAllow("$actual not allowed, expected $allowed->name", 405);
        }
    }

    private function injectProperties(ControllerSchema $schema): void
    {
        foreach ($schema->properties as $name => $attribute) {
            $this->{$name} = $attribute instanceof Di
                ? \EasySwoole\Component\Di::getInstance()->get($attribute->key)
                : \EasySwoole\Component\Context\ContextManager::getInstance()->get($attribute->key);
        }
    }

    private function runClassPreCall(ControllerSchema $schema, string $action): bool
    {
        return $schema->preCall === null
            || ($schema->preCall->call)($action, $this->request(), $this->response()) !== false;
    }

    private function runMethodPreCall(ActionDefinition $definition): bool
    {
        return $definition->preCall === null
            || ($definition->preCall->call)($this->request(), $this->response()) !== false;
    }
}
