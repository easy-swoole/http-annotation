<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document\Fixtures;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiExample, ApiGroup, ListItems, OnRequest, Param, ParamDoc};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Example\RequestExample;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom, ParamType};

final class Tenant extends AbstractDto
{
    #[Param(ParamFrom::HEADER, 'X-Tenant')]
    #[ParamDoc('租户编号')]
    public int $tenantId;
}

abstract class AccountBase extends AnnotationController
{
    #[OnRequest(order: 20)]
    protected function checkLogin(#[Param(ParamFrom::HEADER, 'X-Token')] string $token): bool
    {
        return true;
    }
}

#[ApiGroup('后台.账户', description: new Markdown(__DIR__ . '/accounts.md'))]
final class Accounts extends AccountBase
{
    #[OnRequest(order: 10)]
    protected function checkTenant(#[Param] Tenant $tenant): bool
    {
        return true;
    }

    #[Api(HttpMethod::POST, ParamFrom::JSON, description: new Markdown(__DIR__ . '/update.md'))]
    #[ApiExample(request: new RequestExample(
        route: ['id' => 9007199254740993],
        query: ['ids' => [9007199254740993], 'amount' => 1.0],
    ))]
    public function update(
        #[Param]
        #[ParamDoc('名称', examples: ['企业全称' => '商户结算服务中心（华东地区）第一营业部'])]
        ?string $name,
    ): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON, ignoreOnRequest: ['checkLogin'])]
    public function login(#[Param] string $account): void {}

    #[Api(ignoreOnRequest: ['checkTenant', 'checkLogin'])]
    public function ping(): void {}
}

final class FilterInput extends AbstractDto
{
    #[Param]
    public int $id;
}

final class SearchPage extends AbstractDto
{
    #[Param]
    public int $page = 1;

    #[Param(ParamFrom::HEADER, 'X-Shop')]
    public int $shop;
}

// The child controller above is discovered before its parent directory.
#[ApiGroup('后台', description: '后台公共说明')]
final class Dashboard extends AnnotationController
{
    #[Api]
    public function overview(
        #[Param] array $ids,
        #[Param(ParamFrom::HEADER, 'X-Tag')] ?array $tags = null,
        #[Param(ParamFrom::HEADER, 'X-Store-Id')] #[ListItems(ParamType::INT)] array $stores = [],
    ): void {}

    #[Api(HttpMethod::POST)]
    public function notify(#[Param(ParamFrom::RAW_POST, treatAsNull: [''])] string $body): void {}

    #[Api(HttpMethod::POST, ParamFrom::POST)]
    public function export(#[Param] array $columns): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function saveFilter(
        #[Param(key: 'filter')] FilterInput $filter,
        #[Param(treatAsMissing: [''])] ?array $settings = null,
    ): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function searchOrders(
        #[Param(ParamFrom::GET)] SearchPage $pagination,
        #[Param] FilterInput $order,
        #[Param([ParamFrom::GET, ParamFrom::JSON], key: 'filter')] FilterInput $choice,
        #[Param] ?string $note = null,
    ): void {}

    #[Api(HttpMethod::POST)]
    public function filter(
        #[Param(ParamFrom::ROUTE)] int $id,
        #[Param([ParamFrom::COOKIE, ParamFrom::GET, ParamFrom::POST], key: 'filter', preHandler: 'json_decode')]
        #[ParamDoc('筛选条件')] FilterInput $filter,
    ): void {}
}
