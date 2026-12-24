# 从路由到业务调用

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

按顺序搭建订单示例，或直接查看登录豁免、商户配置与批量导入。仓库中可运行的最小订单用例见 [DispatcherTest](../../tests/Integration/DispatcherTest.php)。

[路由](#router) · [订单更新 DTO](#dto) · [订单控制器](#orders) · [Swoole 服务入口](#server) · [请求与预期结果](#requests) · [登录与部分豁免](#auth) · [商户配置与服务复用](#service)

<a id="router"></a>
## 路由

本例演示订单查询和局部更新。查询用形参，更新用 DTO。两者先检查请求头，再检查各自的业务参数。示例将待写入字段直接返回，便于核对，不连接数据库。示例令牌只用于测试。401、422 与错误正文是该业务控制器的选择，不属于注解组件的统一响应格式。

以下文件放在独立示例项目中，假定已安装实现本 RFC 的 `easyswoole/http-annotation` 5.x，并通过 Composer 将 `App\` 映射到 `app/`。[请求来源](sources.md#defaults)、[前置处理](controller.md#hooks)、[响应文档](document.md#description)的同名示例互相独立，无需一起加载。

文件为 `app/HttpController/Router.php`。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get('/orders/{id:\d+}', '/order/detail');
        $routes->post('/orders/{id:\d+}', '/order/update');
    }
}
```

两个路由共用路径模板。`id` 来自路径。`\d+` 允许 `0`，业务要求正整数由 `Min(1)` 处理，以便区分路由未命中和字段校验失败。

<a id="dto"></a>
## 订单更新 DTO

文件为 `app/Dto/OrderChange.php`。

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\InArray;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\Optional;

final class OrderChange extends AbstractDto
{
    #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
    public int $orderId;

    #[Param(treatAsNull: [''])]
    public ?string $remark = null;

    #[Param(
        treatAsMissing: [null],
        validate: [new Optional(), new InArray([0, 1], strict: true)],
    )]
    public ?int $status = null;
}
```

`orderId` 只定位订单。`remark` 缺键时不更新，显式 `null` 或空串表示清空。`status` 的原始 `null` 表示不更新，整数 `0` 或字符串 `"0"` 表示关闭。两个字段都继承 action 的 JSON 来源。

<a id="orders"></a>
## 订单控制器

文件为 `app/HttpController/Order.php`。

```php
<?php
namespace App\HttpController;

use App\Dto\OrderChange;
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
    public function update(OrderChange $request): void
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
```

`checkSession` 只负责放行或中断，不提前绑定订单参数。未登录时由它写入 401。示例将 `ParamValidateFail` 映射为 422，这是本控制器的业务选择。即使将来增加 `DI` 或 `CONTEXT` 参数，绑定失败仍进入同一分支。来源读取本身抛出的异常按原类型传播。

<a id="server"></a>
## Swoole 服务入口

文件为 `server.php`。

示例使用全局路由模式，只公开已匹配的路径。已有 HTTP 服务入口的项目可直接复用其 Dispatcher 和响应提交逻辑，省略本文件。

```php
<?php
use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;

require __DIR__ . '/vendor/autoload.php';

$dispatcher = new Dispatcher(new DispatcherConfig(
    namespacePrefix: 'App\\HttpController',
    globalMode: true,
    controllerDir: __DIR__ . '/app/HttpController',
));

$server = new Swoole\Http\Server('127.0.0.1', 9501);
$server->on('request', static function (
    Swoole\Http\Request $incoming,
    Swoole\Http\Response $outgoing,
) use ($dispatcher): void {
    try {
        $request = new Request($incoming);
        $response = new Response($outgoing);
        $dispatcher->dispatch($request, $response);
        if (!$response->__response()) {
            error_log('Response submission failed');
        }
    } catch (Throwable $error) {
        error_log((string) $error);
    }
});
$server->start();
```

每个请求独立创建 Request、Response 和控制器，复用 Dispatcher。示例在首次分发时初始化路由。只有 `dispatch()` 正常返回后才尝试一次提交。未处理异常在入口记录，不由注解层猜测响应能否重写，也不保证此时一定能发出 500。

<a id="requests"></a>
## 请求与预期结果

完成 5.x 实现后，在示例项目执行 `php server.php`，再在另一终端发起以下请求。

```sh
base=http://127.0.0.1:9501
session='X-Demo-Session: demo'
json='Content-Type: application/json'

curl -i -H "$session" "$base/orders/42?id=9"
curl -i -H "$session" "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"remark":"","status":"0","id":99}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"status":null}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"remark":null}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"isAdmin":true}' "$base/orders/42"
curl -i -H "$json" -d '{' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"status":2}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"status":false}' "$base/orders/42"
curl -i -H "$session" "$base/orders/0"
curl -i -H "$session" "$base/orders/abc"
curl -i -H "$session" "$base/order/detail?id=42"
curl -I "$base/orders/42"
curl -i -X DELETE "$base/orders/42"
```

下表按命令顺序列出结果。成功响应只列 `result` 或其子字段，空的 `changes` 序列化为 `[]`。HTTP 请求只能核对状态、响应头和正文。`hasProvided()`、失败规则、路径、调用和解析次数由[分层验收](scanning.md#integration)中的组件或分发测试另行断言。

| 场景 | 请求与输入 | 可观察结果 |
| --- | --- | --- |
| 同名键 | `GET /orders/42?id=9` | 200，`{"id":42,"queryId":9}`。只访问路径时 `queryId` 为 `null` |
| 显式清空与零值 | `POST /orders/42`，`{"remark":"","status":"0","id":99}` | 200，`{"id":42,"changes":{"remark":null,"status":0}}`。正文的 `id` 不参与定位或更新 |
| 提交状态 | 同一路径，`{"status":null}` 或 `{}` | 200，`changes=[]`。`hasProvided('status')` 为 `false` |
| 显式 null | 同一路径，`{"remark":null}` | 200，`changes={"remark":null}`。`hasProvided('remark')` 为 `true` |
| 声明外字段 | 同一路径，`{"isAdmin":true}` | 200，`changes=[]`，无额外写入字段 |
| 前置拒绝 | `POST /orders/42`，不带会话头，正文为 `{` | 401，`msg` 为 `login required`。不解析 JSON，不构造 DTO |
| 正文解析失败 | 同一非法正文，带有效会话头 | 422，`msg` 为 `invalid input`。不调用 `update` |
| 枚举或类型失败 | `POST /orders/42`，分别传 `{"status":2}`、`{"status":false}` | 均为 422，定位到 `JSON.status`。前者失败规则是 `InArray`，后者在转换时失败，规则名为 `null`。响应仍只显示 `invalid input` |
| 参数规则失败 | `GET /orders/0` | 路由命中，`ROUTE.id` 的 `Min(1)` 失败，返回 422 |
| 路由未命中 | `GET /orders/abc` 或 `GET /order/detail?id=42` | 全局路由模式返回 404，不创建控制器 |
| HEAD 回退 | `HEAD /orders/42` | 匹配 GET 路由，实际方法仍为 HEAD。注解拒绝，示例处理器设置 405，无正文，收尾一次 |
| 路由层拒绝 | `DELETE /orders/42` | HTTP 默认返回 405，`Allow` 包含 GET、POST，不调用控制器 |

显式清空备注并将状态设为零时，完整响应如下。

```json
{"code":200,"result":{"id":42,"changes":{"remark":null,"status":0}},"msg":null}
```

验收时另记录调用次数。正常更新只构造一个 `OrderChange`，同一层字段只转换一次。前置拒绝和正文失败都不进入 `update`，已进入 `__hook` 的请求均收尾一次。两次请求之间只共享类定义及路由配置。

<a id="auth"></a>
## 登录与部分豁免

在[路由](#router)的 `Router::initialize` 中追加以下路由。后两节共用[Swoole 服务入口](#server)的服务入口和[请求与预期结果](#requests)的 `base`、`json`。示例只在本地使用固定账号、会话和租户。按类名拆分文件，控制器放入 `App\HttpController`，DTO 放入 `App\Dto`，业务类放入 `App\Service`，按短名导入。

```php
$routes->post('/admin/login', '/demoAdmin/login');
$routes->get('/admin/info', '/demoAdmin/info');
$routes->post('/admin/update', '/demoAdmin/update');
$routes->post('/merchant/config', '/merchant/save');
```

复用[前置方法示例](controller.md#hooks)的 `HasTenant`、`TenantRequest`、`AdminBase`，[接口豁免](controller.md#exemptions)的 `Auth` 和[插入与更新](dto.md#write)的 `UpdateProfileRequest`。`DemoAdmin` 声明自己的文档分组并补齐业务方法，保留继承的三个 action、前置顺序和豁免列表。

```php
final class AdminUser
{
    public function __construct(public int $adminId) {}
}

#[ApiGroup('后台管理')]
class DemoAdmin extends Auth
{
    protected function selectTenant(int $id): bool
    {
        return $id === 7;
    }

    protected function loginForTenant(int $tenantId, string $account, string $password): void
    {
        if ($account !== 'demo' || $password !== str_repeat('p', 32)) {
            $this->writeJson(401);
            return;
        }
        $this->writeJson(200, ['tenantId' => $tenantId, 'session' => str_repeat('s', 32)]);
    }

    protected function findActiveAdmin(int $tenantId, string $session): ?AdminUser
    {
        return match ($session) {
            str_repeat('s', 32) => new AdminUser(8),
            str_repeat('r', 32) => new AdminUser(9),
            default => null,
        };
    }

    protected function canAccess(AdminUser $user, string $class, string $action): bool
    {
        return $user->adminId === 8;
    }

    protected function allowAction(?string $action, ?AdminUser $user): bool { return true; }
    protected function recordAccess(?string $action, ?int $tenantId, ?int $adminId): void {}

    protected function onException(Throwable $error): void
    {
        if ($error instanceof ParamValidateFail) {
            $this->writeJson(422, null, $error->getFieldPath());
            return;
        }
        throw $error;
    }
}
```

```sh
tenant='x-tenant-id: 7'
admin='admin_session=ssssssssssssssssssssssssssssssss'
reader='admin_session=rrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrr'
curl -i -H "$tenant" -d 'account=demo&password=pppppppppppppppppppppppppppppppp' "$base/admin/login"
curl -i -H "$tenant" -b "$reader" "$base/admin/info"
curl -i -H "$tenant" -b "$reader" -H "$json" -d '{' "$base/admin/update"
curl -i -H "$tenant" -b "$admin" -H "$json" -d '{"id":8}' "$base/admin/update"
```

| 请求 | 注解前置方法及结果 |
| --- | --- |
| 登录，无会话 | 只执行 `checkTenant`。200，租户 7，返回 32 个 `s` 组成的演示会话 |
| 只读管理员查询资料 | 依次执行租户、登录检查，豁免权限检查。200，`{"tenantId":7,"adminId":9}` |
| 只读管理员更新，正文损坏 | 权限检查拒绝，403。未解析 JSON，未调用原生 `onRequest` |
| 管理员更新 | 三项检查依次通过，原生 `onRequest` 放行后绑定 DTO，200，`{"id":8}` |

<a id="service"></a>
## 商户配置与服务复用

复用[DTO 构造](dto.md#construction)的 `MerchantConfig` 和 `ChannelConfig`。控制器通过 `#[Di]` 取得 Service，并从父类 `checkTenant` 保存的 `$tenantRequest` 读取租户编号。两者都不进入配置 DTO。启动示例服务前，在 `server.php` 加载 Composer 后注册 `\EasySwoole\Component\Di::getInstance()->set('merchantService', new \App\Service\MerchantService());`。示例的 `save` 返回待写入的整份配置以便核对，不连接数据库。局部更新另按[嵌套对象局部更新](dto.md#partial)处理。

```php
#[ApiGroup('商户管理')]
final class Merchant extends DemoAdmin
{
    #[Di('merchantService')]
    protected MerchantService $merchantService;

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function save(MerchantConfig $input): void
    {
        $result = $this->merchantService->save($this->tenantRequest->tenantId, $input);
        $this->writeJson(200, $result);
    }
}

final class MerchantService
{
    public function save(int $tenantId, MerchantConfig $config): array
    {
        if ($tenantId !== 7 || $config->merchantId !== 42) {
            throw new DomainException('商户不属于当前租户');
        }
        return $config->toArray(only: ['merchantId', 'remark', 'primary', 'backups', 'roleIds']);
    }
}
```

```sh
curl -i -H "$tenant" -b "$admin" -H "$json" -d '{"merchant_id":"42","tenantId":99,"remark":"  A  ","primary":{"enabled":"false"},"backups":[{"weight":"0.25"}]}' "$base/merchant/config"
curl -i -H "$tenant" -b "$admin" -H "$json" -d '{"merchant_id":42,"backups":[{"weight":-1}]}' "$base/merchant/config"
```

按[执行顺序](controller.md#dispatch)先注入 `merchantService`，再执行前置检查。`checkTenant` 验证请求头中的租户编号 `7` 并保存请求 DTO。第一条请求中正文的 `tenantId: 99` 被忽略，Service 收到租户编号 `7`。`$input->toArray()` 和 `$input->toArray(AbstractDto::FILTER_PROVIDED)` 均不含 `tenantId` 或服务实例。该请求返回 200，`result` 如下（属性 `weight` 的浮点默认值 `1.0` 在 HTTP 默认 JSON 编码中写为 `1`）。第二条请求中备用通道的 `enabled` 默认 `true`，命中 `WhenFieldIn`，`Min` 失败，返回 422，`msg` 为 `backups[0].weight`，不调用 `MerchantService::save`。

```json
{"merchantId":42,"remark":"A","primary":{"enabled":false,"weight":1},"backups":[{"enabled":true,"weight":0.25}],"roleIds":[1,2]}
```

从数据库恢复可信数据时可调用同一方法。下面用一行数据模拟读取，业务负责列名映射及 JSON 解码。所有入口共用的租户与商户关系检查留在 Service。

```php
$row = ['merchant_id' => '42', 'remark' => 'A', 'primary' => '{"enabled":false}',
        'backups' => '[{"weight":0.25}]'];
$config = new MerchantConfig([
    'merchantId' => $row['merchant_id'],
    'remark' => $row['remark'],
    'primary' => json_decode($row['primary'], true, flags: JSON_THROW_ON_ERROR),
    'backups' => json_decode($row['backups'], true, flags: JSON_THROW_ON_ERROR),
]);
$result = (new MerchantService())->save(7, $config);
```

这里的映射值与第一条请求相同，`roleIds` 均未提交。把数据库备注改为 `'  A  '` 时会保留两侧空格。直接构造不执行 `trim` 或验证规则。

### 队列消费与逐行导入

同一 Service 也可接收由业务数组校验生成的 DTO。下面是独立调用示例，假设消息已解码为按 PHP 属性名组织的数组，租户编号由消费端提供。导入任务只覆盖 `rule.Min` 的提示，其他失败使用原有文案。

```php
use App\Dto\MerchantConfig;
use App\Service\MerchantService;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;

$service = new MerchantService();
$rows = [
    ['merchantId' => '42', 'remark' => '  A  ', 'primary' => ['enabled' => 'false'],
     'backups' => [['weight' => '0.25']]],
    ['merchantId' => 42, 'backups' => [['weight' => -1]]],
];
$messages = ['rule.Min' => '{field} must be at least {min}'];
$results = $errors = [];
foreach ($rows as $index => $data) {
    try {
        $config = MerchantConfig::validate($data, messages: $messages);
    } catch (ParamValidateFail $e) {
        $errors[$index] = [$e->getFieldPath(), $e->getMessageKey(), $e->getMessage()];
        continue;
    }
    $results[$index] = $service->save(7, $config);
}
```

`$results[0]` 与第一条 HTTP 请求的配置导出结果一致，`remark` 为 `'A'`。`$errors[1]` 为 `['backups[0].weight', 'rule.Min', 'backups[0].weight must be at least 0']`。第二行不调用 Service。业务保存失败与输入校验失败各自处理。

### 整批校验后再保存

如果任一行有误就要阻止整批写入，沿用上例的 `$rows`、`$messages` 和 `$service`，将逐行校验循环替换为以下代码。导入任务用一个列表字段声明每批允许 1 至 100 条商户配置。

```php
class MerchantBatch extends AbstractDto
{
    /** @var MerchantConfig[] */
    #[Param(validate: [new MinLength(1), new MaxLength(100)])]
    #[ListItems(MerchantConfig::class)]
    public array $items;
}

$batch = MerchantBatch::validate(['items' => $rows], messages: $messages);
foreach ($batch->items as $config) {
    $service->save(7, $config);
}
```

第二行的权重 `-1` 使 `validate()` 抛出 `ParamValidateFail`，路径为 `items[1].backups[0].weight`，规则为 `rule.Min`。此时第一行也未保存。改为 `0.5` 后，两行都通过才进入保存循环。空批次和 101 条配置分别在 `items` 上触发 `MinLength` 和 `MaxLength`。保存过程需要回滚时，由业务层管理事务。

### 直接提供 Context 字段和 DI 服务

下面的调用独立于控制器。即使原 HTTP 声明使用 Context 和 DI，业务数组也只查属性名。服务和租户由调用方提供。

```php
final class MerchantTask extends AbstractDto
{
    #[Param(from: ParamFrom::CONTEXT, key: 'tenant', validate: [new Min(1)])]
    public int $tenantId;

    #[Param(from: ParamFrom::DI, key: 'merchantService')]
    public MerchantService $service;
}

$service = new MerchantService();
$task = MerchantTask::validate(['tenantId' => '7', 'service' => $service]);
$task->tenantId;              // 7
$task->service === $service;  // true
```
