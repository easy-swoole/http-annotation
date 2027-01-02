# 第 6 章　生成文档与在线调试

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

把前五章的查询和修改接口生成为一份 HTML 文档。你可以在浏览器里查看参数、发送请求并检查返回结果。

## 6.1 编写文档生成脚本

在项目根目录新建 `make-docs.php`，与 `server.php` 放在一起。

```php
<?php
use App\HttpController\Order;
use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Language\ChineseMap;

require __DIR__ . '/vendor/autoload.php';

$path = __DIR__ . '/App/HttpController';
AnnotationChecker::check($path);

$document = new Document($path);
$config = $document->getConfig();
$config->setProjectName('订单服务');
$config->setRuleDescriptions(ChineseMap::RULES);
$config->setDescription('查询订单无需登录。预览修改时，请在 X-Demo-Session 请求头填写 demo。');
$config->setPathMap([
    Order::class => ['update' => '/orders/{id}'],
]);

file_put_contents(__DIR__ . '/public/api.html', $document->scan2Html());
```

`setRuleDescriptions(ChineseMap::RULES)` 让参数表用中文解释验证规则。省略这一行就使用英文。它不影响第 3 章的错误响应。也可以[单独修改某条规则的说明](messages.md#rules)。

`Router.php` 负责让服务识别 `/orders/42`。`setPathMap()` 告诉文档该显示 `/orders/{id}`，调试时用输入的编号替换占位符。只配置文档不会注册路由。

## 6.2 生成并打开文档

保持服务运行，在项目根目录另开终端执行以下命令。

```bash
php make-docs.php
```

浏览器打开 [http://127.0.0.1:9501/api.html](http://127.0.0.1:9501/api.html)。每次修改注解后，重新运行生成命令并刷新页面。要让接口执行新代码，还需要重启服务。

`AnnotationChecker::check($path)` 检查参数来源、前置方法顺序等声明，返回通过检查的具体注解控制器数量，未声明 `#[ApiGroup]` 的也计算在内。空目录或只有普通 HTTP 控制器时返回 `0`。发现问题时先按异常里指出的类名、方法或字段修正，再重新执行生成命令。

通过检查的控制器数量可能多于文档分组数。只有自身声明 `#[ApiGroup]` 且有生效接口的控制器才会出现在文档中。要先查看分组，可以用下面两行替换脚本最后一行，在 `scan()` 后读取 `$result->groups`。即使列表为空，`renderHtml()` 也能生成页面。

```php
$result = $document->scan();
file_put_contents(__DIR__ . '/public/api.html', $document->renderHtml($result));
```

`scan()` 会读取控制器和说明文件，`renderHtml()` 使用这次扫描的结果。修改项目名称或 Markdown 后，需要重新扫描才能看到变化。如果只是[内置模板、样式或脚本读取失败](faq.md#docs)，恢复资源后可以直接用同一个 `$result` 重试渲染。

## 6.3 在浏览器调用两个接口

请求参数表和「立即尝试」都按客户端实际发送的键显示。[根 DTO](dto.md) 直接展开属性，形参名不需要发送。父字段有多个候选来源时，嵌套字段标记「随父级」。例如[可选筛选对象](dto-examples.md#nested)的 `filter` 来源是 `GET → JSON`，只要查询串里有 `filter`，它的所有子字段就从查询串里取。要调试 JSON 的 `filter`，请取消勾选 GET 中的 `filter` 及其子字段。

多个 `#[OnRequest]` 和 action 声明[同一参数](../rfc/document.md#repeated-input)时，参数表和「立即尝试」只展示执行顺序中最后一份生效的声明。每个方法仍独立校验。例如前置方法要求 `X-Token` 必填，action 将它声明为可选，文档会显示可选，没带这个头的请求仍会在前置方法被拦截。

**「立即尝试」会向目标地址发送真实请求。** 本教程只返回修改预览。接入自己的项目时，先检查地址和测试数据。

1. 在项目首页阅读说明。展开左侧「订单」，点击 `detail`，查看路径下的接口说明和请求参数表。
2. 点击「立即尝试」，给查询参数 `id` 填 `42`，确认该字段已勾选，点击「发送请求」。下方应显示 HTTP 200 和订单编号。
3. 切到 `update`。这里会多出 `checkSession()` 声明的请求头。填写路由参数 `id` 为 `42`、请求头 `X-Demo-Session` 为 `demo`、JSON 字段 `remark` 为 `放前台`，勾选这三项后发送。
4. 确认结果里有 `"changes":{"remark":"放前台"}`。取消勾选请求头再发送，应该能复现 401。

## 6.4 添加成功和失败的报文示例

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
        body: ['code' => 422, 'result' => ['field' => 'id', 'reason' => 'rule.Min'], 'msg' => 'id 不能小于 1'],
        statusCode: 422,
    ),
)]
```

再次执行 `php make-docs.php`，刷新后在 `detail` 的「报文示例」里展开查看。报文由开发者提供，生成时不会调用接口。若业务失败也返回 HTTP 200，建议在标题写明业务结果。需要逐字段解释响应时，使用 [ApiResponse 和 ResponseField](../rfc/document.md#response) 描述实际返回结构。

<a id="response-fields"></a>
## 6.5 声明响应字段类型、说明与示例

假设另一个接口返回 `{"payWay":"wechat","status":0,"ids":[1,2,3]}`。用 `description` 解释各个值的含义，用 `examples` 列出接口实际返回的值。`ApiResponse` 和 `ResponseField` 位于 `EasySwoole\HttpAnnotation\Attributes`，`ResponseType` 位于 `EasySwoole\HttpAnnotation\Enum`。

```php
#[ApiResponse(schema: [
    new ResponseField(
        'payWay',
        type: ResponseType::STRING,
        description: '支付方式，wechat 表示微信支付，alipay 表示支付宝',
        examples: ['wechat', 'alipay'],
    ),
    new ResponseField(
        'status',
        type: ResponseType::INT,
        description: '订单状态，0 待支付，1 已支付，2 已取消',
        examples: [0, 1, 2],
    ),
    new ResponseField('ids', items: ResponseType::INT, examples: [[1, 2, 3]]),
])]
```

`examples` 的最外层数组列举多个示例。上面的 `payWay` 有两个字符串示例，`status` 有三个整数示例，`ids` 只有一个示例，值是整个列表 `[1, 2, 3]`。

| 想展示的内容 | 写法 |
| --- | --- |
| 一个整数示例 | `type: ResponseType::INT, examples: 1` |
| 三个整数示例 | `type: ResponseType::INT, examples: [1, 2, 3]` |
| 一个整数列表示例 | `items: ResponseType::INT, examples: [[1, 2, 3]]` |
| 两个带说明的列表示例 | `items: ResponseType::INT, examples: ['有数据' => [1, 2, 3], '无数据' => []]` |
| 列出已有枚举的全部成员 | `type: OrderStatus::class`，其中 `OrderStatus` 是项目里的 `BackedEnum` |

字段的 `type` 和 `items` 只能选一个。使用响应 DTO 时，`#[ResponseField] public int $status;` 已能推断为 `int`，显式声明可以覆盖推断结果。无法从声明获得类型时，例如 `new ResponseField('status', examples: [1, 2, 3])`，文档显示“未指定”。示例不会决定字段类型，也不限制实际返回值。

请求参数 `ParamDoc` 和响应字段 `ResponseField` 都可以用字符串键说明某个情景，例如 `examples: ['清空备注' => '', '修改备注' => '放前台']`。整数键只表示顺序，所以 `[0 => '待支付']` 展示的是字符串 `'待支付'`。要展示状态码 `0`，直接写 `examples: [0]`。

下一章我们会用请求头切换 `detail` 的错误提示。需要配置服务地址、Markdown 说明或查看响应头时，请看[文档与调试手册](reference.md#description)。

---

[上一章 · 登录检查与接口豁免](auth.md) · [教程目录](../../README.md#guide) · [下一章 · 多语言与校验异常](messages.md)
