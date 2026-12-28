<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\{Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, OnRequest, Param};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\Min;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

final class TenantOrders extends AnnotationController
{
    private ?int $tenant = null;
    public ?array $result = null;
    public ?\Throwable $error = null;
    public ?string $clientMessage = null;

    #[OnRequest]
    protected function selectTenant(#[Param(ParamFrom::HEADER, 'X-Tenant')] int $tenant): bool
    {
        $this->tenant = $tenant;
        return true;
    }

    public static function pause(string $order): string
    {
        Coroutine::yield();
        return $order;
    }

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function save(
        #[Param(preHandler: [self::class, 'pause'])] string $order,
        #[Param(validate: [new Min(1, 'literal {path}')])] int $amount,
    ): void {
        $this->result = [$order, $this->tenant, $amount];
    }

    protected function onException(\Throwable $throwable): void
    {
        $this->error = $throwable;
        if ($throwable instanceof ParamValidateFail) {
            $this->clientMessage = $throwable->formatMessage($this->tenant === 2 ? ChineseMap::MESSAGES : []);
        }
    }
}

final class RequestIsolationTest extends TestCase
{
    public function testInterleavedRequestsKeepTheirOwnInputPropertiesAndMessages(): void
    {
        $controllers = [];
        Coroutine\run(static function () use (&$controllers): void {
            $cids = [];
            foreach ([1 => 10, 2 => 'bad', 3 => 30, 4 => 'bad', 5 => 0] as $tenant => $amount) {
                $body = json_encode(['order' => "order-$tenant", 'amount' => $amount], JSON_THROW_ON_ERROR);
                $request = (new Request())->withMethod('POST')->withHeader('X-Tenant', (string) $tenant)
                    ->withBody(new Stream($body));
                $controller = new TenantOrders($request, new Response(), 'save');
                $controllers[$tenant] = $controller;
                $cids[] = Coroutine::create($controller->__hook(...));
            }
            // 所有请求都已写入控制器属性并解码 JSON，在读取 amount 前暂停。
            foreach ($cids as $cid) {
                Coroutine::resume($cid);
            }
        });

        foreach ([1, 3] as $tenant) {
            self::assertNull($controllers[$tenant]->error);
            self::assertSame(["order-$tenant", $tenant, 10 * $tenant], $controllers[$tenant]->result);
            self::assertNull($controllers[$tenant]->clientMessage);
        }
        foreach ([2, 4] as $tenant) {
            $error = $controllers[$tenant]->error;
            self::assertNull($controllers[$tenant]->result);
            self::assertInstanceOf(ParamValidateFail::class, $error);
            self::assertSame(ParamFrom::JSON, $error->source);
            self::assertSame('type.int', $error->messageKey);
            self::assertSame('[save] JSON.amount must be an integer', $error->getMessage());
            self::assertSame($tenant === 2 ? 'amount 必须为整数' : 'amount must be an integer',
                $controllers[$tenant]->clientMessage);
        }
        self::assertNull($controllers[5]->result);
        self::assertInstanceOf(ParamValidateFail::class, $controllers[5]->error);
        self::assertSame('literal {path}', $controllers[5]->error->getMessage());
        self::assertSame('literal {path}', $controllers[5]->clientMessage);

        $weak = \WeakReference::create($controllers[1]);
        unset($controllers);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
