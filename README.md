# EasySwoole HTTP Annotation 5.x

用 PHP 原生注解声明 HTTP 接口。组件按方法签名读取参数、转换类型并校验，还能用同一份声明生成可在线调试的接口文档。

**运行环境**　PHP 8.2+、Swoole 6.2+、Composer。注解组件 5.x 依赖 EasySwoole HTTP 4.x。

第一次使用请从[第 1 章安装](docs/guide/install.md)开始，完成第 2 章就能在浏览器里查询订单。EasySwoole 4.x 主框架尚未正式集成注解组件 5.x，已有项目请先查看[版本要求与接入方式](docs/guide/install.md#existing)。

<a id="guide"></a>
## 入门教程

七章共用一个订单项目，不需要数据库。按顺序操作，每章结束时都可以检查结果。

| 章节 | 要做的事 | 如何确认成功 |
| --- | --- | --- |
| [第 1 章　安装与项目初始化](docs/guide/install.md) | 创建项目，用 Composer 安装依赖 | 依赖检查全部通过 |
| [第 2 章　第一个 GET 接口](docs/guide/controller.md) | 创建控制器，启动 HTTP 服务 | 请求 `/order/detail?id=42` 返回 `"id":42` |
| [第 3 章　参数校验与错误响应](docs/guide/validation.md) | 声明必填和最小值，处理异常 | 传入 `id=0` 返回 422，指出错误字段 |
| [第 4 章　用 DTO 接收 JSON 和路由参数](docs/guide/dto.md) | 预览订单修改，区分漏传、清空和 `0` | `changes` 只包含本次要修改的字段 |
| [第 5 章　登录检查与接口豁免](docs/guide/auth.md) | 用 `OnRequest` 保护修改接口 | 未登录仍可查询，修改返回 401 |
| [第 6 章　生成文档与在线调试](docs/guide/document.md) | 生成 HTML，添加成功和失败报文 | 在浏览器里直接调用两个接口 |
| [第 7 章　多语言与校验异常](docs/guide/messages.md) | 按请求切换错误提示，单独配置文档语言 | 同一错误的 `msg` 中英文可切换，`field` 和 `reason` 不变 |

## 使用手册

- **请求参数**　[参数来源和校验](docs/guide/validation.md) · [日期格式与时间范围](docs/guide/validation.md#dates) · [嵌套对象](docs/rfc/binding.md#objects) · [列表](docs/rfc/binding.md#lists) · [批量 ID 去重](docs/rfc/binding.md#distinct) · [文件上传](docs/rfc/sources.md#mixed) · [验证规则表](docs/rfc/validation.md#rules) · [自定义校验与列表判空](docs/rfc/validation.md#extensions)
- **业务开发**　[复用 DTO](docs/guide/reference.md#restore) · [预处理](docs/guide/reference.md#handler) · [鉴权继承](docs/rfc/controller.md#inheritance) · [常驻进程](docs/guide/reference.md#worker)
- **接口文档**　[项目、分组与接口说明](docs/guide/reference.md#description) · [必填判断与空正文](docs/rfc/document.md#request) · [响应字段类型、说明与示例](docs/guide/document.md#response-fields) · [响应结构](docs/rfc/document.md#response) · [在线调试](docs/guide/reference.md#debug)
- **遇到问题**　[安装与启动](docs/guide/faq.md) · [HTTP 错误码](docs/guide/faq.md#api) · [文档与调试](docs/guide/faq.md#docs)

## 一个字段还是整个 DTO

`#[Api]` 和 `#[OnRequest]` 的每个形参都要写 `#[Param]`。普通字段默认使用形参名。**DTO 形参省略 `key` 时直接读顶层字段，指定 `key` 才读取对应的嵌套对象。**

假设 `OrderDto` 声明了 `#[Param] public string $title;`，接口默认读取 JSON。

| 形参 | 客户端提交 |
| --- | --- |
| `#[Param] string $title` | `{"title":"新订单"}` |
| `#[Param] OrderDto $order` | `{"title":"新订单"}` |
| `#[Param(key: 'order')] OrderDto $order` | `{"order":{"title":"新订单"}}` |

可以把查询参数和根 DTO 放在同一个方法里。例如 `POST /order/update?id=7` 携带 `{"title":"新订单"}`。

```php
#[Api(HttpMethod::POST, ParamFrom::JSON)]
public function update(
    #[Param(from: ParamFrom::GET)] int $id,
    #[Param] OrderDto $order,
): void {
    $this->writeJson(200, ['id' => $id, 'title' => $order->title]);
}
```

同一个方法可以接收多个根 DTO。给根 DTO 写 `from` 可指定这组字段的默认来源。属性自己的 `from` 优先。DTO **属性**始终对应一个字段，例如 `#[Param] public AddressDto $address;` 读取 `address` 内部的数据。详见[混合形参示例](docs/rfc/controller.md#signature)。

**升级已有 5.x 代码时**，给原先无注解的根 DTO 形参补 `#[Param]`。原先用 `#[Param] OrderDto $order` 接收嵌套对象的地方要补 `key: 'order'`，否则读取层级会改变。重新生成 HTML 后再调试。

## 读取表单和请求头

**表单。** `#[Param(from: ParamFrom::POST)]` 只读取 HTTP 组件已经解析的表单字段。即使请求方法是 POST，发送 `{"id":42}` 这样的 JSON 正文也应使用 `ParamFrom::JSON`。表单字段没取到时，先检查 `$this->request()->getParsedBody()` 中是否有这个键。详见[来源选择与读取顺序](docs/rfc/sources.md#priority)。

**请求头。** `#[Param(from: ParamFrom::HEADER, key: 'X-Tag')]` 按 PHP 类型读取同名请求头。收到两行 `X-Tag: red` 和 `X-Tag: blue` 时，`?string $tag = null` 得到 `'red'`，`?array $tags = null` 得到 `['red', 'blue']`。没传时两种声明都使用默认值 `null`。一行 `X-Tag: red,blue` 只算一个值。

数组字段的 `preHandler` 一次接收全部值。需要整数列表时，加上 `#[ListItems(ParamType::INT)]` 即可逐项转换。详见[多值请求头、逐项校验与 curl 示例](docs/guide/reference.md#headers)。

## 校验消息与文档语言

校验失败消息和文档规则说明默认使用英文。用[第 4 章的订单 DTO](docs/guide/dto.md) 捕获一次异常，就能得到两种语言的提示。

```php
use App\Dto\OrderChange;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\ChineseMap;

try {
    $change = OrderChange::validate(['orderId' => 0]);
} catch (ParamValidateFail $e) {
    echo $e->formatMessage(), PHP_EOL;           // orderId must be at least 1
    echo $e->formatMessage(ChineseMap::MESSAGES); // orderId 不能小于 1
}
```

在 HTTP 接口中，可以[按请求选择语言](docs/guide/messages.md#http)，用 [`fieldPath` 和 `messageKey`](docs/guide/messages.md#exception) 定位错误。项目只需[覆盖想修改的提示](docs/guide/messages.md#templates)。

跨字段规则用 PHP 名声明，例如 `new GreaterThanField('minPrice')`。若 `$minPrice` 映射到 `min_price`，HTTP 校验失败时 `$e->ruleParams['field']` 为 `min_price`，业务数组调用 `SomeDto::validate()` 时仍为 `minPrice`。详见[跨字段错误提示](docs/guide/messages.md#references)。

生成文档时，用 `$config->setRuleDescriptions(ChineseMap::RULES)` [单独设置规则说明](docs/guide/messages.md#rules)。这个设置不影响接口返回的消息。

在[自定义验证器](docs/rfc/validation.md#custom-rules)中，若错误消息和文档说明都用 `{status}` 表示订单状态码，可声明 `public readonly int $status`，在构造器中用 `$this->status = $status->value;` 保存传入的[订单状态枚举](docs/rfc/binding.md#conversion)的底层值。传入 `OrderStatus::Paid` 时，两处都显示 `1`。若直接保存枚举对象，文档会显示 `OrderStatus::Paid`，但异常的 `ruleParams` 会省略 `status`，错误消息中的 `{status}` 会原样保留。

## 组件开发

[设计与执行流程](design.md) · [RFC 与验收场景](RFC.md#index) · [完整业务示例](docs/rfc/examples.md)

### 本地验证

<details>
<summary>运行组件测试（仅供组件开发者）</summary>

在本仓库根目录执行以下命令。

```bash
composer install
vendor/bin/phpunit
```

可对照[控制器](tests/Integration/HttpController/Order.php)、[请求 DTO](tests/Integration/Dto/OrderChange.php)、[路由](tests/Integration/HttpController/Router.php)和[分发测试](tests/Integration/DispatcherTest.php)阅读完整调用过程。

使用 Node.js 20+ 运行 `node --test tests/Document/request.test.js` 检查请求构造。安装桌面 Chrome 后执行 `node --test tests/Document/*.test.js` 可一并验证生成页面。可通过环境变量 `CHROME_BIN` 指定浏览器路径。

</details>
