# 第 5 章　登录检查与接口豁免

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

假设查询可以公开访问，修改需要登录。把检查写在控制器的 `#[OnRequest]` 方法里，再单独放行查询接口。这样将来添加其他接口时，默认也会检查登录状态。

## 5.1 添加前置检查

在 `App/HttpController/Order.php` 顶部追加导入。

```php
use EasySwoole\HttpAnnotation\Attributes\OnRequest;
```

在 `Order` 类里加入实例属性和检查方法。这里只用固定字符串演示流程，实际项目请换成自己的会话校验逻辑。

```php
private ?int $userId = null;

#[OnRequest]
protected function checkSession(
    #[Param(from: ParamFrom::HEADER, key: 'X-Demo-Session')] ?string $token = null,
): bool {
    if ($token === 'demo') {
        $this->userId = 7; // 模拟从已验证的会话取得用户 ID
        return true;
    }

    $this->writeJson(401, null, '请先登录');
    return false;
}
```

登录成功后，`update()` 可直接读取 `$this->userId`。每次分发使用独立的控制器实例，跳过登录检查的接口中这个属性仍是 `null`。实际项目中请从验证通过的会话取用户 ID，不要把它声明为客户端可填的 `#[Param]`。调用业务服务时可以[将身份和 DTO 分开传递](../rfc/examples.md#service)。

## 5.2 放行查询接口

把 `detail()` 上面原有的 `#[Api(...)]` **替换**为下面这一行。`update()` 保持不变。

```php
#[Api(ignoreOnRequest: ['checkSession'], description: '查询订单')]
```

## 5.3 对比登录前后的结果

重启服务。先不带凭据请求，再加上请求头。

```bash
curl -i 'http://127.0.0.1:9501/orders/42' \
  -H 'Content-Type: application/json' \
  -d '{"remark":"放前台"}'

curl -i 'http://127.0.0.1:9501/orders/42' \
  -H 'Content-Type: application/json' \
  -H 'X-Demo-Session: demo' \
  -d '{"remark":"放前台"}'
```

第一次返回 401，第二次返回 200。再访问 [GET 查询接口](http://127.0.0.1:9501/order/detail?id=42)，仍然可以直接查询。

## 5.4 理解执行顺序

为什么令 `$token` 默认为 `null`？这样缺少请求头时也能进入 `checkSession()`，由你返回 401。如果改用 `Required`，缺少请求头会在调用方法前触发参数异常，按本例的 `onException()` 返回 422。

多个 `#[OnRequest]` 都要写不同的 `order`，例如先执行 `#[OnRequest(order: 10)]`，再执行 `#[OnRequest(order: 20)]`。跳过当前接口豁免的方法后，依次执行其余检查、控制器原生 `onRequest()`、接口参数绑定和 Action。任一前置检查返回 `false` 就中止后续步骤，响应内容由检查方法负责写入。继承与重写见[多级鉴权示例](../rfc/controller.md#inheritance)。

---

[上一章 · 用 DTO 接收 JSON 和路由参数](dto.md) · [教程目录](../../README.md#guide) · [下一章 · 生成文档与在线调试](document.md)
