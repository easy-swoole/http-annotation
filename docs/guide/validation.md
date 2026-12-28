# 第 3 章　参数校验与错误响应

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

第 2 章的接口已经能读取订单编号。这一章给它加两条规则，要求调用方提供 `id`，且编号至少为 `1`。

## 3.1 声明规则并处理异常

用下面的完整代码替换 `App/HttpController/Order.php`。保留原来的 `server.php`。

```php
<?php
namespace App\HttpController;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup, Param, ParamDoc};
use EasySwoole\HttpAnnotation\Exception\{ParamValidateFail, RequestMethodNotAllow};
use EasySwoole\HttpAnnotation\Language\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\{Min, Required};

#[ApiGroup('订单', description: '查询订单，修改备注和通知设置。')]
final class Order extends AnnotationController
{
    #[Api(description: '查询订单')]
    public function detail(
        #[Param(key: 'id', validate: [new Required(), new Min(1)])]
        #[ParamDoc('订单编号', examples: 42)]
        int $orderId,
    ): void {
        $this->writeJson(200, ['id' => $orderId]);
    }

    protected function onException(\Throwable $error): void
    {
        if ($error instanceof ParamValidateFail) {
            $this->writeJson(422, [
                'field' => $error->fieldPath,
                'reason' => $error->messageKey,
            ], $error->formatMessage(ChineseMap::MESSAGES));
            return;
        }
        if ($error instanceof RequestMethodNotAllow) {
            $this->writeJson(405, null, '请求方法不允许');
            return;
        }
        throw $error;
    }
}
```

- `Required()` 检查是否提交了非 `null` 的值，`Min(1)` 检查数值下限。
- `ParamDoc` 只提供字段说明和示例。请求省略 `id` 时不会自动使用示例值 `42`。
- `onException()` 把参数错误转成 HTTP 422，把请求方法错误转成 HTTP 405。状态码和响应结构由项目决定。

## 3.2 用错误输入验证接口

在服务终端按 `Ctrl+C` 停止，再运行 `php server.php`。在另一个终端故意传入 `id=0`。

```bash
curl -i 'http://127.0.0.1:9501/order/detail?id=0'
```

这次会返回 422，`detail()` 里的业务代码不会执行。

```json
{"code":422,"result":{"field":"id","reason":"rule.Min"},"msg":"id 不能小于 1"}
```

响应中的 `field` 是请求里的字段路径，`reason` 是错误标识。`formatMessage()` 默认返回英文提示，这里传入 `ChineseMap::MESSAGES` 显示中文。前端可以按 `reason` 处理错误，无需解析提示文字。如何切换语言、覆盖提示，见[第 7 章](messages.md)。

| 请求 | 结果 | 原因 |
| --- | --- | --- |
| `GET /order/detail?id=42` | 200 | 从查询串读取 `id`，转成整数，通过最小值检查 |
| `GET /order/detail?orderId=42` | 422，`rule.Required` | 声明了外部键 `id`，不会回退到 PHP 变量名 |
| `GET /order/detail?id=abc` | 422，`type.int` | 无法转成整数，还没执行 `Min` |
| `GET /order/detail?id=0` | 422，`rule.Min` | 整数转换成功，但小于 1 |
| `POST /order/detail?id=42` | 405 | 当前方法只接受 GET |

## 3.3 区分可空、必填和跳过校验

| 写法 | 含义 |
| --- | --- |
| `?string $name = null` | 允许 `null`，省略时默认值为 `null`，仍按声明执行规则 |
| `new Required()` | 必须提交且值不能为 `null`，空串仍可能通过 |
| `new NotEmpty()` | 拒绝 `null`、空串和空数组，允许数字 `0` |
| `new Optional()` | 解析值为 `null` 时跳过当前规则组的校验，仍需满足 PHP 类型要求 |

规则类位于 `EasySwoole\HttpAnnotation\Validator`。可在[验证规则对照表](../rfc/validation.md#rules)查看每条规则的通过和失败样例。

## 3.4 指定参数来源

`Api::allowMethod` 限制 HTTP 请求方法，`Api::paramFrom` 指定当前方法默认从哪里读参数，`Param::from` 可以单独覆盖某个参数的来源。GET 和 HEAD 接口未指定来源时默认读查询串。POST 等其他接口和带参数的 `#[OnRequest]` 需要明确来源。

| 客户端怎么传 | 来源 | 例子 |
| --- | --- | --- |
| URL 问号后面的查询串 | `ParamFrom::GET` | `?page=2` |
| 表单 | `ParamFrom::POST` | `curl -d 'name=Li'` |
| JSON 请求体 | `ParamFrom::JSON` | `{"name":"Li"}` |
| 路由中的一段路径 | `ParamFrom::ROUTE` | `/orders/42` 中的 `42` |
| 请求头或 Cookie | `ParamFrom::HEADER`、`ParamFrom::COOKIE` | `X-Token: demo` |
| 文件上传 | `ParamFrom::FILE` | `curl -F 'bill=@bill.csv'` |
| XML 或完整正文 | `ParamFrom::XML`、`ParamFrom::RAW_POST` | 渠道回调、验签 |

上表中的枚举位于 `EasySwoole\HttpAnnotation\Enum\ParamFrom`。`HEADER`、`ROUTE`、`FILE` 和 `RAW_POST` 需要写在具体字段的 `#[Param(from: ...)]` 上。

`RAW_POST` 读取完整请求体。客户端没有发送正文时，`string $body` 默认收到 `''`。只有配置 `treatAsMissing: ['']`，空正文才会触发字段默认值。验签回调要求正文非空时，用 `#[Param(from: ParamFrom::RAW_POST, validate: [new NotEmpty()])]`。单独使用 `Required` 允许空字符串。

例如 `#[Param(from: [ParamFrom::GET, ParamFrom::POST])]` 先查查询串，缺键才查表单。空串也算已传，命中后即使转换或校验失败也不会改读表单。详细搭配见[参数来源与正文组合](../rfc/sources.md#priority)。

下一章会让同一个 POST 接口同时使用两种来源，从路径读取订单编号，从 JSON 正文读取改动。

---

[上一章 · 第一个 GET 接口](controller.md) · [教程目录](../../README.md#guide) · [下一章 · 用 DTO 接收 JSON 和路由参数](dto.md)
