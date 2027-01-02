# 常见问题

[返回教程目录](../../README.md#guide) · [安装](#install) · [服务](#server) · [接口](#api) · [文档](#docs)

<a id="install"></a>
## 安装依赖和自动加载

| 现象 | 先检查什么 |
| --- | --- |
| Composer 提示缺少 `ext-swoole` 或其他扩展 | 用 `php --ini` 查看命令行 PHP 加载的配置，`php -m` 查看扩展。修好后再执行 `composer install` 和 `composer check-platform-reqs` |
| 找不到 `vendor/autoload.php` 或 `App\...` 类 | 确认在项目根目录安装了依赖，检查路径、文件名大小写和命名空间。修改过 `composer.json` 的自动加载设置后执行 `composer dump-autoload` |

<a id="server"></a>
## 启动服务和访问地址

| 现象 | 先检查什么 |
| --- | --- |
| 启动后调用接口提示 `undefined method …Response::send()` | 执行 `composer show easyswoole/http`。本教程使用 HTTP `4.0.2` 的 `send()`，`4.0.1` 的对应方法是 `__response()`。按[第 1 章](install.md#version)检查练习项目依赖 |
| `Address already in use` | 端口已占用。停止之前启动的示例服务，或修改 `server.php` 的端口，并同步替换请求和文档地址中的 `9501` |
| 连接不上服务 | 检查终端一是否还在运行。本例只监听本机，浏览器与 PHP 应在同一台机器上运行 |

访问 `http://127.0.0.1:9501/` 返回 404 是正常的。示例没有首页，请打开[订单查询](http://127.0.0.1:9501/order/detail?id=42)。

<a id="api"></a>
## 接口没有返回预期结果

以下状态码对应[第 3 章的异常处理](validation.md)和[第 5 章的登录检查](auth.md)。

| 现象 | 先检查什么 |
| --- | --- |
| DTO 字段没取到，或提示 `requires Param` | 先[检查版本](install.md#version)。每个方法形参都写 `#[Param]`。接收 `{"status":0}` 用 `#[Param] OrderFilter $criteria`，接收 `{"filter":{"status":0}}` 用 `#[Param(key: 'filter')] OrderFilter $criteria` |
| 扫描时提示 `Nested field … cannot declare from` | 嵌套对象和列表元素只从当前对象取值。把来源放在外层字段上。需要每个属性独立选择来源时，改用[根 DTO](dto-examples.md#mixed) |
| 401 请先登录 | 第 5 章之后，修改接口需要请求头 `X-Demo-Session: demo`。查询接口出现 401 时检查 `ignoreOnRequest` |
| 404 找不到接口 | 先访问 `/order/detail?id=42`。检查类名、公开方法和 `#[Api]`。更新接口还要确认路由已注册且路径中的编号是数字 |
| 405 方法不允许 | 核对路由和 `allowMethod`。浏览器地址栏发的是 GET，试 POST 时用 `curl -d` 或「立即尝试」 |
| 422 参数错误 | 检查 `result.field` 和 `result.reason`。`parse.json` 表示 JSON 正文解析失败，此时 `field` 可以是 `null` |
| 文档规则是中文，接口仍提示英文 | `RULES` 只控制文档。检查 [`formatMessage()` 使用的消息表](messages.md#http)，以及规则是否写了[固定提示 `errorMsg`](messages.md#templates) |
| 500 或改了代码却没生效 | 看服务终端的异常输出，检查 `use` 导入和类名。完成第 6 章后可执行 `php make-docs.php` 检查声明，重启常驻服务 |

<a id="docs"></a>
## 文档生成和浏览器调试

| 现象 | 先检查什么 |
| --- | --- |
| 文档打不开或没有接口 | 检查 `public/api.html` 是否已生成，访问 `/api.html`。控制器自身要有 `#[ApiGroup]` 且至少有一个生效的 `#[Api]`。同一次扫描的完整分组名必须唯一，`订单` 和 `订单.退款` 可以共存 |
| `scan()` 提示说明文件 `Cannot read` | 按异常路径检查项目、分组或接口引用的文件及读取权限。说明文件可以为空。修复后重新扫描 |
| `renderHtml()` 提示 `Cannot read` 或 `Empty document asset` | 按异常路径核对部署包中的[内置模板、CSS 和脚本](../rfc/document.md#render)。这些文件必须可读且有内容。恢复同版本资源后可以用原文档对象重新渲染 |
| 命令行能调，浏览器却失败 | 用服务提供的 HTTP 地址打开文档，确认项目地址、路径和字段勾选。跨域时打开开发者工具查看请求与浏览器提示 |

修改注解后先重启服务，再执行 `php make-docs.php` 并刷新文档。若命令行和页面发送的请求不同，请对照[在线调试手册](reference.md#debug)。
