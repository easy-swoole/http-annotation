<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Integration\HttpController;

use EasySwoole\HttpAnnotation\Tests\Integration\Dto\OrderChange;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\OnRequest;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Exception\RequestMethodNotAllow;
use EasySwoole\HttpAnnotation\Validator\Min;

#[ApiGroup('订单查询与更新')]
final class Order extends AnnotationController
{
    #[OnRequest]
    protected function checkSession(
        #[Param(from: ParamFrom::HEADER, key: 'X-Demo-Session')]
        ?string $token = null,
    ): bool {
        if ($token === 'demo') {
            return true;
        }
        $this->writeJson(401, null, 'login required');
        return false;
    }

    #[Api]
    public function detail(
        #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
        int $orderId,
        #[Param(key: 'id')] ?int $queryId = null,
    ): void {
        $this->writeJson(200, ['id' => $orderId, 'queryId' => $queryId]);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(#[Param] OrderChange $request): void
    {
        $changes = $request->toArray(
            AbstractDto::FILTER_PROVIDED,
            only: ['remark', 'status'],
        );
        $this->writeJson(200, ['id' => $request->orderId, 'changes' => $changes]);
    }

    protected function onException(\Throwable $throwable): void
    {
        if ($throwable instanceof RequestMethodNotAllow) {
            $this->response()->withStatus(405)->withHeader('Allow', 'GET, POST');
            return;
        }
        if ($throwable instanceof ParamValidateFail) {
            $this->writeJson(422, null, 'invalid input');
            return;
        }
        throw $throwable;
    }
}
