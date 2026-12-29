<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document\Fixtures;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup, ListItems, OnRequest, Param, ParamDoc};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod as M, ParamFrom as F, ParamType};
use EasySwoole\HttpAnnotation\Validator\{MinLength, Required};

#[ApiGroup('重复参数')]
final class Repeated extends AnnotationController
{
    private array $calls = [];

    // Deliberately declared before the hook with lower order.
    #[OnRequest(order: 20, paramFrom: F::JSON)]
    protected function checkLogin(
        #[Param(F::HEADER, 'x-token', validate: [new MinLength(3)])]
        #[ParamDoc('登录凭证', examples: ['abc'])]
        string $session,
        #[Param(key: 'id', preHandler: 'trim')] string $rawId,
        #[Param(preHandler: 'array_reverse')] array $codes,
    ): bool {
        $this->calls[] = [__FUNCTION__, $session, $rawId, $codes];
        return true;
    }

    #[OnRequest(order: 10)]
    protected function checkTenant(
        #[Param(F::HEADER, 'X-Token', validate: [new Required()])]
        #[ParamDoc('租户凭证', deprecated: true)] string $token,
    ): bool {
        $this->calls[] = [__FUNCTION__, $token];
        return true;
    }

    #[Api(M::POST, F::JSON)]
    public function inspect(
        #[Param] int $id,
        #[Param] #[ListItems(ParamType::INT)] array $codes,
        #[Param(F::HEADER, 'X-TOKEN')] ?string $token = null,
    ): void {
        $this->calls[] = [__FUNCTION__, $token, $id, $codes];
        $this->writeJson(200, $this->calls);
    }

    #[Api(M::POST)]
    public function bothGuards(): void {}

    #[Api(ignoreOnRequest: ['checkLogin'])]
    public function tenantOnly(): void {}

    #[Api(ignoreOnRequest: ['checkTenant', 'checkLogin'])]
    public function noGuards(): void {}

    #[Api(M::POST)]
    public function partialMatch(#[Param([F::GET, F::JSON])] int $id): void {}
}
