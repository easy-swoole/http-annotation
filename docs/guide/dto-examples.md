# 同一个 DTO 的三种用法

[返回 README](../../README.md#dto) · [多个根 DTO](#mixed) · [可选对象](#nested) · [多个来源怎么选](#sources) · [嵌套属性与列表](#lists) · [常见错误](#errors)

订单查询的筛选条件可以平铺在请求里，也可以放在 `filter` 对象里，还可以随多条常用查询一起提交。下面复用同一个 `OrderFilter`，看三种请求分别怎样写。

| 业务场景 | 客户端发送的 JSON | 控制器中如何访问 |
| --- | --- | --- |
| 按状态查订单 | `{"status":0}` | `$criteria->status` |
| 可选的筛选条件 | `{"filter":{"status":0}}` | `$criteria?->status` |
| 批量预览常用查询 | `{"views":[{"name":"待支付","filter":{"status":0}}]}` | `$views[0]->filter->status` |

这是[第 5 章](auth.md)之后的选读练习。沿用现有的 `App/HttpController/Order.php`、路由和 `checkSession()`。新增的方法都放进 `Order` 类，保留原有方法。每次修改 PHP 后重启 `php server.php`。可以先完成第一节，再按需往下做。

<a id="mixed"></a>
## 普通形参与多个根 DTO 一起用

**需求**　分页从查询串读取，店铺编号放在请求头，筛选条件和搜索词放在 JSON。分页与筛选条件可以分别传给业务代码。

新建 `App/Dto/OrderPage.php`。

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\Min;

final class OrderPage extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    #[Param(from: ParamFrom::HEADER, key: 'X-Shop', validate: [new Min(1)])]
    public int $shopId;
}
```

新建 `App/Dto/OrderFilter.php`。`status` 为 `0` 表示待支付，`1` 表示已支付，`null` 表示不限。最低金额以分为单位。

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Validator\{InArray, Min, Optional};

final class OrderFilter extends AbstractDto
{
    #[Param(validate: [new Optional(), new InArray([0, 1])])]
    public ?int $status = null;

    #[Param(key: 'min_amount', validate: [new Min(0)])]
    public int $minAmount = 0;
}
```

在 `Order.php` 顶部追加 `use App\Dto\{OrderPage, OrderFilter};`，然后添加方法。

```php
#[Api(HttpMethod::POST, ParamFrom::JSON)]
public function search(
    #[Param(from: ParamFrom::GET)] OrderPage $paging,
    #[Param] OrderFilter $criteria,
    #[Param(key: 'q')] ?string $keyword = null,
): void {
    $this->writeJson(200, [
        'shopId' => $paging->shopId,
        'page' => $paging->page,
        'filter' => $criteria->toArray(),
        'keyword' => $keyword,
    ]);
}
```

```bash
curl 'http://127.0.0.1:9501/order/search?page=2' \
  -H 'X-Demo-Session: demo' -H 'X-Shop: 7' \
  -H 'Content-Type: application/json' \
  -d '{"status":0,"min_amount":"500","q":"茶"}'
```

返回的 `result` 如下。响应里的 `filter` 是 `search()` 自己取的名字，请求中没有这一层。

```json
{"shopId":7,"page":2,"filter":{"status":0,"minAmount":500},"keyword":"茶"}
```

| 字段 | 为什么从这里读 |
| --- | --- |
| `$paging->shopId` | 属性自己指定 `HEADER`，读取 `X-Shop`。查询串的 `shopId` 不会覆盖它 |
| `$paging->page` | 属性没写 `from`，继承根 DTO 形参的 `GET`。省略时为 `1` |
| `$criteria->status`、`$criteria->minAmount` | 属性和根 DTO 形参都没写 `from`，继承接口的 `JSON`。HTTP 用 `min_amount`，`toArray()` 用 PHP 属性名 `minAmount` |
| `$keyword` | 普通形参直接继承接口的 `JSON`，用外部键 `q` 取值 |

根 DTO 只把字段组织到 PHP 对象里。给它写 `from` 会改变这组字段的默认来源，请求中不需要 `paging`、`criteria` 这两个外层键。保留请求头，把 JSON 改为 `{}` 后，这里的 `$criteria` 也会是一个对象，两个属性分别使用 `null` 和 `0`。

<a id="nested"></a>
## 用 `key` 接收可选的嵌套对象

**需求**　同样的筛选条件改为放在 `filter` 下。没传对象时希望得到 `null`。增加下面的方法，复用上面的 `OrderFilter`。

```php
#[Api(HttpMethod::POST, ParamFrom::JSON)]
public function searchByFilter(
    #[Param(from: [ParamFrom::GET, ParamFrom::JSON], key: 'filter')]
    ?OrderFilter $criteria = null,
): void {
    $this->writeJson(200, $criteria?->toArray());
}
```

```bash
curl 'http://127.0.0.1:9501/order/searchByFilter' \
  -H 'X-Demo-Session: demo' -H 'Content-Type: application/json' \
  -d '{"filter":{"status":0,"min_amount":500}}'
```

`filter` 整体取自第一个有这个键的来源。可用下表替换查询串和正文，看看 `result` 如何变化。

| 查询串 | JSON 正文 | 结果 |
| --- | --- | --- |
| 无 | `{"filter":{"status":0,"min_amount":500}}` | `{"status":0,"minAmount":500}` |
| 无 | `{}`、`{"filter":null}` 或 `{"status":0}` | `null`，顶层 `status` 不属于 `filter` |
| 无 | `{"filter":{}}` | `{"status":null,"minAmount":0}`，已提交对象，使用子字段默认值 |
| `?filter%5Bstatus%5D=1` | `{"filter":{"min_amount":500}}` | `{"status":1,"minAmount":0}`，查询串已有 `filter[status]`，不会再从 JSON 补金额 |
| 无 | `{"filter":{"status":9}}` | HTTP 422，`result.field` 为 `filter.status`，`reason` 为 `rule.InArray` |

如果只接受 JSON，可以简写成 `#[Param(key: 'filter')] ?OrderFilter $criteria = null`。如果客户端必须提交对象，在该字段上加 `validate: [new Required()]`（第 3 章已导入 `Required`）。`Required` 会拒绝缺键和 `null`，允许空对象。需要限制对象内容时，在子字段上写规则。

<a id="sources"></a>
### 同时从查询串和 JSON 读取时，逐字段选还是整个对象选？

把 `search()` 里的 `#[Param] OrderFilter $criteria` 换成 `#[Param(from: [ParamFrom::GET, ParamFrom::JSON])] OrderFilter $criteria`。重启服务，保留上面的请求头，比较两个方法。

| 方法 | 查询串 | JSON 正文 | 实际得到的 `$criteria->toArray()` |
| --- | --- | --- | --- |
| `search`，根 DTO | `?status=1` | `{"status":0,"min_amount":500}` | `{"status":1,"minAmount":500}` |
| `searchByFilter`，指定 `key: 'filter'` | `?filter%5Bstatus%5D=1` | `{"filter":{"status":0,"min_amount":500}}` | `{"status":1,"minAmount":0}` |

根 DTO 的每个属性分别找来源，`status` 命中 GET，`min_amount` 命中 JSON。嵌套对象只查找一次 `filter`，命中 GET 后，缺少的 `min_amount` 使用子字段默认值。测试完成后可把 `search()` 改回原样。

如果要**分别保留两份输入**，可以把同一个类用作两个根 DTO。给 `Order` 添加下面的方法。用 `FILTER_PROVIDED` 分别导出两份输入中实际提交的字段。

```php
#[Api(HttpMethod::POST, ParamFrom::JSON)]
public function compareFilters(
    #[Param(from: ParamFrom::GET)] OrderFilter $query,
    #[Param] OrderFilter $body,
): void {
    $this->writeJson(200, [
        'query' => $query->toArray(OrderFilter::FILTER_PROVIDED),
        'body' => $body->toArray(OrderFilter::FILTER_PROVIDED),
    ]);
}
```

带上 `X-Demo-Session: demo`，向 `POST /order/compareFilters?status=1` 提交 JSON `{"status":0,"min_amount":500}`，得到 `result` 为 `{"query":{"status":1},"body":{"status":0,"minAmount":500}}`。两份字段名虽然相同，但分别从 GET 和 JSON 取值。

<a id="lists"></a>
## 接收 DTO 列表，给每一项绑定子对象

**需求**　用户批量保存常用查询。每条记录有名字和筛选条件，省略条件代表不限。先预览解析结果。

新建 `App/Dto/SavedSearch.php`。注意这里的 `$filter` 是 **DTO 属性**，省略 `key` 就用属性名 `filter` 读取嵌套对象。

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;

final class SavedSearch extends AbstractDto
{
    #[Param(validate: [new NotEmpty()])]
    public string $name;

    #[Param]
    public OrderFilter $filter;
}
```

在 `Order.php` 顶部再追加 `use App\Dto\SavedSearch;` 和 `use EasySwoole\HttpAnnotation\Attributes\ListItems;`，添加下面的方法。

```php
#[Api(HttpMethod::POST, ParamFrom::JSON)]
public function previewViews(
    #[Param] #[ListItems(SavedSearch::class)] array $views,
): void {
    $result = [];
    foreach ($views as $view) {
        $result[] = [
            'name' => $view->name,
            'status' => $view->filter->status,
            'provided' => $view->hasProvided('filter'),
        ];
    }
    $this->writeJson(200, $result);
}
```

```bash
curl 'http://127.0.0.1:9501/order/previewViews' \
  -H 'X-Demo-Session: demo' -H 'Content-Type: application/json' \
  -d '{"views":[{"name":"全部"},{"name":"待支付","filter":{"status":"0"}}]}'
```

返回的 `result` 如下。

```json
[{"name":"全部","status":null,"provided":false},{"name":"待支付","status":0,"provided":true}]
```

第一条省略 `filter`。由于属性不可空，组件按空对象创建独立的 `OrderFilter`，子字段仍需通过校验。此时 `hasProvided('filter')` 为 `false`，`toArray(SavedSearch::FILTER_PROVIDED)` 只含 `name`。显式传 `"filter":{}` 时，`provided` 为 `true`。

把第二条的 `"0"` 改成 `"9"`，得到 HTTP 422，字段路径为 `views[1].filter.status`。把第二条的 `filter` 改成 `null`，在 `views[1].filter` 报 `field.null`。只有缺键才会触发这里的自动创建。

<a id="errors"></a>
## 声明限制与复用

| 想做的事 | 写法与限制 |
| --- | --- |
| 用 DTO 接收顶层参数 | 每个形参都要加 `#[Param]`。根 DTO 必须是具体、非可空的 `AbstractDto` 子类，不能给形参设默认值。根 DTO 形参只可配置 `from`，把规则、预处理和 `ParamDoc` 写在属性上。`HEADER`、`ROUTE`、`FILE`、`RAW_POST` 只可在具体字段上指定 |
| 给不同字段指定来源 | 根 DTO 的各属性可以各自指定 `from`。嵌套对象和列表中的 DTO 只能读取当前对象，子字段声明 `from` 会在扫描时失败。例如 `OrderPage` 中的 `shopId` 指定了请求头，因此不能把它直接用作嵌套对象 |
| 在多个根 DTO 中使用同名字段 | 同一方法展开后，同一来源的同一位置不能重复读取。`GET.id` 和 `JSON.id` 可以并存。普通形参与根 DTO、不同根 DTO 之间不能互相引用校验字段 |
| 让查询和更新接口复用编号 | [继承或 Trait](../rfc/dto.md#inheritance) 保留属性所在层级。例如父类从 GET 读 `passageId`，子类从表单读 `content`，请求无需新增外层对象 |

完成[第 6 章](document.md)后运行 `php make-docs.php`。`search` 的表中可看到 `page`、`X-Shop`、`status`、`min_amount` 和 `q`。`searchByFilter` 显示 `filter.status`，`previewViews` 显示 `views[].filter.status`。这些接口还会显示 `checkSession` 声明的请求头。

[返回使用手册](reference.md) · [DTO 绑定与校验](../rfc/controller.md#signature) · [非 HTTP 校验与恢复](reference.md#restore)
