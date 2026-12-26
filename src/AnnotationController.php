<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation;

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

        $messages = new ValidationMessage($this->validationMessages(...));
        $binder = new ArgumentBinder(new RequestInput($this->request(), $messages), $messages);
        foreach ($definition->onRequests as $method) {
            if ($this->{$method->name}(...$binder->arguments($method)) === false) {
                return;
            }
        }
        if ($this->onRequest($action) === false) {
            return;
        }

        $method = $definition->method;
        $args = $binder->arguments($method);
        // 参数绑定结束后，PreCall 和 action 不再需要解析后的 JSON 或 XML。
        unset($binder);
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
