# EasySwoole HTTP Annotation 5.x

基于 PHP 8.2+、Swoole 6.2+ 与 EasySwoole HTTP 4.x。可从[架构与执行流程](design.md)了解一次请求如何处理，设计约定及完整验收场景见 [RFC-0001 Revision 58](RFC.md)。

## 本地验证

```sh
composer install
vendor/bin/phpunit
```

在线调试的请求构造测试使用 Node.js 20+ 内置测试工具，运行 `node --test tests/Document/request.test.js`。PHP 组件运行时无需 Node.js。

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

`scan()` 返回可直接 JSON 编码的文档对象。仅具体类自身标有 `#[ApiGroup]` 时收录接口。路径映射只影响展示和在线调试，路由仍由应用注册。调试页会按用户操作发出真实请求。

`Document` 默认移除 `App\HttpController` 前缀。项目使用其他根命名空间时，通过第二个构造参数 `controllerNameSpace` 指定。前缀不匹配时默认路径保留完整命名空间，`pathMap` 指定的路径优先。

在线调试时，同一来源请选择填写整个对象或单独填写子字段。查询串和表单遇到 `null`、空列表或空对象时会提示位置并停止发送，避免误把清空操作变成缺键。JSON 可直接表达这些值。查询串和表单文本分别按展开后的键名查重，允许文件和文本同名。需要保留重复的 URL 编码表单键时使用原文模式。

响应字段的 `nullable` 取自 PHP 属性类型。无类型属性和内联字段返回 `null`，表示可空性未知。显式指定文档输出类型也不会把未知标成不可空。

XML 属性按 `@id` 定位，节点文本按 `#text` 定位。声明先查 XML 属性再查 GET 的 `id` 时，文档中的同级引用显示 `XML.@id → GET.id`。错误路径随实际命中的来源使用 `@id` 或 `id`，两处均缺失时使用 `id`。

列表默认值为非空数组且有元素校验规则时，文档会标为“受校验规则限制”，已有必填条件优先。生成文档不执行校验。默认值为 `[]` 或 `null` 时，按字段自身的规则判断。

列表通过校验后直接复用已准备的数组，只有 DTO 列表逐项构造对象数组。跳过元素规则仍须满足声明的元素类型。

## 常驻进程

每个 Worker 复用已扫描的声明。自定义验证器、预处理器和回调持有的对象可能跨请求共享，业务应自行隔离可变状态。

同一 Worker 内的协程可能共享 libxml 的错误状态。组件不改变错误收集模式。解析前没有错误时，组件会清理本次解析的错误。若已有错误，组件不会清空历史记录，此时最后一次错误可能改变，开启收集后还可能累积错误。业务自行启用收集时，应在同一段同步代码中读取错误，并在 `finally` 中清理错误、恢复原模式，避免期间切换协程。
