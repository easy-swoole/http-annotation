# 第 4 章　用 DTO 接收 JSON 和路由参数

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

订单编号放在路径里，备注和通知开关放在请求体里。我们先做一个预览接口，原样返回准备写入数据库的改动，方便判断哪些字段会被更新。

```http
POST /orders/42 HTTP/1.1
Content-Type: application/json

{"remark":"","notify":0}
```

本章新建 `App/Dto/OrderChange.php` 和 `App/HttpController/Router.php`，再给上一章的 `Order` 控制器添加 `update()`。

## 4.1 定义请求 DTO

字段少时直接写在方法参数上最方便。这里需要把多个字段一起传给业务层，改用 DTO（数据传输对象）。新建 `App/Dto/OrderChange.php`。

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\{Param, ParamDoc};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\{InArray, Min, Optional};

final class OrderChange extends AbstractDto
{
    #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
    #[ParamDoc('订单编号', examples: 42)]
    public int $orderId;

    #[Param(treatAsNull: [''])]
    #[ParamDoc('订单备注，空串表示清空')]
    public ?string $remark = null;

    #[Param(treatAsMissing: [null], validate: [new Optional(), new InArray([0, 1])])]
    #[ParamDoc('发送通知，0 关闭，1 开启')]
    public ?int $notify = null;
}
```

只有标注 `#[Param]` 的属性参与绑定。`orderId` 单独指定了路径来源，其余两个属性沿用接口的默认来源。这里有意让它们对空值作不同处理。

- `remark` 用 `treatAsNull` 把空串转成 `null`，保留用户清空备注的意图。
- `notify` 用 `treatAsMissing` 把 `null` 当作没传，忽略本次修改。`0` 是有效值，不能丢掉。

## 4.2 注册路由

新建 `App/HttpController/Router.php`。HTTP 组件会加载这个路由类，把 `POST /orders/42` 分发给 `Order::update()`，并将路径中的数字保存为路由参数 `id`。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->post('/orders/{id:\d+}', '/order/update');
    }
}
```

请求 `POST /orders/42?id=7` 时，控制器里调用 `$this->request()->getRouteParam('id')` 会得到路径中的字符串 `'42'`。注解从同一份路由参数读取并转换，`$input->orderId` 得到整数 `42`。查询串里的 `id=7` 不会覆盖路径参数。

## 4.3 在控制器接收 DTO

打开之前的 `App/HttpController/Order.php`，在文件顶部其他 `use` 旁边追加两行。

```php
use App\Dto\OrderChange;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom};
```

在 `Order` 类内部、`onException()` 前面加入以下方法，保留原有的 `detail()`。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON, description: '预览订单修改')]
public function update(#[Param] OrderChange $input): void
{
    $changes = $input->toArray(OrderChange::FILTER_PROVIDED, only: ['remark', 'notify']);
    $this->writeJson(200, ['id' => $input->orderId, 'changes' => $changes]);
}
```

这里的 `#[Param] OrderChange $input` 是**根 DTO**，各属性直接读取顶层字段。请求里不用再包一层 `input`。要接收 `{"address":{"city":"杭州"}}`，可在方法上写 `#[Param(key: 'address')] AddressDto $address`，也可以在根 DTO 中写 `#[Param] public AddressDto $address;`。普通形参和多个根 DTO 可以并列，见[根 DTO 与嵌套 DTO](../rfc/controller.md#signature)。

`FILTER_PROVIDED` 只导出这次实际提交的字段，`only` 再限定允许修改的属性名。这样订单编号只用于定位订单，不会混进更新数据。

## 4.4 验证哪些字段会被更新

重启服务，执行以下命令。`curl -d` 默认发送 POST 请求。

```bash
curl -i 'http://127.0.0.1:9501/orders/42' \
  -H 'Content-Type: application/json' \
  -d '{"remark":"","notify":0}'
```

```json
{"code":200,"result":{"id":42,"changes":{"remark":null,"notify":0}},"msg":null}
```

换掉 `-d` 后面的 JSON，再看 `result.changes`。

| 请求正文 | 结果 |
| --- | --- |
| `{"remark":"放前台"}` | `{"remark":"放前台"}`，通知设置不变 |
| `{"remark":null,"notify":null}` | `{"remark":null}`，只清空备注 |
| `{"notify":"0"}` | `{"notify":0}`，先转整数再校验 |
| `{}` | `[]`，没有要修改的字段，PHP 空数组编码成 `[]` |
| `{"notify":2}` | HTTP 422，`notify` 未通过 `rule.InArray` |

队列任务和数据库记录也能复用这个类，见[在 HTTP 之外使用 DTO](reference.md#restore)。

---

[上一章 · 参数校验与错误响应](validation.md) · [教程目录](../../README.md#guide) · [下一章 · 登录检查与接口豁免](auth.md)
