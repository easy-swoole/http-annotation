# 第 2 章　第一个 GET 接口

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

在第 1 章创建的 `order-demo/` 中新增两个文件。访问 `GET /order/detail?id=42` 时，服务会返回订单编号 `42`。本章只处理正常请求，下一章再加入校验和错误响应。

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
## 2.1 创建控制器

新建 `App/HttpController/Order.php`，复制完整内容。

```php
<?php
namespace App\HttpController;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup, Param};

#[ApiGroup('订单', description: '查询订单，修改备注和通知设置。')]
final class Order extends AnnotationController
{
    #[Api(description: '查询订单')]
    public function detail(
        #[Param(key: 'id')] int $orderId,
    ): void {
        $this->writeJson(200, ['id' => $orderId]);
    }
}
```

| 写法 | 本例中的作用 |
| --- | --- |
| `extends AnnotationController` | 让控制器按 PHP 注解处理请求 |
| `#[ApiGroup('订单', ...)]` | 把控制器加入接口文档的「订单」分组 |
| `#[Api(...)]` | 公开 `detail()` 方法，默认接受 GET 请求。处理接口的方法也叫 Action |
| `#[Param(key: 'id')] int $orderId` | 读取 URL 中的 `id`，将它转换为整数后交给 `$orderId` |

## 2.2 启动 HTTP 服务

新建 `server.php`，放在 `composer.json` 旁边。这里使用 HTTP `4.0.2` 的 `Response::send()` 提交响应。若已有服务入口负责提交，直接沿用它，每个请求只提交一次。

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
    if (!$response->send()) {
        error_log('HTTP response submission failed');
    }
});

$server->start();
```

`Dispatcher` 按 URL 查找控制器和方法。例如 `/order/detail` 中的 `order` 对应 `Order.php`，`detail` 对应 `detail()`。这里开启了本地静态文件服务，稍后会用它打开 `public/api.html`。只把准备公开的文件放进 `public/`。

**终端一**在项目根目录运行服务，保持窗口打开。

```bash
php server.php
```

## 2.3 发送第一条请求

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

如果没有收到响应，先检查[服务启动和访问地址](faq.md#server)。

---

[上一章 · 安装与项目初始化](install.md) · [教程目录](../../README.md#guide) · [下一章 · 参数校验与错误响应](validation.md)
