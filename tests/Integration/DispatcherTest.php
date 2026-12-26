<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Integration;

use EasySwoole\Http\{Dispatcher, DispatcherConfig, Request, Response};
use EasySwoole\Http\Message\{Stream, Uri};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DispatcherTest extends TestCase
{
    private function dispatcher(): Dispatcher
    {
        return new Dispatcher(new DispatcherConfig(
            namespacePrefix: __NAMESPACE__ . '\HttpController',
            globalMode: true,
            controllerDir: __DIR__ . '/HttpController',
        ));
    }

    public static function requests(): iterable
    {
        yield ['GET', '', 'demo', 200, ['id' => 42, 'queryId' => 7]];
        yield ['POST', '{"status":"0","remark":"","orderId":3}', 'demo', 200,
            ['id' => 42, 'changes' => ['remark' => null, 'status' => 0]]];
        yield ['POST', '{"status":null}', 'demo', 200, ['id' => 42, 'changes' => []]];
        yield ['POST', '{"status":2}', 'demo', 422, null];
        yield ['POST', '[1]', 'demo', 422, null];
        yield ['POST', '{', '', 401, null];
        yield ['HEAD', '', '', 405, null];
    }

    #[DataProvider('requests')]
    public function testRoutedOrders(string $method, string $body, string $token, int $status, ?array $result): void
    {
        $request = (new Request())->withMethod($method)->withUri(new Uri('/orders/42'))
            ->withHeader('X-Demo-Session', $token)->withQueryParams(['id' => '7'])->withBody(new Stream($body));
        $response = new Response();
        $this->dispatcher()->dispatch($request, $response);
        self::assertSame($status, $response->getStatusCode());
        if ($method !== 'HEAD') {
            self::assertSame(['id' => '42'], $request->getRouteParams());
            $json = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($result, $json['result']);
        }
    }
}
