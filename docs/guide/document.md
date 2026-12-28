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

`AnnotationChecker::check()` 会检查控制器声明，例如参数来源和前置方法顺序。发现问题时先按异常里指出的类名、方法或字段修正，再重新执行生成命令。

## 6.3 在浏览器调用两个接口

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

现在两个接口都能在同一份文档里调试。下一章我们会用请求头切换 `detail` 的错误提示。需要配置服务地址、Markdown 说明或查看响应头时，请看[文档与调试手册](reference.md#description)。

---

[上一章 · 登录检查与接口豁免](auth.md) · [教程目录](../../README.md#guide) · [下一章 · 多语言与校验异常](messages.md)
