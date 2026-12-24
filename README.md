# EasySwoole HTTP Annotation 5.x

基于 PHP 8.2+、Swoole 6.2+ 与 EasySwoole HTTP 4.x。可从[架构与执行流程](design.md)了解一次请求如何处理，设计约定与验收索引见 [RFC-0001](RFC.md)。

## 本地验证

```sh
composer install
vendor/bin/phpunit
```

在线调试的请求构造测试使用 Node.js 20+ 内置测试工具，运行 `node --test tests/Document/request.test.js`。安装桌面 Chrome 后可运行 `node --test tests/Document/*.test.js` 一起检查生成页面。浏览器路径可通过 `CHROME_BIN` 指定。PHP 组件运行时无需 Node.js 或 Chrome。

[订单接口](tests/Integration/HttpController/Order.php)、[请求 DTO](tests/Integration/Dto/OrderChange.php) 与 [路由](tests/Integration/HttpController/Router.php) 可直接配合 [DispatcherTest](tests/Integration/DispatcherTest.php) 阅读。

## 最小接口

```php
<?php
namespace App\HttpController;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup, Param, ParamDoc};
use EasySwoole\HttpAnnotation\Validator\Min;

#[ApiGroup('订单')]
final class Order extends AnnotationController
{
    #[Api(description: '按编号查询订单')]
    public function detail(
        #[Param(key: 'id', validate: [new Min(1)])]
        #[ParamDoc('订单编号', examples: 42)] int $orderId,
    ): void {
        $this->writeJson(200, ['id' => $orderId]);
    }
}
```

使用 HTTP 默认控制器分发时请求 `GET /order/detail?id=42`。仅标记 `#[Api]` 的方法可访问。前置鉴权用 `#[OnRequest]`，单个前置方法可以省略 `order`。继承和重写后有多个前置方法时，每个方法都要有唯一的整数顺序，先按整数升序排列，再跳过当前接口豁免的方法。前置方法返回 `false` 会中断后续调用。参数错误以 `ParamValidateFail` 交给控制器的 `onException()`，由业务决定 HTTP 状态和响应内容。

复杂入参可声明唯一根 DTO 参数。HTTP 读取外部键，业务数组校验和直接恢复使用属性名。

```php
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Tests\Integration\Dto\OrderChange;

$change = OrderChange::validate(['orderId' => '42', 'remark' => '', 'status' => null]);
$changes = $change->toArray(AbstractDto::FILTER_PROVIDED, only: ['remark', 'status']);
// ['remark' => null]

$restored = new OrderChange(['orderId' => '42']); // 可信数据恢复，不执行请求校验
```

## 嵌套参数和校验

例如在 action 形参声明 `#[Param(from: ParamFrom::HEADER, key: 'X-Filter', preHandler: 'json_decode')] FilterDto $filter`。客户端只提交一个请求头。

```http
X-Filter: {"token":"A","Token":"B","ids":["1","2"]}
```

请求头名称忽略大小写。解码后的 DTO 按原键区分 `token` 和 `Token`，`ids` 可用 `#[Param] #[ListItems(ParamType::INT)] public array $ids;` 得到 `[1, 2]`。子字段不再指定 `from`。在线调试只填写原始请求头值。

`preHandler` 可以使用函数名、可调用对象或 `[Helper::class, 'normalize']` 这样的公开方法引用。扫描时要求方法真实存在，不接受 `'Helper::normalize'` 字符串或仅靠魔术方法响应的调用。

建议用 `preHandler` 做清洗、解码和类型转换。`validate()` 传入目标枚举成员时也会先调用处理器，再用返回值匹配 `treatAsMissing` 和 `treatAsNull`。例如处理器把成员转成整数 `0` 后，`treatAsMissing: [0]` 会将该字段排除在 `FILTER_PROVIDED` 结果之外。直接 `new DTO($data)` 不调用处理器。

除协程取消、超时及退出等控制异常外，处理器抛出的异常会包装为 `ParamValidateFail`。`getMessageKey()` 返回 `input.preHandler`，只表示失败阶段。建议将数据库和远程服务调用放在业务层。若处理器依赖外部服务，可在 `onException()` 中检查 `getPrevious()` 并记录故障，由业务决定 HTTP 状态码，避免向客户端暴露内部异常信息。

比较规则默认严格匹配，具名参数写作 `new Equal(compare: 1)`、`new Different(compare: null)`。自定义这两条规则的文案时使用 `{compare}`。文档只给显式关闭严格比较的内置规则追加“宽松比较”，自定义规则按业务模板说明。

校验消息中的选项列表保留 `0`、`0.0` 和 `"0"` 的区别。选项无法编码时仍抛出 `ParamValidateFail`，使用通用失败消息，保留字段路径、规则名和消息键。可通过 `getPrevious()` 排查编码错误。

`DateAfter`、`DateBefore` 和对应的跨字段比较保留微秒。`DateDiffWithField('start', 60)` 要求实际间隔满足 `0 ≤ 间隔 < 60 秒`，相差 59.999999 秒仍通过。Unix 时间戳规则继续只接受整数秒。

PHP 8.4+ 的控制器属性注入支持可写的虚拟属性。只有 getter 的虚拟属性在扫描时拒绝。请求 DTO 的映射属性不允许属性钩子。

## 声明检查与文档

应用加载 Composer 自动加载器后，可在部署检查或文档生成脚本中使用以下代码。

```php
use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\Document\Document;

$path = __DIR__ . '/App/HttpController';
AnnotationChecker::check($path);
$document = new Document($path);
$document->getConfig()->setProjectName('订单服务');
file_put_contents(__DIR__ . '/orders.html', $document->scan2Html());
```

`scan()` 返回可直接 JSON 编码的文档对象。只收录自身标有 `#[ApiGroup]` 且有生效接口的具体控制器。同一次扫描中，完整分组名必须唯一，区分大小写。冲突时会指出分组名和两个控制器类名。可以同时使用 `Admin.Order` 和 `Admin.Order.Refund`，两组都能定义 `detail`。路径映射只影响展示和在线调试，路由仍由应用注册。调试页会按用户操作发出真实请求。

`Document` 默认移除 `App\HttpController` 前缀。项目使用其他根命名空间时，通过第二个构造参数 `controllerNameSpace` 指定。前缀不匹配时默认路径保留完整命名空间，`pathMap` 指定的路径优先。

桌面文档侧栏按分组展示 HTTP 方法和 action 名，悬停可查看完整路径及控制器方法，也可以直接搜索路径和项目、分组、接口各自的说明正文。切换接口保留其他分组的折叠状态。

请求和响应字段按表格展示，嵌套字段保留 `items[].quantity` 这样的完整路径。子字段在所属对象参与绑定时校验，列表按元素校验。标为“自动创建”的对象缺键时仍会校验子字段。示例按列宽单行截断，悬停可预览原文，点击或按 Enter 可打开详情并复制，按 Esc 关闭。

响应结构和报文示例的标题分别展示各自声明的 HTTP 状态码。颜色只区分 HTTP 状态类别，业务结果由标题或说明表达。业务失败也返回 HTTP 200 时，可在 `ApiExample` 的 `title` 中写明“余额不足”等业务结果。未声明状态码的报文只标注“仅请求”“仅响应”或“请求与响应”。

项目、分组和单个接口均可独立提供说明。普通字符串按纯文本展示，`Markdown` 接收文件路径。只给某个接口加说明时，在对应方法上设置 `description` 即可。

| 适用范围 | 写法 |
| --- | --- |
| 项目说明 | `$document->getConfig()->setDescription(new Markdown(__DIR__ . '/docs/project.md'))`，在生成前设置 |
| 分组说明 | `#[ApiGroup('业务.订单', description: new Markdown(__DIR__ . '/docs/orders.md'))]` |
| 当前接口 | `#[Api(description: new Markdown(__DIR__ . '/docs/create.md'))]` |

`Markdown` 的完整类名为 `EasySwoole\HttpAnnotation\Bean\Description\Markdown`。请求参数按执行顺序展示生效的 `#[OnRequest]` 参数和 action 参数。`#[Api(ignoreOnRequest: ['checkLogin'])]` 只移除该前置方法的参数，其余前置方法的参数继续显示。参见[账户示例](tests/Document/Fixtures/Accounts.php)。

项目说明是独立首页，未设置时默认打开首个接口。分组说明固定在所属目录的第一项，也可点击接口详情顶部的分组名查看。仅作目录的上级节点没有说明页。接口说明直接显示在请求路径下。

可以直接复制侧栏链接，也可以在 Markdown 中引用其他页面。例如上面的订单分组中有 `create` 方法时，可按以下顺序引导读者。

```markdown
1. 阅读[项目说明](#project)和[订单说明](#group/业务.订单)。
2. 调用[创建订单](#api/业务.订单/create)。
```

链接使用完整分组名和方法名，调整扫描顺序或请求路径不会改变链接。旧的数字链接需要重新复制。

### 立即尝试

点击接口标题旁的“立即尝试”。请求方法由接口固定，地址可以分两层设置。

- **项目地址**　生成前可用 `$document->getConfig()->setHost('https://api.example.com/v1')` 设置。通过 HTTP(S) 访问文档时默认使用当前站点。弹窗里修改的项目地址在当前页面的接口间复用，刷新后恢复初始配置。
- **请求地址**　默认拼接项目地址和接口路径，也可直接填写完整 URL 覆写当前接口。点击“还原地址”重新拼接。直接打开本地 HTML 且未配置服务地址时，以上两种方式任选一种。

请使用带 `http://` 或 `https://` 的完整地址。切换协议、主机或端口时，页面会清空附加请求头、取消勾选 `HEADER` 字段并关闭自动跳转。同站点只改路径或查询串时保留这些设置。

- **路径与查询串**　已注册路由且形参读取 `ROUTE.id` 时，可用 `$document->getConfig()->setPathMap([Trade::class => ['detail' => '/orders/{id}']])` 指定对外路径。只有路径中的 `{id}` 会替换。手写 `/orders/42` 时取消勾选 `ROUTE.id`。地址已有 `?page=1` 时，不再填写同名 GET 字段。
- **分组**　路径、请求头、查询串、表单、JSON 和文件分别填写。折叠保留已选项，备用来源可能默认折叠。多来源按声明顺序取首个存在的键，空串和显式 `null` 也算存在。
- **字段**　查看类型和短说明，展开查看来源顺序、默认值、枚举和约束。粘贴长文本会适当增高，仍可拖动。编辑会自动勾选，示例和默认值不会自动提交。
- **预处理**　配置 `preHandler` 的对象和列表默认填写原始文本。例如表单字段 `address` 用 `json_decode` 时，选择“文本”并填写 `{"name":"Li"}`。选择“JSON”会将对象展开为 `address[name]=Li`，处理器收到数组。
- **请求头**　可勾选 `ParamFrom::HEADER` 字段，也可在“附加请求头”每行填写一条，例如 `Authorization: Bearer demo`。折叠时仍显示填写数量。重复名称、浏览器管理的 Cookie 或与正文自动生成的 Content-Type 冲突时会提示并阻止发送。
- **发送**　只有点击底部的“发送请求”才会发出请求。超时默认 30 秒，可设为 1–300 秒。关闭窗口或按 Esc 会中止浏览器请求，已经到达服务端的操作可能继续执行。同一接口重开保留输入，切换接口只保留项目地址。
- **重定向**　默认停在首次跳转并提示。需要调试完整登录流程时，可勾选“自动跟随重定向”查看最终地址和响应。跨站跳转可能转发自定义请求头，请确认目标可信后再开启。

收到响应头即可查看 HTTP 状态、耗时和可读响应头，正文接收超时仍保留这些信息。普通文本直接展示，JSON 对象和数组可切换格式化与原文。字段示例、报文示例和普通响应均可复制当前展示的内容。超过 256 KiB 的文本先预览前 16 KiB，可查看完整原文或下载。附件和二进制响应提供下载链接。下载复用已接收的正文，关闭窗口或再次发送会释放链接。

同源时可在“响应头”下展开“当前页面可读的 Cookie”。中间跳转的状态、`Set-Cookie` 及 `HttpOnly` Cookie 请在浏览器开发者工具的“网络”面板查看。跨域请求需服务端允许文档来源、凭据及所用请求头。跨域读取文件名或自定义响应头时，服务端需要通过 `Access-Control-Expose-Headers` 显式公开 `Content-Disposition` 等响应头。

在线调试时，同一来源请选择填写整个对象或单独填写子字段。查询串和表单遇到 `null`、空列表或空对象时会提示位置并停止发送，避免误把清空操作变成缺键。JSON 可直接表达这些值。查询串和表单文本分别按展开后的键名查重，允许文件和文本同名。需要保留重复的 URL 编码表单键时使用原文模式。

### 字段说明

响应字段的 `nullable` 取自 PHP 属性类型。无类型属性和内联字段返回 `null`，表示可空性未知。显式指定文档输出类型也不会把未知标成不可空。

XML 属性按 `@id` 定位，节点文本按 `#text` 定位。声明先查 XML 属性再查 GET 的 `id` 时，文档中的同级引用显示 `XML.@id → GET.id`。错误路径随实际命中的来源使用 `@id` 或 `id`，两处均缺失时使用 `id`。

列表默认值为非空数组且有元素校验规则时，文档会标为“受校验规则限制”，已有必填条件优先。生成文档不执行校验。默认值为 `[]` 或 `null` 时，按字段自身的规则判断。

列表通过校验后直接复用已准备的数组，只有 DTO 列表逐项构造对象数组。跳过元素规则仍须满足声明的元素类型。

## 常驻进程

每个 Worker 复用已扫描的声明。自定义验证器、预处理器和回调持有的对象可能跨请求共享，业务应自行隔离可变状态。

同一 Worker 内的协程可能共享 libxml 的错误状态。组件不改变错误收集模式。解析前没有错误时，组件会清理本次解析的错误。若已有错误，组件不会清空历史记录，此时最后一次错误可能改变，开启收集后还可能累积错误。业务自行启用收集时，应在同一段同步代码中读取错误，并在 `finally` 中清理错误、恢复原模式，避免期间切换协程。
