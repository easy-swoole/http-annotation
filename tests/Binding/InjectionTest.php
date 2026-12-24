<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Component\Di;
use EasySwoole\Http\{Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, Param};
use EasySwoole\HttpAnnotation\Attributes\Property\Di as Inject;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\{Annotation, ParamValidateFail};
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\HttpAnnotation\Validator\{Min, Required};
use PHPUnit\Framework\TestCase;

final class Injected extends AnnotationController
{
    #[Inject('test-object')]
    protected \stdClass $original;

    public ?\Throwable $failure = null;
    public array $result = [];
    public int $messageCalls = 0;

    protected function validationMessages(): array
    {
        ++$this->messageCalls;
        return ['type.float' => 'invalid {field}'];
    }

    protected function onException(\Throwable $throwable): void
    {
        $this->failure = $throwable;
    }

    #[Api]
    public function run(
        #[Param(ParamFrom::DI, 'test-object')] \stdClass $input,
        #[Param(ParamFrom::DI, 'test-price', validate: [new Required(), new Min(1, 'literal {field}')])] float $price,
    ): void {
        $this->result = [$this->original, $input, $price];
    }
}

final class InjectionTest extends TestCase
{
    protected function tearDown(): void
    {
        Di::getInstance()->delete('test-object')->delete('test-price');
    }

    private function dispatch(mixed $price): Injected
    {
        Di::getInstance()->set('test-price', $price);
        $controller = new Injected(new Request(), new Response(), 'run');
        $controller->__hook();
        return $controller;
    }

    public function testVirtualInjectionRequiresASetter(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Property hooks require PHP 8.4');
        }
        require_once __DIR__ . '/PropertyHooks.inc';
        Di::getInstance()->set('test-price', 7);
        $controller = new WritableHook(new Request(), new Response(), 'read');
        $controller->__hook();
        self::assertSame(7, $controller->received);

        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('Invalid injection property price');
        ControllerSchema::get(GetterOnly::class);
    }

    public function testInstancesAndMessagesAreRequestScoped(): void
    {
        $object = new \stdClass();
        Di::getInstance()->set('test-object', $object);
        $valid = $this->dispatch(7);
        self::assertNull($valid->failure);
        self::assertSame([$object, $object, 7.0], $valid->result);
        self::assertSame(0, $valid->messageCalls);
        $invalid = $this->dispatch('7');
        self::assertInstanceOf(ParamValidateFail::class, $invalid->failure);
        self::assertSame('type.float', $invalid->failure->getMessageKey());
        self::assertSame('invalid test-price', $invalid->failure->getMessage());
        self::assertSame(1, $invalid->messageCalls);
        $explicit = $this->dispatch(0);
        self::assertSame('literal {field}', $explicit->failure->getMessage());
        self::assertSame(0, $explicit->messageCalls);
        $weak = \WeakReference::create($valid);
        unset($valid);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
