# 第 7 章　多语言与校验异常

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

同一个订单编号填错了，中文用户看到“id 不能小于 1”，英文用户看到“id must be at least 1”。前端始终用 `field` 找到输入框，用 `reason` 判断错误类型。

先分清两处配置。它们默认都用英文，可以分别选择语言。

| 想改哪里 | 在哪里设置 | 最小值规则的键 |
| --- | --- | --- |
| 接口返回给用户的错误提示 | 捕获异常后调用 `$error->formatMessage(ChineseMap::MESSAGES)` | `rule.Min` |
| HTML 请求参数表里的规则说明 | 生成文档前调用 `$config->setRuleDescriptions(ChineseMap::RULES)` | `Min` |

<a id="http"></a>
## 7.1 按请求切换提示语言

本例约定客户端发送 `X-Language: zh-CN` 时返回中文，其他情况返回英文。这个请求头由项目约定，组件不会自动读取。已有用户语言偏好的项目可以直接用偏好选择消息表。

打开 [第 3 章](validation.md)的 `App/HttpController/Order.php`，保留已有的 `ChineseMap` 导入，在文件顶部追加一行。

```php
use EasySwoole\HttpAnnotation\Language\EnglishMap;
```

只替换 `onException()` 里处理 `ParamValidateFail` 的分支，保留后面的 405 处理和 `throw $error;`。

```php
if ($error instanceof ParamValidateFail) {
    $map = $this->request()->getHeaderLine('X-Language') === 'zh-CN'
        ? ChineseMap::MESSAGES
        : EnglishMap::MESSAGES;

    $this->writeJson(422, [
        'field' => $error->fieldPath,
        'reason' => $error->messageKey,
    ], $error->formatMessage($map));
    return;
}
```

`$map` 只在当前请求中使用，常驻服务无需保存全局语言。这里仅切换参数错误提示，登录失败和请求方法错误仍由原有代码处理。

重启 `php server.php`，在另一个终端连续调用两次查询接口。

```bash
curl -i 'http://127.0.0.1:9501/order/detail?id=0'
curl -i -H 'X-Language: zh-CN' 'http://127.0.0.1:9501/order/detail?id=0'
```

两次都应返回 HTTP 422。检查响应中的三个字段。

| 请求头 | `result.field` | `result.reason` | `msg` |
| --- | --- | --- | --- |
| 未传 | `id` | `rule.Min` | `id must be at least 1` |
| `X-Language: zh-CN` | `id` | `rule.Min` | `id 不能小于 1` |

也可以打开[第 6 章](document.md)生成的文档，在 `detail` 的「立即尝试」里把 `id` 改为 `0`，展开「附加请求头」，填入 `X-Language: zh-CN` 后发送。清空这一行再发一次，提示应恢复英文。

<a id="exception"></a>
## 7.2 从异常定位错误

把 `id=0` 改为 `id=abc`，转换整数时就会失败，后续的 `Min(1)` 不会执行。可以用 `ParamValidateFail` 的六个只读属性区分这两次失败。

| 属性 | `id=0` | `id=abc` | 用途 |
| --- | --- | --- | --- |
| `methodName` | `detail` | `detail` | 定位失败的接口或前置方法 |
| `source` | `ParamFrom::GET` | `ParamFrom::GET` | 定位参数来源，无法确定唯一来源时为 `null` |
| `fieldPath` | `id` | `id` | HTTP 使用外部键，嵌套列表保留下标，如 `items[1].amount` |
| `messageKey` | `rule.Min` | `type.int` | 区分失败原因，切换语言后保持不变 |
| `ruleClass` | `Min::class` | `null` | 实际失败规则的完整类名，条件分支也指向具体规则 |
| `ruleParams` | `['min' => 1]` | `[]` | 本次失败的规则参数。这里的 `1` 是下限，用户提交的是 `0` |

如果整份 JSON 正文无法解析，`messageKey` 为 `parse.json`，`fieldPath` 为 `null`。前端可以把提示放在表单顶部。

| 对 `id=0` 调用 | 得到的内容 | 适合用在 |
| --- | --- | --- |
| `$error->getMessage()` | `[detail] GET.id must be at least 1` | 后端日志，带方法和来源 |
| `$error->formatMessage()` | `id must be at least 1` | 默认英文提示 |
| `$error->formatMessage(ChineseMap::MESSAGES)` | `id 不能小于 1` | 中文提示 |

排查原因时可用 `getPrevious()` 查看原异常（如果有）。只向客户端返回需要的字段和提示，避免直接输出异常链或整份规则配置。详见[错误定位与消息](../rfc/binding.md#errors)。

<a id="templates"></a>
## 7.3 只改一条提示

如果希望中文最小值提示使用“至少为”，把 7.1 中给 `$map` 赋值的三行替换为下面的代码。PHP 数组相加时，同名键保留左边的值。

```php
$map = $this->request()->getHeaderLine('X-Language') === 'zh-CN'
    ? ['rule.Min' => '{path} 至少为 {min}'] + ChineseMap::MESSAGES
    : EnglishMap::MESSAGES;
```

重启服务，带上 `X-Language: zh-CN` 再试。`id=0` 得到 `id 至少为 1`，`id=abc` 仍得到 `id 必须为整数`。`{path}` 来自 `fieldPath`，`{min}` 来自 `Min(1)` 的配置。

如果只想给订单编号写一句固定提示，可把该字段的规则改为 `new Min(1, errorMsg: '订单编号至少为 1')`。这条规则失败时，`getMessage()` 和 `formatMessage()` 都原样返回这句话，不添加前缀，也不替换占位符。要按请求切换语言，请省略 `errorMsg`。

**查找顺序**　对没有固定提示的规则，`formatMessage($map)` 依次查找以下条目，找到就停止。

1. 指定表中的 `$map[$error->messageKey]`。
2. 英文表中同一个键对应的提示。
3. 指定表的 `$map['default']`。
4. 英文表的 `EnglishMap::MESSAGES['default']`。

比较值会保留类型。中文提示里，`Equal('0')` 显示“必须等于 `"0"`”，`Equal(0)` 显示“必须等于 `0`”，`Equal('')` 显示“必须等于 `""`”。

<a id="references"></a>
### 跨字段错误提示

假设商品 DTO 的 `$minPrice` 使用 `#[Param(key: 'min_price')]`，`$price` 用 `new GreaterThanField('minPrice')` 校验。第二件商品价格过低时，模板 `{path} 必须大于 {field}` 会按输入方式显示不同的字段名。

| 输入方式 | `fieldPath` | `ruleParams['field']` | 中文提示 |
| --- | --- | --- | --- |
| HTTP 提交商品列表 | `items[1].price` | `min_price` | `items[1].price 必须大于 min_price` |
| 单件商品调用 `ProductDto::validate($data)` | `price` | `minPrice` | `price 必须大于 minPrice` |

如果查询参数 `id` 必须与路由参数 `id` 相同，错误提示为 `id 必须等于 ROUTE.id`。`RequiredWith` 和 `RequiredWithout` 的 `{fields}` 取自 `ruleParams['fields']`，即使只引用一个字段也保留数组。更多示例见[占位符对照表](../rfc/binding.md#placeholders)。

<a id="dto"></a>
## 7.4 在队列或命令行里处理同一类异常

复用[第 4 章](dto.md)的 `OrderChange`。在项目根目录新建 `check-order.php`，只提供一条自定义消息和通用提示，观察缺少 `type.int` 时用哪种语言。

```php
<?php
use App\Dto\OrderChange;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;

require __DIR__ . '/vendor/autoload.php';

$map = ['rule.Min' => '{path} 至少为 {min}', 'default' => '订单数据有误'];
foreach ([0, 'abc'] as $id) {
    try {
        $order = OrderChange::validate(['orderId' => $id]);
    } catch (ParamValidateFail $error) {
        echo $error->messageKey, ' ', $error->formatMessage($map), PHP_EOL;
    }
}
```

运行 `php check-order.php`。第二行会命中英文表的 `type.int`，优先于自定义的 `default`。

```text
rule.Min orderId 至少为 1
type.int orderId must be an integer
```

业务数组按 PHP 属性名 `orderId` 取值，异常的 `fieldPath` 也是 `orderId`，`methodName` 为 `validate`，`source` 为 `null`。需要执行规则时调用 `OrderChange::validate()`。直接 `new OrderChange($data)` 只做[数据恢复](reference.md#restore)。

<a id="rules"></a>
## 7.5 单独修改文档里的规则说明

在第 6 章的 `make-docs.php` 里，把原来的 `setRuleDescriptions()` 调用替换为下面这段。

```php
$config->setRuleDescriptions(ChineseMap::RULES, [
    'Min' => '输入值不得低于 {min}',
]);
```

运行 `php make-docs.php`，刷新 [接口文档](http://127.0.0.1:9501/api.html)。`detail` 的 `id` 一行应显示“输入值不得低于 1”。再次发送请求，实际错误提示不受影响。

文档优先使用第二个参数里的覆盖项，然后查第一个参数里的语言表。两处都缺少某条内置规则时，这条说明连同“宽松比较”等辅助词一起回退英文。已提供规则模板、只缺个别辅助词时，仅缺失的词用英文。详见[规则说明模板](../rfc/document.md#templates)。

这项设置只改变规则说明。页面按钮、字段描述和手写的 `ApiExample` 保持原文。第 6 章「编号小于 1」的示例用了中文提示，可以在它的 `request` 一行补上语言请求头。如果采用了 7.3 的自定义提示，记得同步修改示例里的 `msg`，然后重新生成文档。

```php
request: new RequestExample(headers: ['X-Language' => 'zh-CN'], query: ['id' => 0]),
```

---

[上一章 · 生成文档与在线调试](document.md) · [教程目录](../../README.md#guide) · [使用手册](reference.md) · [常见问题](faq.md)
