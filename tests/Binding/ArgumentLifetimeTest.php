<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\{Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, OnRequest, Param, PreCall};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom};
use PHPUnit\Framework\TestCase;
use WeakReference;

final class GuardInput extends AbstractDto
{
    #[Param(preHandler: [self::class, 'observe'])]
    public array $order;

    public static function observe(\stdClass $order): array
    {
        return ['raw' => WeakReference::create($order)];
    }
}

final class OrderLifetime extends AnnotationController
{
    private WeakReference $guardInput;
    public bool $guardReleased;
    public array $result;

    #[OnRequest(paramFrom: ParamFrom::JSON)]
    protected function check(#[Param] GuardInput $input): bool
    {
        $this->guardInput = WeakReference::create($input);
        $this->request()->withAttribute('rawOrder', $input->order['raw']);
        return true;
    }

    protected function onRequest(?string $action): ?bool
    {
        $this->guardReleased = $this->guardInput->get() === null;
        return true;
    }

    public static function beforeSave(Request $request, Response $response): void
    {
        $request->withAttribute('rawReleased', $request->getAttribute('rawOrder')->get() === null);
    }

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    #[PreCall([self::class, 'beforeSave'])]
    public function save(#[Param] array $order): void
    {
        $this->result = $order;
    }
}

final class ArgumentLifetimeTest extends TestCase
{
    public function testGuardArgumentsAndDecodedBodyAreReleasedAfterTheirLastUse(): void
    {
        $request = (new Request())->withMethod('POST')->withBody(new Stream('{"order":{"id":42}}'));
        $controller = new OrderLifetime($request, new Response(), 'save');
        $controller->__hook();

        self::assertTrue($controller->guardReleased);
        self::assertTrue($request->getAttribute('rawReleased'));
        self::assertSame(['id' => 42], $controller->result);
    }
}
