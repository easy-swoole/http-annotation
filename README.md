# EasySwoole HTTP Annotation 5.x

给订单接口传 `?id=42`，希望 PHP 收到整数 `42`。如果传的是 `?id=abc`，希望在执行查询前就告诉调用方哪个字段错了。同一份参数定义还能用来生成可在线调试的接口文档。

EasySwoole HTTP Annotation 为 HTTP 控制器提供参数读取、类型转换、校验和文档生成。5.x 使用 PHP 原生注解（Attribute）。下面是第一个接口的核心代码，完整文件见[第 2 节](#controller)。

```php
#[Api(description: '查询订单')]
public function detail(
    #[Param(key: 'id', validate: [new Required(), new Min(1)])] int $orderId,
): void {
    $this->writeJson(200, ['id' => $orderId]);
}
```

下面从空目录开始，先跑通这个接口，再加上 JSON 更新、登录检查和文档页面。只需要本机的 PHP、Swoole 和 Composer，示例不连接数据库，也不会修改真实订单。

[安装](#install) · [启动和验证](#start) · [参数和校验](#params) · [JSON 与 DTO](#dto) · [登录检查](#auth) · [生成文档](#docs) · [常见问题](#faq) · [更多用法](#more)

<a id="install"></a>
## 1. 选择安装方式

**第一次使用，建议新建一个独立项目。** 本文使用 `easyswoole/http-annotation` 的 `5.x-dev` 开发分支，搭配 `easyswoole/http` 4.x。安装注解组件时 Composer 会一并安装 HTTP 组件。

> 已有 EasySwoole 项目？先在项目根目录执行 `composer show easyswoole/http-annotation` 和 `composer show easyswoole/http`。官网的[注解控制器入门](https://www.easyswoole.com/Http/AnnotationController/index.md)使用 4.2.5，参数声明与本篇不同。如果项目依赖仍要求 4.x，先用独立目录体验 5.x，避免直接替换现有依赖。

<details>
<summary>已有项目如何接入 5.x？</summary>

在已有项目的 `composer.json` 所在目录执行以下命令。第一条可以查出哪些依赖限制了版本。

```bash
composer why-not easyswoole/http-annotation 5.x-dev
composer require "easyswoole/http-annotation:5.x-dev"
composer check-platform-reqs
```

如果出现版本冲突，先确认框架、HTTP 组件和 PHP 扩展是否兼容。已使用 HTTP 4.x 分发请求且能自动加载 `App\` 的项目，可直接参考下面的[控制器](#controller)。沿用项目自己的启动入口、路由和异常处理，已有 `Router.php` 时把新路由加到原有方法里。

使用 EasySwoole 主框架的项目可参阅[启动 HTTP 服务](https://www.easyswoole.com/Http/Basics/start.md)和[认识控制器](https://www.easyswoole.com/Http/Controller/index.md)。下文的独立项目运行 `php server.php`，没有 `easyswoole.php`。

</details>

### 检查命令行环境

在终端执行以下命令。示例命令使用 macOS 或 Linux 的 shell。

```bash
php -v
php --ri swoole
composer --version
```

需要 **PHP CLI 8.2 或更高版本、Swoole 6.2.0 或更高版本、Composer**。如果提示找不到命令，先安装对应工具。可参考 [Composer 安装说明](https://getcomposer.org/download/)、[命令行环境要求](https://www.easyswoole.com/QuickStart/environment.md)和[安装 Swoole](https://www.easyswoole.com/QuickStart/installSw.md)，版本要求以本仓库的 [composer.json](composer.json) 为准。

如果 `php --ri swoole` 能显示版本号，就说明当前命令行 PHP 已加载 Swoole。还需启用 `dom`、`json`、`libxml`、`mbstring`、`SimpleXML` 和 `tokenizer` 扩展，下一步 Composer 会检查这些依赖。

### 创建项目

```bash
mkdir order-demo
cd order-demo
mkdir -p App/HttpController App/Dto public
```

新建 `composer.json`，填写以下内容。`App\\` 这一行告诉 Composer 去 `App/` 目录查找你写的类。

```json
{
    "require": {
        "easyswoole/http-annotation": "5.x-dev"
    },
    "autoload": {
        "psr-4": {
            "App\\": "App/"
        }
    }
}
```

安装依赖并检查 PHP 扩展。

```bash
composer install
composer check-platform-reqs
```

安装成功后会生成 `vendor/autoload.php` 和 `composer.lock`。保留锁文件，以后执行 `composer install` 可以安装相同的版本。下文所有文件路径都从 `order-demo/` 算起。

<a id="start"></a>
## 2. 跑通第一个 GET 接口

这一步只写两个文件。控制器处理具体业务，服务入口负责监听端口并把请求交给控制器。

```text
order-demo/
├── App/
│   ├── HttpController/
│   │   └── Order.php
│   └── Dto/
├── public/
├── vendor/
├── composer.json
├── composer.lock
└── server.php
```

<a id="controller"></a>
### 写订单控制器

新建 `App/HttpController/Order.php`，复制完整内容。

```php
<?php
namespace App\HttpController;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup, Param, ParamDoc};
use EasySwoole\HttpAnnotation\Exception\{ParamValidateFail, RequestMethodNotAllow};
use EasySwoole\HttpAnnotation\Validator\{Min, Required};

#[ApiGroup('订单', description: '查询订单，修改备注和通知设置。')]
final class Order extends AnnotationController
{
    #[Api(description: '查询订单')]
    public function detail(
        #[Param(key: 'id', validate: [new Required(), new Min(1)])]
        #[ParamDoc('订单编号', examples: 42)]
        int $orderId,
    ): void {
        $this->writeJson(200, ['id' => $orderId]);
    }

    protected function onException(\Throwable $error): void
    {
        if ($error instanceof ParamValidateFail) {
            $this->writeJson(422, [
                'field' => $error->getFieldPath(),
                'reason' => $error->getMessageKey(),
            ], '参数错误');
            return;
        }
        if ($error instanceof RequestMethodNotAllow) {
            $this->writeJson(405, null, '请求方法不允许');
            return;
        }
        throw $error;
    }
}
```

`detail()` 是一个 **Action**，也就是处理某个接口的公开方法。`#[Api]` 让它可以被调用，默认接受 GET 请求。`#[ApiGroup]` 让控制器出现在文档的「订单」分组中，`#[ParamDoc]` 给读者提供字段说明和示例。

`onException()` 负责把异常转成调用方能读懂的响应。这里选择用 422 表示参数错误，项目可以自行约定状态码和 JSON 结构。

### 写服务入口

新建 `server.php`，放在 `composer.json` 旁边。

```php
<?php
use EasySwoole\Http\{Dispatcher, DispatcherConfig, Request, Response};
use Swoole\Http\Server;

require __DIR__ . '/vendor/autoload.php';

$dispatcher = new Dispatcher(new DispatcherConfig(
    namespacePrefix: 'App\HttpController',
    controllerDir: __DIR__ . '/App/HttpController',
));

$server = new Server('127.0.0.1', 9501);
$server->set([
    'worker_num' => 1,
    'document_root' => __DIR__ . '/public',
    'enable_static_handler' => true,
]);

$server->on('request', static function ($incoming, $outgoing) use ($dispatcher): void {
    $response = new Response($outgoing);
    try {
        $dispatcher->dispatch(new Request($incoming), $response);
    } catch (Throwable $error) {
        error_log((string) $error);
        $response = new Response($outgoing);
        $response->withStatus(500)->write('Internal Server Error');
    }
    $response->__response();
});

$server->start();
```

`Dispatcher` 按 URL 查找控制器和方法。例如 `/order/detail` 中的 `order` 对应 `Order.php`，`detail` 对应 `detail()`。这里开启了本地静态文件服务，稍后会用它打开 `public/api.html`。只把准备公开的文件放进 `public/`。

### 启动并发送请求

**终端一**在项目根目录运行服务，保持窗口打开。

```bash
php server.php
```

**终端二**执行下面的命令。`-i` 会把 HTTP 状态码和响应头一起打印出来。也可以在浏览器打开 [订单查询](http://127.0.0.1:9501/order/detail?id=42)。

```bash
curl -i 'http://127.0.0.1:9501/order/detail?id=42'
```

看到 `HTTP/1.1 200 OK` 和以下正文，就跑通了第一个接口。

```json
{"code":200,"result":{"id":42},"msg":null}
```

仔细看，响应中的 `42` 没有引号。URL 中的文本已经按 `int $orderId` 转成了整数。`code`、`result` 和 `msg` 来自 HTTP 组件的 `writeJson()`，也可以用 `$this->response()` 自己设置响应头和正文。

> **后面每次改完 PHP 代码**，在终端一按 `Ctrl+C` 停止服务，再运行 `php server.php`。常驻进程会复用已经加载的类和注解。示例没有首页，访问 `/` 返回 404 是正常的。

<a id="params"></a>
## 3. 看懂参数来源和校验错误

把上面 URL 中的 `id` 改成 `0` 再请求一次。

```bash
curl -i 'http://127.0.0.1:9501/order/detail?id=0'
```

这次会返回 422，`detail()` 里的业务代码不会执行。

```json
{"code":422,"result":{"field":"id","reason":"rule.Min"},"msg":"参数错误"}
```

对照 `#[Param(key: 'id', validate: [new Required(), new Min(1)])] int $orderId` 看下面几种输入。

| 请求 | 结果 | 原因 |
| --- | --- | --- |
| `GET /order/detail?id=42` | 200 | 从查询串读取 `id`，转成整数，通过最小值检查 |
| `GET /order/detail?orderId=42` | 422，`rule.Required` | 声明了外部键 `id`，不会回退到 PHP 变量名 |
| `GET /order/detail?id=abc` | 422，`type.int` | 无法转成整数，还没执行 `Min` |
| `GET /order/detail?id=0` | 422，`rule.Min` | 整数转换成功，但小于 1 |
| `POST /order/detail?id=42` | 405 | 当前方法只接受 GET |

### 换一种传参方式

`Api::allowMethod` 限制 HTTP 请求方法，`Api::paramFrom` 指定当前方法默认从哪里读参数，`Param::from` 可以单独覆盖某个参数的来源。GET 和 HEAD 接口未指定来源时默认读查询串。POST 等其他接口和带参数的 `#[OnRequest]` 需要明确来源。

| 客户端怎么传 | 来源 | 例子 |
| --- | --- | --- |
| URL 问号后面的查询串 | `ParamFrom::GET` | `?page=2` |
| 表单 | `ParamFrom::POST` | `curl -d 'name=Li'` |
| JSON 请求体 | `ParamFrom::JSON` | `{"name":"Li"}` |
| 路由中的一段路径 | `ParamFrom::ROUTE` | `/orders/42` 中的 `42` |
| 请求头或 Cookie | `ParamFrom::HEADER`、`ParamFrom::COOKIE` | `X-Token: demo` |
| 文件上传 | `ParamFrom::FILE` | `curl -F 'bill=@bill.csv'` |
| XML 或完整正文 | `ParamFrom::XML`、`ParamFrom::RAW_POST` | 渠道回调、验签 |

上表中的枚举位于 `EasySwoole\HttpAnnotation\Enum\ParamFrom`。`HEADER`、`ROUTE`、`FILE` 和 `RAW_POST` 需要写在具体字段的 `#[Param(from: ...)]` 上。

例如 `#[Param(from: [ParamFrom::GET, ParamFrom::POST])]` 先查查询串，缺键才查表单。空串也算已传，命中后即使转换或校验失败也不会改读表单。详细搭配见[参数来源与正文组合](docs/rfc/sources.md#priority)。

**可空、必填、跳过校验是三个不同的问题。**

| 写法 | 含义 |
| --- | --- |
| `?string $name = null` | 允许 `null`，省略时默认值为 `null`，仍按声明执行规则 |
| `new Required()` | 必须提交且值不能为 `null`，空串仍可能通过 |
| `new NotEmpty()` | 拒绝 `null`、空串和空数组，允许数字 `0` |
| `new Optional()` | 解析值为 `null` 时跳过当前规则组的校验，仍需满足 PHP 类型要求 |

规则类位于 `EasySwoole\HttpAnnotation\Validator`。可在[验证规则对照表](docs/rfc/validation.md#rules)查看每条规则的通过和失败样例。

<a id="dto"></a>
## 4. 用 POST 和 JSON 修改订单

订单编号放在路径里，备注和通知开关放在请求体里。我们先做一个预览接口，原样返回准备写入数据库的改动，方便判断哪些字段会被更新。

```http
POST /orders/42 HTTP/1.1
Content-Type: application/json

{"remark":"","notify":0}
```

### 把相关字段放进一个类

字段少时直接写在方法参数上最方便。这里需要把多个字段一起传给业务层，改用 DTO（数据传输对象）。新建 `App/Dto/OrderChange.php`。

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\{Param, ParamDoc};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\{InArray, Min, Optional};

final class OrderChange extends AbstractDto
{
    #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
    #[ParamDoc('订单编号', examples: 42)]
    public int $orderId;

    #[Param(treatAsNull: [''])]
    #[ParamDoc('订单备注，空串表示清空')]
    public ?string $remark = null;

    #[Param(treatAsMissing: [null], validate: [new Optional(), new InArray([0, 1])])]
    #[ParamDoc('发送通知，0 关闭，1 开启')]
    public ?int $notify = null;
}
```

只有标注 `#[Param]` 的属性参与绑定。`orderId` 单独指定了路径来源，其余两个属性沿用接口的默认来源。这里有意让它们对空值作不同处理。

- `remark` 用 `treatAsNull` 把空串转成 `null`，保留用户清空备注的意图。
- `notify` 用 `treatAsMissing` 把 `null` 当作没传，忽略本次修改。`0` 是有效值，不能丢掉。

### 注册路径

新建 `App/HttpController/Router.php`。HTTP 组件会加载这个路由类，把 `POST /orders/42` 分发给 `Order::update()`，并将路径中的数字保存为路由参数 `id`。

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
        $routes->post('/orders/{id:\d+}', '/order/update');
    }
}
```

### 在控制器接收 DTO

打开之前的 `App/HttpController/Order.php`，在文件顶部其他 `use` 旁边追加两行。

```php
use App\Dto\OrderChange;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom};
```

在 `Order` 类内部、`onException()` 前面加入以下方法，保留原有的 `detail()`。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON, description: '预览订单修改')]
public function update(OrderChange $input): void
{
    $changes = $input->toArray(OrderChange::FILTER_PROVIDED, only: ['remark', 'notify']);
    $this->writeJson(200, ['id' => $input->orderId, 'changes' => $changes]);
}
```

这里的 `$input` 代表整个请求，叫作**根 DTO**。它是方法唯一的参数，直接声明类型即可。若要在普通参数旁接收 `{"address": {...}}` 中的 `address`，给该参数标记 `#[Param] AddressDto $address`，它就只代表一个字段。见[根 DTO 与字段 DTO](docs/rfc/controller.md#signature)。

`FILTER_PROVIDED` 只导出这次实际提交的字段，`only` 再限定允许修改的属性名。这样订单编号只用于定位订单，不会混进更新数据。

### 验证哪些字段会被更新

重启服务，执行以下命令。`curl -d` 默认发送 POST 请求。

```bash
curl -i 'http://127.0.0.1:9501/orders/42' \
  -H 'Content-Type: application/json' \
  -d '{"remark":"","notify":0}'
```

```json
{"code":200,"result":{"id":42,"changes":{"remark":null,"notify":0}},"msg":null}
```

换掉 `-d` 后面的 JSON，再看 `result.changes`。

| 请求正文 | 结果 |
| --- | --- |
| `{"remark":"放前台"}` | `{"remark":"放前台"}`，通知设置不变 |
| `{"remark":null,"notify":null}` | `{"remark":null}`，只清空备注 |
| `{"notify":"0"}` | `{"notify":0}`，先转整数再校验 |
| `{}` | `[]`，没有要修改的字段，PHP 空数组编码成 `[]` |
| `{"notify":2}` | HTTP 422，`notify` 未通过 `rule.InArray` |

<details>
<summary>队列任务和数据库查询结果也能复用 DTO 吗？</summary>

可以。下面两种写法都使用 PHP 属性名 `orderId`。只有 HTTP 绑定会去路由里找 `id`。

```php
use App\Dto\OrderChange;

// 需要校验的数组，例如队列消息
$change = OrderChange::validate(['orderId' => '42', 'remark' => '', 'notify' => null]);
$changes = $change->toArray(OrderChange::FILTER_PROVIDED, only: ['remark', 'notify']);
// ['remark' => null]

// 已经可信的记录，恢复类型和嵌套对象，跳过请求预处理和验证规则
$order = new OrderChange(['orderId' => '42']);
echo $order->orderId; // 42
```

直接构造时仍需满足 PHP 类型。详见 [DTO 构造和导出](docs/rfc/dto.md#construction)。

</details>

<a id="auth"></a>
## 5. 只给修改接口加登录检查

假设查询可以公开访问，修改需要登录。把检查写在控制器的 `#[OnRequest]` 方法里，再单独放行查询接口。这样将来添加其他接口时，默认也会检查登录状态。

在 `Order.php` 顶部追加导入。

```php
use EasySwoole\HttpAnnotation\Attributes\OnRequest;
```

在 `Order` 类里加入这个方法。这里只用固定字符串演示流程，实际项目请换成自己的会话校验逻辑。

```php
#[OnRequest]
protected function checkSession(
    #[Param(from: ParamFrom::HEADER, key: 'X-Demo-Session')] ?string $token = null,
): bool {
    if ($token === 'demo') {
        return true;
    }

    $this->writeJson(401, null, '请先登录');
    return false;
}
```

把 `detail()` 上面原有的 `#[Api(...)]` **替换**为下面这一行。`update()` 保持不变。

```php
#[Api(ignoreOnRequest: ['checkSession'], description: '查询订单')]
```

重启服务。先不带凭据请求，再加上请求头。

```bash
curl -i 'http://127.0.0.1:9501/orders/42' \
  -H 'Content-Type: application/json' \
  -d '{"remark":"放前台"}'

curl -i 'http://127.0.0.1:9501/orders/42' \
  -H 'Content-Type: application/json' \
  -H 'X-Demo-Session: demo' \
  -d '{"remark":"放前台"}'
```

第一次返回 401，第二次返回 200。再访问 [GET 查询接口](http://127.0.0.1:9501/order/detail?id=42)，仍然可以直接查询。

为什么令 `$token` 默认为 `null`？这样缺少请求头时也能进入 `checkSession()`，由你返回 401。如果改用 `Required`，缺少请求头会在调用方法前触发参数异常，按本例的 `onException()` 返回 422。

多个 `#[OnRequest]` 都要写不同的 `order`，例如先执行 `#[OnRequest(order: 10)]`，再执行 `#[OnRequest(order: 20)]`。跳过当前接口豁免的方法后，依次执行其余检查、控制器原生 `onRequest()`、接口参数绑定和 Action。任一前置检查返回 `false` 就中止后续步骤，响应内容由检查方法负责写入。继承与重写见[多级鉴权示例](docs/rfc/controller.md#inheritance)。

<a id="docs"></a>
## 6. 生成接口文档，在浏览器发请求

在项目根目录新建 `make-docs.php`，与 `server.php` 放在一起。

```php
<?php
use App\HttpController\Order;
use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\Document\Document;

require __DIR__ . '/vendor/autoload.php';

$path = __DIR__ . '/App/HttpController';
AnnotationChecker::check($path);

$document = new Document($path);
$config = $document->getConfig();
$config->setProjectName('订单服务');
$config->setDescription('查询订单无需登录。预览修改时，请在 X-Demo-Session 请求头填写 demo。');
$config->setPathMap([
    Order::class => ['update' => '/orders/{id}'],
]);

file_put_contents(__DIR__ . '/public/api.html', $document->scan2Html());
```

保持服务运行，在项目根目录另开终端执行以下命令。

```bash
php make-docs.php
```

浏览器打开 [http://127.0.0.1:9501/api.html](http://127.0.0.1:9501/api.html)。每次修改注解后，重新运行生成命令并刷新页面。要让接口执行新代码，还需要重启服务。

`AnnotationChecker::check()` 会检查控制器声明，例如参数来源和前置方法顺序。发现问题时先按异常里指出的类名、方法或字段修正，再重新执行生成命令。

### 按页面试一次

1. 在项目首页阅读说明。展开左侧「订单」，点击 `detail`，查看路径下的接口说明和请求参数表。
2. 点击「立即尝试」，给查询参数 `id` 填 `42`，确认该字段已勾选，点击「发送请求」。下方应显示 HTTP 200 和订单编号。
3. 切到 `update`。这里会多出 `checkSession()` 声明的请求头。填写路由参数 `id` 为 `42`、请求头 `X-Demo-Session` 为 `demo`、JSON 字段 `remark` 为 `放前台`，勾选这三项后发送。
4. 确认结果里有 `"changes":{"remark":"放前台"}`。取消勾选请求头再发送，应该能复现 401。

**「立即尝试」会向目标地址发送真实请求。** 本教程只返回修改预览。接入自己的项目时，先检查地址和测试数据。

`Router.php` 负责让服务识别 `/orders/42`。`setPathMap()` 告诉文档该显示 `/orders/{id}`，调试时用输入的编号替换占位符。只配置文档不会注册路由。

### 给文档补上成功和失败报文

请求参数表由方法签名和 DTO 自动生成。想让前端同事直接看到返回内容，可以给同一个方法加多个 `#[ApiExample]`。在 `Order.php` 顶部追加导入。

```php
use EasySwoole\HttpAnnotation\Attributes\ApiExample;
use EasySwoole\HttpAnnotation\Bean\Example\{JsonResponseExample, RequestExample};
```

把下面两条注解放到 `detail()` 的 `#[Api(...)]` 与 `public function detail` 之间，保留原来的 `#[Api(...)]`。

```php
#[ApiExample(
    title: '查询成功',
    request: new RequestExample(query: ['id' => 42]),
    response: new JsonResponseExample(
        body: ['code' => 200, 'result' => ['id' => 42], 'msg' => null],
        statusCode: 200,
    ),
)]
#[ApiExample(
    title: '编号小于 1',
    request: new RequestExample(query: ['id' => 0]),
    response: new JsonResponseExample(
        body: ['code' => 422, 'result' => ['field' => 'id', 'reason' => 'rule.Min'], 'msg' => '参数错误'],
        statusCode: 422,
    ),
)]
```

再次执行 `php make-docs.php`，刷新后在 `detail` 的「报文示例」里展开查看。报文由开发者提供，生成时不会调用接口。若业务失败也返回 HTTP 200，建议在标题写明业务结果。需要逐字段解释响应时，使用 [ApiResponse 和 ResponseField](docs/rfc/document.md#response) 描述实际返回结构。

<details>
<summary>项目、分组、接口的长说明怎么写？</summary>

普通字符串按纯文本展示。长说明可通过 `use EasySwoole\HttpAnnotation\Bean\Description\Markdown;` 引入 `Markdown`，传入文件路径。下面的 `__DIR__` 分别指向生成脚本或控制器所在目录。

| 阅读位置 | 配置示例 |
| --- | --- |
| 项目首页 | `$config->setDescription(new Markdown(__DIR__ . '/docs/project.md'));` |
| 侧栏分组的第一项，也可从接口顶部进入 | `#[ApiGroup('订单', description: new Markdown(__DIR__ . '/orders.md'))]` |
| 接口路径下方 | `#[Api(description: new Markdown(__DIR__ . '/update.md'))]` |

侧栏可以搜索接口、路径和说明正文。链接可直接分享，例如 `#project`、`#group/订单` 和 `#api/订单/update`。长字段示例可悬停预览、点击查看和复制。

`$document->scan()` 返回可以直接 JSON 编码的文档对象，适合自己渲染页面。默认路径移除 `App\HttpController` 前缀，其他命名空间可通过 `new Document($path, controllerNameSpace: 'MyApp\HttpController')` 指定。

</details>

<details>
<summary>如何调试其他地址、请求头、重定向和下载？</summary>

| 任务 | 做法 |
| --- | --- |
| 指定服务地址 | 生成前调用 `$config->setHost('https://api.example.com/v1')`，或在弹窗里修改「项目地址」。只改一个接口时填写完整「请求地址」，点击「还原地址」可恢复拼接 |
| 填路径和查询串 | 路径保留 `{id}` 时勾选路由参数。若已手填 `/orders/42` 就取消勾选。地址已有 `?page=1` 时不要再填同名 GET 字段 |
| 调试多来源字段 | 按声明顺序查找第一个存在的键。要测试备用来源，请取消勾选靠前的同名字段，折叠分组会保留勾选状态 |
| 填对象和列表 | 同一来源选择整个对象或单独填写子字段。表单字段使用 `preHandler: 'json_decode'` 时，选「文本」粘贴 `{"name":"Li"}`。选「JSON」会展开为表单子字段。需要表达 `null`、`[]`、`{}` 时可用 JSON 请求体 |
| 传凭据 | 勾选已声明的请求头，或在「附加请求头」中每行写一条，如 `Authorization: Bearer demo`。避免重复填写。Cookie 由浏览器管理。切换协议、主机或端口后需重新检查凭据 |
| 查看跳转和 Cookie | 默认遇到重定向会提示。目标可信时可开启自动跟随查看最终响应。同源页面可查看当前可读的 Cookie。中间跳转和 `Set-Cookie` 请查看浏览器开发者工具的「网络」面板 |
| 查看大响应 | 可查看状态、耗时和浏览器允许读取的响应头。JSON 对象和数组可切换格式化与原文。超过 256 KiB 的文本先预览前 16 KiB，附件和二进制响应可下载，关闭弹窗或再次发送前请保存 |
| 中止请求 | 超时默认 30 秒，可调整为 1–300 秒。关闭弹窗或按 Esc 会中止浏览器请求，服务端可能已经执行了操作，重试前先确认结果 |

跨域调试需要服务端允许文档来源、凭据和使用的请求头。读取跨域文件名时还要通过 `Access-Control-Expose-Headers` 公开 `Content-Disposition`。详见[在线调试约定](docs/rfc/document.md#debug)。

</details>

<a id="faq"></a>
## 7. 遇到问题从哪里查

| 现象 | 先检查什么 |
| --- | --- |
| Composer 提示缺少 `ext-swoole` 或其他扩展 | 用 `php --ini` 查看命令行 PHP 加载的配置，`php -m` 查看扩展。修好后再执行 `composer install` 和 `composer check-platform-reqs` |
| 找不到 `vendor/autoload.php` 或 `App\...` 类 | 确认在项目根目录安装了依赖，检查路径、文件名大小写和命名空间。修改过 `composer.json` 的自动加载设置后执行 `composer dump-autoload` |
| `Address already in use` | 端口已占用。停止之前启动的示例服务，或修改 `server.php` 的端口，并同步替换请求和文档地址中的 `9501` |
| 连接不上服务 | 检查终端一是否还在运行。本例只监听本机，浏览器与 PHP 应在同一台机器上运行 |
| 404 找不到接口 | 先访问 `/order/detail?id=42`。检查类名、公开方法和 `#[Api]`。更新接口还要确认路由已注册且路径中的编号是数字 |
| 405 方法不允许 | 核对路由和 `allowMethod`。浏览器地址栏发的是 GET，试 POST 时用 `curl -d` 或「立即尝试」 |
| 401 或 422 | 401 先看登录头。422 先看 `result.field` 和 `result.reason`。`parse.json` 表示整个 JSON 正文解析失败，`field` 可以是 `null` |
| 500 或改了代码却没生效 | 看服务终端的异常输出，检查 `use` 导入和类名。执行 `php make-docs.php` 检查声明，重启常驻服务 |
| 文档打不开或没有接口 | 检查 `public/api.html` 是否已生成，访问 `/api.html`。控制器自身要有 `#[ApiGroup]` 且至少有一个生效的 `#[Api]`。同一次扫描的完整分组名必须唯一，`订单` 和 `订单.退款` 可以共存 |
| 命令行能调，浏览器却失败 | 用服务提供的 HTTP 地址打开文档，确认项目地址、路径和字段勾选。跨域时打开开发者工具查看请求与浏览器提示 |

<a id="more"></a>
## 8. 按实际需求继续阅读

| 我想做什么 | 参考 |
| --- | --- |
| 同时接收表单和上传文件，读取渠道回调原文 | [多来源、上传与回调](docs/rfc/sources.md#mixed) · [XML 属性、文本和空节点](docs/rfc/sources.md#xml) |
| 接收收货地址、商品列表、枚举状态 | [嵌套对象与自动创建](docs/rfc/binding.md#objects) · [ListItems](docs/rfc/binding.md#lists) · [类型转换和 BackedEnum](docs/rfc/binding.md#conversion) |
| 去掉首尾空格，解码请求头里的 JSON | [preHandler 写法](docs/rfc/binding.md#handler) · [字段处理顺序](docs/rfc/binding.md#order) |
| 做条件校验、跨字段比较和自定义提示 | [条件分支](docs/rfc/validation.md#branches) · [日期与时间差](docs/rfc/validation.md#dates) · [自定义规则](docs/rfc/validation.md#extensions) · [错误消息](docs/rfc/binding.md#errors) |
| 只更新传入的字段，过滤禁止修改的属性 | [toArray 过滤](docs/rfc/dto.md#export) · [混合更新](docs/rfc/dto.md#updates) · [继承与复用](docs/rfc/dto.md#inheritance) |
| 在子类里复用鉴权，保存当前登录用户 | [前置方法与豁免](docs/rfc/controller.md#exemptions) · [控制器属性共享](docs/rfc/controller.md#sharing) · [完整执行顺序](docs/rfc/controller.md#dispatch) |
| 自定义规则说明、响应字段和多种报文 | [规则说明模板](docs/rfc/document.md#templates) · [响应结构](docs/rfc/document.md#response) · [报文示例](docs/rfc/document.md#examples) |
| 阅读完整项目和实现原理 | [订单业务示例](docs/rfc/examples.md) · [设计与执行流程](design.md) · [RFC 索引](RFC.md#index) |

<details>
<summary>已有接口用请求头传 JSON，怎样解码并校验列表？</summary>

假设请求头是 `X-Filter: {"ids":["1","2"]}`。在 Action 的参数位置声明 `#[Param(from: ParamFrom::HEADER, key: 'X-Filter', preHandler: 'json_decode')] FilterDto $filter`。在 `FilterDto` 中用 `#[Param] #[ListItems(ParamType::INT)] public array $ids;` 定义字段，就能通过 `$filter->ids` 取到整数列表 `[1, 2]`。子字段直接从解码后的对象取值，无需再指定来源。`ListItems` 位于 `Attributes` 命名空间，`ParamType` 位于 `Enum` 命名空间。

请求头名称忽略大小写，解码后的对象键区分大小写。预处理器跳过缺键和显式 `null`，其余输入先执行一次处理器，再依次判断 `treatAsMissing` 和 `treatAsNull`，只匹配一次。处理器可以写函数名、可调用对象或 `[Helper::class, 'normalize']` 这样的公开方法引用。

`input.preHandler` 表示失败发生在预处理阶段。排查时可在 `onException()` 中记录 `getPrevious()`，避免向客户端暴露内部异常。如果需要访问数据库或远程服务，建议放到业务层。

</details>

### 上线前注意常驻进程

每个 Worker 会[缓存扫描结果](docs/rfc/scanning.md#cache)。自定义验证器、预处理器和回调持有的对象可能跨请求共享。请把当前用户、订单和临时错误放在当前请求范围内，使用有状态的对象时自行隔离数据。

处理 XML 时，同一个 Worker 的协程可能共享 libxml 错误状态。组件保留原有收集模式。解析前没有错误时会清理本次错误，已有错误时保留历史记录，此时最后一条错误可能改变，开启收集后还可能累积错误。业务若自行开启收集，请在同一段同步代码中读取错误，在 `finally` 中清理并恢复原模式，期间避免切换协程。

<details>
<summary>参与组件开发，如何运行仓库测试？</summary>

以下命令在本仓库根目录执行。运行示例项目无需安装测试工具。

```bash
composer install
vendor/bin/phpunit
```

可对照[控制器](tests/Integration/HttpController/Order.php)、[请求 DTO](tests/Integration/Dto/OrderChange.php)、[路由](tests/Integration/HttpController/Router.php)和[分发测试](tests/Integration/DispatcherTest.php)阅读完整调用过程。

使用 Node.js 20+ 运行 `node --test tests/Document/request.test.js` 检查请求构造。安装桌面 Chrome 后执行 `node --test tests/Document/*.test.js` 可一并验证生成页面。可通过环境变量 `CHROME_BIN` 指定浏览器路径。

</details>
