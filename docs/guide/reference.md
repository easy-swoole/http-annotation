# 使用手册

[入门教程](../../README.md#guide) · [常见问题](faq.md)

## 按功能查阅

| 我想做什么 | 参考 |
| --- | --- |
| 组合普通形参、多个根 DTO 和可选对象 | [分页和筛选条件](dto-examples.md#mixed) · [多来源逐字段读取与整对象读取](dto-examples.md#sources) · [鉴权 DTO](auth.md#dto) |
| 同时接收表单和上传文件，读取渠道回调原文 | [多来源、上传与回调](../rfc/sources.md#mixed) · [XML 属性、文本和空节点](../rfc/sources.md#xml) |
| 接收收货地址、商品列表、枚举状态 | [嵌套对象与自动创建](../rfc/binding.md#objects) · [ListItems](../rfc/binding.md#lists) · [类型转换和 BackedEnum](../rfc/binding.md#conversion) |
| 读取同名请求头、解码请求头里的 JSON | [单值与多值](#headers) · [JSON 预处理](#handler) |
| 去掉首尾空格，自定义输入转换 | [preHandler 写法](../rfc/binding.md#handler) · [字段处理顺序](../rfc/binding.md#order) |
| 做条件校验、跨字段比较和自定义校验 | [条件分支](../rfc/validation.md#branches) · [日期与时间差](../rfc/validation.md#dates) · [自定义规则](../rfc/validation.md#extensions) |
| 定位校验错误，按请求切换语言 | [异常字段](messages.md#exception) · [选择语言](messages.md#http) · [自定义提示与回退](messages.md#templates) |
| 只更新传入的字段，过滤禁止修改的属性 | [toArray 过滤](../rfc/dto.md#export) · [混合更新](../rfc/dto.md#updates) · [继承与复用](../rfc/dto.md#inheritance) |
| 在子类里复用鉴权，保存当前登录用户 | [前置方法与豁免](../rfc/controller.md#exemptions) · [控制器属性共享](../rfc/controller.md#sharing) · [完整执行顺序](../rfc/controller.md#dispatch) |
| 自定义规则说明、响应字段和多种报文 | [规则说明模板](../rfc/document.md#templates) · [响应结构](../rfc/document.md#response) · [报文示例](../rfc/document.md#examples) |

<a id="restore"></a>
## 在 HTTP 之外使用 DTO

沿用[第 4 章](dto.md)的 `OrderChange` 类。队列消息需要校验，可信的数据库记录可以直接恢复。两种方式都使用 PHP 属性名 `orderId`。只有 HTTP 绑定会去路由里找 `id`。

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

`validate()` 会执行预处理、空值策略和校验，失败时抛出 `ParamValidateFail`。直接构造跳过这些步骤，仍会转换类型，无法恢复字段时抛出 `InvalidArgumentException`。

沿用[对象列表示例](dto-examples.md#lists)的 `SavedSearch`，两种方式都能恢复嵌套属性。业务数组的每一层都使用 PHP 属性名。HTTP 请求里的 `min_amount` 在这里写成 `minAmount`。

```php
use App\Dto\{OrderFilter, SavedSearch};

$data = ['name' => '大额订单', 'filter' => ['minAmount' => '500']];
$checked = SavedSearch::validate($data);
$restored = new SavedSearch($data);

echo $checked->filter->minAmount;   // 500
echo $restored->filter->minAmount;  // 500
$restored->filter->toArray(OrderFilter::FILTER_PROVIDED); // ['minAmount' => 500]
```

`$restored->toArray()` 会递归导出子对象，包含未提交的 `status => null`。要取子对象实际提交的字段，像上面一样直接在子对象上过滤。详见 [DTO 构造和导出](../rfc/dto.md#construction)。

<a id="headers"></a>
## 接收同名请求头

在[第 5 章](auth.md)的 `Order` 控制器中添加以下方法。文件顶部再导入 `EasySwoole\HttpAnnotation\Attributes\ListItems` 和 `EasySwoole\HttpAnnotation\Enum\ParamType`。

```php
#[Api]
public function stores(
    #[Param(from: ParamFrom::HEADER, key: 'X-Store-Id')]
    #[ListItems(ParamType::INT, validate: [new Min(1)])]
    array $storeIds = [],
): void {
    $this->writeJson(200, $storeIds);
}
```

重启服务，带上示例登录凭据，用两个 `-H` 发送同名的 `X-Store-Id`。

```bash
curl 'http://127.0.0.1:9501/order/stores' \
  -H 'X-Demo-Session: demo' \
  -H 'X-Store-Id: 12' \
  -H 'X-Store-Id: 34'
```

响应的 `result` 为 `[12, 34]`。去掉 `ListItems` 后，`array` 仍取全部值，得到 `['12', '34']`。如果只关心首值，可以像第 5 章的 `checkSession()` 一样用字符串接收。配置多个候选来源时，只有请求头缺失才会查找下一来源。

「立即尝试」每个头名只能填一个值。若填 `12,34`，或代理已将两个值合并成这一行，组件会拿到 `['12,34']`，整数转换在 `X-Store-Id[0]` 失败。完整规则见[同名请求头](../rfc/sources.md#headers)。

<a id="handler"></a>
## 解码请求头里的 JSON 列表

假设请求头是 `X-Filter: {"ids":["1","2"]}`。在 Action 的参数位置声明 `#[Param(from: ParamFrom::HEADER, key: 'X-Filter', preHandler: 'json_decode')] FilterDto $filter`。在 `FilterDto` 中用 `#[Param] #[ListItems(ParamType::INT)] public array $ids;` 定义字段，就能通过 `$filter->ids` 取到整数列表 `[1, 2]`。子字段直接从解码后的对象取值，无需再指定来源。`ListItems` 位于 `Attributes` 命名空间，`ParamType` 位于 `Enum` 命名空间。

如果直接用 `array` 或 `?array` 接收 `X-Ids: [1,2]`，处理器收到 `['[1,2]']`。原先的 `preHandler: 'json_decode'` 不能直接处理这个数组。若业务约定只解析首值，可在控制器里写一个方法，并在 `Param` 上指定 `preHandler: [self::class, 'decodeIds']`。

```php
public static function decodeIds(array $values): array
{
    return json_decode($values[0], true, flags: JSON_THROW_ON_ERROR);
}
```

请求头名称忽略大小写，解码后的对象键区分大小写。预处理器跳过缺键和显式 `null`，其余输入先执行一次处理器，再依次判断 `treatAsMissing` 和 `treatAsNull`，只匹配一次。处理器可以写函数名、可调用对象或 `[Helper::class, 'normalize']` 这样的公开方法引用。

`input.preHandler` 表示失败发生在预处理阶段。排查时可在 `onException()` 中记录 `getPrevious()`，避免向客户端暴露内部异常。如果需要访问数据库或远程服务，建议放到业务层。

<a id="description"></a>
## 项目、分组与接口说明

先按[第 6 章](document.md)创建 `make-docs.php` 和 `$config`。

普通字符串按纯文本展示。长说明可通过 `use EasySwoole\HttpAnnotation\Bean\Description\Markdown;` 引入 `Markdown`，传入文件路径。下面的 `__DIR__` 分别指向生成脚本或控制器所在目录。

| 阅读位置 | 配置示例 |
| --- | --- |
| 项目首页 | `$config->setDescription(new Markdown(__DIR__ . '/docs/project.md'));` |
| 侧栏分组的第一项，也可从接口顶部进入 | `#[ApiGroup('订单', description: new Markdown(__DIR__ . '/orders.md'))]` |
| 接口路径下方 | `#[Api(description: new Markdown(__DIR__ . '/update.md'))]` |

侧栏可以搜索接口、路径和说明正文。链接可直接分享，例如 `#project`、`#group/订单` 和 `#api/订单/update`。长字段示例可悬停预览、点击查看和复制。

`$result = $document->scan()` 返回可以直接 JSON 编码的文档对象。用 `$document->renderHtml($result)` 生成内置页面时无需再次扫描。只需要 HTML 时可直接调用 `$document->scan2Html()`。

默认路径移除 `App\HttpController` 前缀，其他命名空间可通过 `new Document($path, controllerNameSpace: 'MyApp\HttpController')` 指定。

<a id="debug"></a>
## 在线调试

| 任务 | 做法 |
| --- | --- |
| 指定服务地址 | 生成前调用 `$config->setHost('https://api.example.com/v1')`，或在弹窗里修改「项目地址」。只改一个接口时填写完整「请求地址」，点击「还原地址」可恢复拼接 |
| 填路径和查询串 | 路径保留 `{id}` 时勾选路由参数。若已手填 `/orders/42` 就取消勾选。地址已有 `?page=1` 时不要再填同名 GET 字段 |
| 调试多来源字段 | 按声明顺序查找第一个存在的键。对象和列表整体选择来源。要测试备用来源，请取消勾选靠前的同名字段及其子字段，折叠分组会保留勾选状态 |
| 填对象和列表 | 普通数组、列表和嵌套 DTO 默认选「JSON」，可以填整个对象或单独填子字段。带 `preHandler` 时默认选「文本」。例如表单字段使用 `preHandler: 'json_decode'` 时，直接粘贴 `{"name":"Li"}`。切到「JSON」会展开为表单子字段。需要表达 `null`、`[]`、`{}` 时可用 JSON 请求体 |
| 传凭据 | 勾选已声明的请求头，或在「附加请求头」中每行写一条，如 `Authorization: Bearer demo`。避免重复填写。Cookie 由浏览器管理。切换协议、主机或端口后需重新检查凭据 |
| 查看跳转和 Cookie | 默认遇到重定向会提示。目标可信时可开启自动跟随查看最终响应。同源页面可查看当前可读的 Cookie。中间跳转和 `Set-Cookie` 请查看浏览器开发者工具的「网络」面板 |
| 查看大响应 | 可查看状态、耗时和浏览器允许读取的响应头。JSON 对象和数组可切换格式化与原文。超过 256 KiB 的文本先预览前 16 KiB，附件和二进制响应可下载，关闭弹窗或再次发送前请保存 |
| 中止请求 | 超时默认 30 秒，可调整为 1–300 秒。关闭弹窗或按 Esc 会中止浏览器请求，服务端可能已经执行了操作，重试前先确认结果 |

跨域调试需要服务端允许文档来源、凭据和使用的请求头。读取跨域文件名时还要通过 `Access-Control-Expose-Headers` 公开 `Content-Disposition`。详见[在线调试约定](../rfc/document.md#debug)。

<a id="worker"></a>
## 常驻进程中的状态隔离

每个 Worker 会[缓存扫描结果](../rfc/scanning.md#cache)。自定义验证器、预处理器和回调持有的对象可能跨请求共享。请把当前用户、订单和临时错误放在当前请求范围内，使用有状态的对象时自行隔离数据。

处理 XML 时，同一个 Worker 的协程可能共享 libxml 错误状态。组件保留原有收集模式。解析前没有错误时会清理本次错误，已有错误时保留历史记录，此时最后一条错误可能改变，开启收集后还可能累积错误。业务若自行开启收集，请在同一段同步代码中读取错误，在 `finally` 中清理并恢复原模式，期间避免切换协程。

---

[返回首页](../../README.md) · [订单业务示例](../rfc/examples.md) · [设计与执行流程](../../design.md) · [RFC 索引](../../RFC.md#index)
