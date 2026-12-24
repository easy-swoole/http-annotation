<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Component\Context\ContextManager;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\{Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, Param};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

final class TenantOrders extends AnnotationController
{
    public ?array $result = null;
    public ?\Throwable $error = null;

    public static function pause(string $order): string
    {
        Coroutine::yield();
        return $order;
    }

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function save(
        #[Param(preHandler: [self::class, 'pause'])] string $order,
        #[Param(ParamFrom::CONTEXT, 'tenant')] int $tenant,
        #[Param] int $amount,
    ): void {
        $this->result = [$order, $tenant, $amount];
    }

    protected function validationMessages(): array
    {
        return ['type.int' => ContextManager::getInstance()->get('tenant') . ' {field}'];
    }

    protected function onException(\Throwable $throwable): void
    {
        $this->error = $throwable;
    }
}

final class RequestIsolationTest extends TestCase
{
    public function testInterleavedRequestsKeepTheirOwnInputContextAndMessages(): void
    {
        $controllers = [];
        Coroutine\run(static function () use (&$controllers): void {
            $cids = [];
            foreach ([1 => 10, 2 => 'bad', 3 => 30, 4 => 'bad'] as $tenant => $amount) {
                $body = json_encode(['order' => "order-$tenant", 'amount' => $amount], JSON_THROW_ON_ERROR);
                $request = (new Request())->withMethod('POST')->withBody(new Stream($body));
                $controller = new TenantOrders($request, new Response(), 'save');
                $controllers[$tenant] = $controller;
                $cids[] = Coroutine::create(static function () use ($tenant, $controller): void {
                    ContextManager::getInstance()->set('tenant', $tenant);
                    $controller->__hook();
                });
            }
            // 所有请求都已解码 JSON，在读取 Context 前暂停。
            foreach ($cids as $cid) {
                Coroutine::resume($cid);
            }
        });

        foreach ([1, 3] as $tenant) {
            self::assertNull($controllers[$tenant]->error);
            self::assertSame(["order-$tenant", $tenant, 10 * $tenant], $controllers[$tenant]->result);
        }
        foreach ([2, 4] as $tenant) {
            $error = $controllers[$tenant]->error;
            self::assertNull($controllers[$tenant]->result);
            self::assertInstanceOf(ParamValidateFail::class, $error);
            self::assertSame(ParamFrom::JSON, $error->getSource());
            self::assertSame("$tenant amount", $error->getMessage());
        }
    }
}
