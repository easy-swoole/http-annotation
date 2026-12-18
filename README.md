# HttpAnnotation

EasySwoole HTTP 控制器的 PHP 原生属性组件。通过 `#[Api]`、`Param` 等定义请求方法、参数来源、类型转换、校验规则及接口说明，并生成支持在线试运行的独立 HTML 文档。

## 安装与环境

```bash
composer require easyswoole/http-annotation
```

需要 PHP **8.1 或以上**，以及 JSON、mbstring、DOM、SimpleXML、libxml 扩展。HTTP 处理依赖 `easyswoole/http` 3.x；运行下面的 Swoole 服务示例还需要实际安装 Swoole 扩展，IDE helper 不提供运行能力。

## 升级兼容性说明

- `Param`、`ObjectParam` 和 `ListParam` 的默认值仅允许标量、`null` 和不含对象或引用的纯数据数组。原先使用枚举实例作为默认值的接口，请改用接口约定的整数或字符串，例如将 `OrderStatus::PAID` 改为对应的标量值。
- 请求 DTO 的 `ObjectParam` 属性必须与对象或数组模式匹配。`ListParam` 属性必须声明为 `array` 或 `?array`。原有的 `mixed`、`iterable`、`array|int` 和未标注类型的列表属性需要迁移。读取 DTO 定义时会检查这些声明，生成接口文档时也会检查。
- `ObjectParam` 和 `ListParam` 跳过结构校验后，显式输入若无法写入 DTO 数组属性，会抛出带字段路径的 `ParamValidateFail`。原先通过 `0` 或空字符串表示无列表的接口，可以改用 `?array` 配合 `Optional` 接收 `null`，或按业务约定传入 `[]`。
- `ObjectParam(asArray: true)` 执行结构校验时不再直接放行 DTO 实例。使用 DI 或 Context 注入时，请提供数组，或使用对象模式接收实例。

## 定义控制器

控制器继承 `AnnotationController`。`ApiGroup` 定义文档分组，公开的非静态方法通过 `Api` 定义接口。

例如将下面的控制器保存为 `App/HttpController/Common/Message.php`，并在业务项目的 Composer 中配置 `App\` 自动加载。

```php
<?php

namespace App\HttpController\Common;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Validator\IsFile;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Required;

#[ApiGroup(groupName: 'Common.Message', description: '消息接口')]
class Message extends AnnotationController
{
    #[Api(
        allowMethod: HttpMethod::GET,
        requestParam: [
            new Param(name: 'page', from: ParamFrom::GET, type: ParamType::INT, value: 1),
        ],
        description: '分页读取消息'
    )]
    public function list(int $page)
    {
        $this->writeJson(200, ['page' => $page]);
    }

    #[Api(
        allowMethod: HttpMethod::POST,
        requestParam: [
            new Param(
                name: 'msgId',
                from: ParamFrom::JSON,
                type: ParamType::STRING,
                validate: [new Required(), new NotEmpty()]
            ),
            new Param(name: 'testHeader', from: ParamFrom::HEADER),
        ],
        description: '根据消息 ID 读取详情'
    )]
    public function detail(string $msgId, string $testHeader)
    {
        $this->writeJson(200, ['msgId' => $msgId, 'testHeader' => $testHeader]);
    }

    #[Api(
        allowMethod: HttpMethod::POST,
        requestParam: [
            new Param(
                name: 'userThumb',
                from: ParamFrom::FILE,
                type: ParamType::FILE,
                validate: [new Required(), new IsFile()]
            ),
        ]
    )]
    public function update(array $data)
    {
        // $data['userThumb'] 是上传文件对象，由业务代码处理保存。
        $this->writeJson(200, ['received' => isset($data['userThumb'])]);
    }
}
```

普通方法优先按形参名称绑定最终参数定义（包含公共参数和 action 参数）。只有一个 `array` 或 `?array` 形参且不存在同名最终定义时，组件才将接口的 `requestParam` 打包成数组传入。此收集模式只收集接口参数；公共参数可在 `onRequest` 中接收。

例如定义 `new Param('ids', type: null)` 时，`batch(array $ids)` 接收该字段自身的数组值，如 `[1, 2]`；而 `batch(array $data)` 在没有 `data` 参数定义时接收 `['ids' => [1, 2]]`。判断依据是是否存在定义，而不是本次请求是否传入；同名字段缺失时仍按定义的默认值绑定。已有收集形参与字段同名的接口需要调整形参名，以免改变接收结构。

## 在控制器命名空间下注册路由

路由使用 `easyswoole/http` 的 `AbstractRouter`。将 `Router.php` 放在控制器根目录，例如 `App/HttpController/Router.php`，命名空间必须与 Dispatcher 的控制器命名空间一致：

```php
<?php

namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\AbstractRouter;
use FastRoute\RouteCollector;

class Router extends AbstractRouter
{
    public function initialize(RouteCollector $routeCollector)
    {
        // 按原始 URL 路径匹配，使路由定义中的前导斜杠和路径保持一致。
        $this->setPathInfoMode(false);

        $routeCollector->addRoute('GET', '/api/messages', '/Common/Message/list');
        $routeCollector->addRoute('POST', '/api/messages/detail', '/Common/Message/detail');
        $routeCollector->addRoute('POST', '/api/profile/upload', '/Common/Message/update');
    }
}
```

服务启动时配置控制器命名空间：

```php
use EasySwoole\Http\Dispatcher;

$dispatcher = new Dispatcher();
$dispatcher->setNamespacePrefix('App\\HttpController');
```

Dispatcher 在首次分发请求时自动查找 `App\HttpController\Router` 并调用 `initialize()`，不需要手动实例化 Router。业务项目须配置 `App\` 的 Composer 自动加载。

`addRoute()` 的第三个参数是相对于控制器根命名空间的“控制器路径/action”，例如 `/Common/Message/list` 会调用 `App\HttpController\Common\Message::list()`。它不是完整 PHP 类名。请求方法须与对应 `Api::allowMethod` 一致，路由映射不会绕过参数校验或改变参数来源。

默认未命中自定义路由时仍会尝试按控制器路径分发。若只允许已注册的路由，可在 `initialize()` 中调用 `$this->setGlobalMode(true)`；未命中的请求将不再回退到控制器路径分发。

路由需要如上显式注册。文档生成器不会读取自定义 Router 的映射，生产文档中的请求地址需与实际路由保持一致。

### pathInfo 模式与原始路径

`setPathInfoMode(true)` 为默认值，匹配前会通过 `UrlParser::pathInfo()` 处理路径：去掉文件扩展名，并将末尾名称为 `index` 的文件折叠到父路径。`setPathInfoMode(false)` 则使用 URI 的原始路径匹配，保留扩展名。两种模式都不包含查询字符串。

| 请求 URL | 开启 pathInfo 时用于匹配的路径 | 关闭 pathInfo 时用于匹配的路径 |
| --- | --- | --- |
| `/res/example.txt` | `/res/example` | `/res/example.txt` |
| `/res/example.html?version=1` | `/res/example` | `/res/example.html` |
| `/res/index.html` | `/res` | `/res/index.html` |
| `/Common/Message/list` | `/Common/Message/list` | `/Common/Message/list` |

因此，要区分 `.txt` 和 `.html`，需要关闭 pathInfo。此开关只决定路由匹配使用的路径；后续控制器路径分发仍会进行 pathInfo 处理。

### 正则匹配文件路径并在回调中响应

FastRoute 使用 `{参数名:正则}` 定义路径参数，不需要加 `^`、`$` 或正则分隔符。正则内部需要分组时使用非捕获组 `(?:...)`。下面的路由匹配 `/res/example.txt`、`/res/example.html`，文件名允许字母、数字、下划线和连字符：

```php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\AbstractRouter;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use FastRoute\RouteCollector;

class Router extends AbstractRouter
{
    public function initialize(RouteCollector $routeCollector)
    {
        $this->setPathInfoMode(false);
        // 将匹配的 name、ext 注入 GET 参数；同名路由参数优先于原查询参数。
        $this->parseParams(self::PARSE_PARAMS_IN_GET);

        $routeCollector->addRoute(
            'GET',
            '/res/{name:[a-zA-Z0-9_-]+}.{ext:txt|html}',
            function (Request $request, Response $response) {
                $params = $request->getQueryParams();
                $name = $params['name'];
                $ext = $params['ext'];

                $response->withStatus(200);
                if ($ext === 'html') {
                    $response->withHeader('Content-Type', 'text/html; charset=utf-8');
                    $response->write('<p>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</p>');
                } else {
                    $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
                    $response->write('资源名称：' . $name);
                }

                // 已处理请求，终止 Dispatcher 的后续控制器分发。
                return false;
            }
        );
    }
}
```

回调仅接收 `Request`、`Response`，没有第三个路径参数数组。默认路径参数保存在协程上下文；上述示例通过 `parseParams()` 改为注入 GET，控制器也可使用 `ParamFrom::GET` 读取。`write()`、`withStatus()`、`withHeader()` 设置响应，服务入口在 `dispatch()` 返回后仍按启动示例调用 `$responsePsr->__response()` 输出响应。

### 默认从 Context 读取路由参数

未调用 `parseParams()` 修改注入方式时，默认使用 `AbstractRouter::PARSE_PARAMS_IN_CONTEXT`。匹配成功后，所有路径参数以一个数组存入当前协程 Context，键为 `AbstractRouter::PARSE_PARAMS_CONTEXT_KEY`，不会自动加入 GET 或 POST 参数。

例如沿用 `/res/{name:[a-zA-Z0-9_-]+}.{ext:txt|html}`，去掉上例的 `$this->parseParams(self::PARSE_PARAMS_IN_GET)`，在路由回调或后续控制器 action 中读取：

```php
use EasySwoole\Component\Context\ContextManager;
use EasySwoole\Http\AbstractInterface\AbstractRouter;

$routeParams = ContextManager::getInstance()->get(AbstractRouter::PARSE_PARAMS_CONTEXT_KEY) ?? [];
$name = $routeParams['name'] ?? null;
$ext = $routeParams['ext'] ?? null;

// 请求 /res/example.html 时：
// $routeParams 为 ['name' => 'example', 'ext' => 'html']。
```

读取应在当前请求处理的协程内完成。未匹配路由或没有该 Context 数据时，上述写法返回空数组。`ParamFrom::CONTEXT` 按参数名称读取 Context 的顶层键，不会自动从 `PARSE_PARAMS_CONTEXT_KEY` 数组中取同名字段；需要通过上述方式读取，或改用 `parseParams(AbstractRouter::PARSE_PARAMS_IN_GET)` 将路径参数注入 GET。

### 回调如何拦截或继续分发

`addRoute()` 的第三个参数可以是闭包、可调用对象或其他合法 callable。Dispatcher 根据回调返回值决定下一步：

| 回调返回值 | 后续行为 |
| --- | --- |
| `false` | 立即结束分发，适合已响应或鉴权失败的请求 |
| 控制器路径字符串，例如 `'/Common/Message/list'` | 转交指定控制器 action，即使开启全局模式也会继续 |
| `true`、`null` 或其他非字符串、非 false 值 | 非全局模式下继续按原请求路径分发；全局模式下结束分发 |

例如，在 `initialize()` 中注册一个鉴权回调，失败时响应并拦截，通过时转交控制器：

```php
$routeCollector->addRoute('GET', '/api/messages', function (Request $request, Response $response) {
    // 示例条件；实际项目应替换为自己的鉴权逻辑。
    if ($request->getHeaderLine('Authorization') === '') {
        $response->withStatus(401);
        $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        $response->write(json_encode(['message' => '请先登录'], JSON_UNESCAPED_UNICODE));
        return false;
    }

    return '/Common/Message/list';
});
```

如果回调只做日志记录，并希望继续按原控制器路径分发，可注册原路径 `/Common/Message/list`，处理完返回 `true`，同时保持 `setGlobalMode(false)`。继续分发表示进入控制器处理，不会继续执行其他路由；FastRoute 每次请求只选择一个匹配结果。回调抛出异常时，Dispatcher 调用异常处理并终止后续分发。

## 请求方法、Content-Type 与参数来源

`Api::allowMethod` 为单个 `HttpMethod` 枚举，默认 `GET`，不接受方法数组。控制器按枚举名称严格匹配请求方法，区分大小写。`Api::$acceptContentType` 无需在构造参数中手动指定，会根据 action 和生效的公共参数自动推导，供文档展示与“立即尝试”使用。

| 请求体参数来源 | 自动推导的 `acceptContentType` | 说明 |
| --- | --- | --- |
| 无请求体来源（或 `GET`/`HEAD`） | `null` | `GET`/`HEAD` 禁止任何请求体来源 |
| 仅 `POST` | `FORM_URLENCODED` | 表单字段 |
| 包含 `FILE`（或 `POST` + `FILE`） | `FORM_DATA` | 含文件上传表单 |
| `JSON` | `JSON` | JSON 请求体 |
| `XML` | `XML` | XML 请求体 |
| `RAW_POST` | `RAW` | 原始请求体 |

`GET`、`HEADER`、`COOKIE`、`DI`、`CONTEXT` 不属于请求体来源，可与请求体参数一起使用。构造 `Api` 时检查 action 自身，扫描控制器时再检查继承、同名覆盖和 `ignoreAction` 处理后生效的公共参数。例如 POST 接口只有公共 JSON 字段时会推导出 `JSON`，若 action 另有表单字段则抛出 `Exception\Annotation`。

特别注意：

- `Param::from` 默认是 `[ParamFrom::GET]`。需要从请求体取值时显式指定来源，如 `from: ParamFrom::JSON`、`from: ParamFrom::POST`、`from: ParamFrom::FILE`。
- `from` 可以是单个枚举或数组。数组不能为空，每一项都必须合规；不能把不合规来源当作“备用来源”。读取时按数组顺序选择第一个命中的来源。
- `requestParam` 必须由 `Param`（或其子类 `ObjectParam`/`ListParam`）对象组成，同一接口内不允许重复参数名称。
- 这里校验的是 **Api 定义**。当前控制器运行时会检查 HTTP 方法，但没有单独核验实际请求的 `Content-Type` Header。需要严格限制实际请求头时，应在业务层增加检查。
- `GET` 和 `HEAD` 接口的 action 参数和生效的 `onRequest` 公共参数均可使用 `GET`、`HEADER`、`COOKIE`、`DI`、`CONTEXT`。例如公共 `token` 可以只从 `HEADER` 读取，无需额外声明 `GET`。
- 扫描控制器时，公共参数只要包含请求体来源（如 `[ParamFrom::GET, ParamFrom::POST]`），就不能用于 `GET` 或 `HEAD`。共用控制器时，可在对应 action 中用同名参数覆盖公共定义，或用公共参数的 `ignoreAction` 排除该 action。

## Param 常用配置

| 属性 | 用途与默认值 |
| --- | --- |
| `name` | 参数名，用于取值和方法形参匹配 |
| `from` | 参数来源数组，默认 `[ParamFrom::GET]`，兼容单个枚举 |
| `type` | 默认 `ParamType::STRING`；设置为 `null` 可保留原值 |
| `value` | 未取到参数时的默认值，默认 `null`。仅允许标量、`null` 和由它们组成的数组 |
| `validate` | 校验器对象数组，默认空数组 |
| `description` | 普通字符串或 `Text`；参数说明不接受 `Markdown` |
| `deprecated` | 标记废弃，文档显示“已废弃”，不会禁止调用 |
| `ignoreAction` | 忽略该参数的 action 名称列表 |
| `ignorePassArgWhenNotSet` | 单数组形参模式中，未传入时不加入参数数组 |

完整的验证器参数、规则行为和使用示例见 [验证器使用指南](Validate.md)。

`IsUrl(allowProtocols: ['http', 'https'])` 可限制 URL 协议；`IsIp(mode: 'IPV4')` 或 `IsIp(mode: 'IPV6')` 可限制 IP 版本。这两个规则的校验配置参数位于首位，`errorMsg` 位于最后；默认分别不额外限制协议、允许 IPv4/IPv6。

支持 STRING、INT、FLOAT、BOOLEAN、ARRAY、OBJECT、FILE、NULL_WHILE_EMPTY 类型。转换发生在校验前，转换本身不是合法性校验，必要时仍需配置校验器。

类型转换采用“合法则转换，不合法保留原值”的方式，不因不符合转换规则而抛出异常，也不会改变 `hasSet()`。例如 INT 的 `'abc'` 保持原样，再由 `Integer()` 校验失败；不能仅靠声明 `type` 保证最终值类型，否则独立的强类型 action 形参仍可能触发类型错误。

| 类型 | 可转换输入 | 其他输入 |
| --- | --- | --- |
| INT | 整数或通过 `FILTER_VALIDATE_INT` 的字符串（含范围检查） | 保留原值，不截断小数；前导零字符串如 `'01'` 也保留原值 |
| FLOAT | 通过 `FILTER_VALIDATE_FLOAT` 的有限数值或数值字符串 | 保留原值，不将非法文本转为 0，不截取数字前缀 |
| BOOLEAN | `true`、`false`、整数 0/1、字符串 `'0'`/`'1'`/`'true'`/`'false'`（英文忽略大小写） | 保留原值，空字符串、`'yes'`、浮点数等不转换 |
| STRING | 字符串、整数、有限浮点数、布尔值 | 数组、对象和非有限浮点数保留原值 |
| ARRAY、OBJECT | 不转换 | 保留原值，配合 `ListParam`/`ObjectParam` 或 `IsList`/`IsObject` 校验 |
| NULL_WHILE_EMPTY | 按下文约定转换空值 | 非空值保留原值 |
| FILE | 不转换 | 保留原值 |

INT、BOOLEAN、FLOAT 可分别配合 `Integer()`、`IsBool()`、`IsFloat()` 判断合法性；验证器仍按各自既有规则检查转换后的值。此调整不会让自定义规则或跨字段规则改为读取原始值。

### 未传参数与空值转换

`Param::value` 始终保存声明的默认值，请求取值及类型转换不会覆盖它。解析结果通过 `parsedValue()` 获取，是否实际取到参数通过 `hasSet()` 判断；解析结果在当前实例中缓存，克隆 `Param` 会清除解析状态并保留默认值，供新请求重新解析。

`ignorePassArgWhenNotSet: true` 在 action 顶层绑定中，只对**单个数组形参收集全部接口参数，且该形参没有同名最终参数定义**的情况生效。没有取到参数（`hasSet() === false`）时，不将该参数加入传给 action 的数组。按名称绑定单个字段时不应用此选项，即使该字段自身是数组。嵌套字段的省略规则见[嵌套对象的默认值与跳过规则](#嵌套对象的默认值与跳过规则)。它不跳过参数校验，因此配置 `Required` 等规则时，未传参数仍可能校验失败。

GET、POST、JSON 字段通过 `isset` 判断是否存在，未传字段和显式传入 `null` 均视为未设置；空字符串 `''`、整数 `0`、字符串 `'0'`、`false` 则视为已设置，仍会传入。声明了默认 `value` 也不会改变 `hasSet()`，未设置时仍会省略该参数。

`type: ParamType::NULL_WHILE_EMPTY` 只将空字符串、空数组和 `null` 转换为 `null`，保留零值和布尔值：

| 原始值 | 转换后的值 |
| --- | --- |
| `null`、`''`、`[]` | `null` |
| 整数 `0`、浮点 `0.0`、字符串 `'0'`、`false` | 保留原值和类型 |
| 空格字符串 `' '`、其他非空值 | 保留原值和类型 |

转换不会改变是否已设置参数。组合使用这两个选项时，**已传入的空字符串会转为 `null`，但不会从参数数组中省略**。

例如，定义一个可选的请求限制周期参数，action 使用数组接收参数：

```php
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Validator\Optional;

#[Api(requestParam: [
    new Param(
        name: 'queryLimitPeriod',
        from: [ParamFrom::GET],
        validate: [new Optional()],
        description: '请求限制周期，单位秒',
        type: ParamType::NULL_WHILE_EMPTY,
        ignorePassArgWhenNotSet: true,
    ),
])]
public function updateLimit(array $params): void
{
    // 未传参数：$params 为 []。
    // 传入 queryLimitPeriod=''：$params 为 ['queryLimitPeriod' => null]。
}
```

下面对比上述配置中 `ignorePassArgWhenNotSet` 开启和关闭时的结果。默认值为 `null`；GET、POST、JSON 字段的是否设置判断规则相同，表格假设参数校验通过：

| 请求中的 `queryLimitPeriod` | `hasSet()` | 解析后的值 | `ignorePassArgWhenNotSet: true` 的 action 数组 | `ignorePassArgWhenNotSet: false` 的 action 数组 |
| --- | --- | --- | --- | --- |
| 未传入 | `false` | `null`（不做类型转换） | `[]`，不包含该字段 | `['queryLimitPeriod' => null]` |
| 显式传入 `null` | `false` | `null`（不做类型转换） | `[]`，不包含该字段 | `['queryLimitPeriod' => null]` |
| 空字符串 `''` | `true` | `null` | `['queryLimitPeriod' => null]` | `['queryLimitPeriod' => null]` |
| 空数组 `[]` | `true` | `null` | `['queryLimitPeriod' => null]` | `['queryLimitPeriod' => null]` |
| `false` | `true` | `false` | `['queryLimitPeriod' => false]` | `['queryLimitPeriod' => false]` |
| 浮点数 `0.0` | `true` | `0.0` | `['queryLimitPeriod' => 0.0]` | `['queryLimitPeriod' => 0.0]` |
| 整数 `0` | `true` | 整数 `0` | `['queryLimitPeriod' => 0]` | `['queryLimitPeriod' => 0]` |
| 字符串 `'0'` | `true` | 字符串 `'0'` | `['queryLimitPeriod' => '0']` | `['queryLimitPeriod' => '0']` |
| 空格字符串 `' '` | `true` | 字符串 `' '` | `['queryLimitPeriod' => ' ']` | `['queryLimitPeriod' => ' ']` |
| 非空字符串 `'30'` | `true` | 字符串 `'30'` | `['queryLimitPeriod' => '30']` | `['queryLimitPeriod' => '30']` |

`ignorePassArgWhenNotSet` 判断的是是否取到参数，不是解析结果是否为 `null`。`NULL_WHILE_EMPTY` 只转换空值，不将非空数字字符串转换为整数。

```php
#[Api(requestParam: [
    new Param(
        name: 'remark',
        from: [ParamFrom::GET],
        type: ParamType::NULL_WHILE_EMPTY,
        ignorePassArgWhenNotSet: true
    ),
])]
public function update(array $params): void
{
    // 未传 remark 或传入 null：$params 中没有 remark。
    // 传入 remark=''：$params 为 ['remark' => null]。
    // 传入 remark='0'：$params 为 ['remark' => '0']。
}
```


- 上传文件同时配置 `from: ParamFrom::FILE` 和 `type: ParamType::FILE`，避免默认字符串转换影响文件对象。
- 未从声明来源取到参数时，不做类型转换，`value` 默认值原样保留；只有实际取到的值才按 `type` 转换。文档默认值列展示声明时的原值，保留 `0`、`false`、空字符串，`null` 显示为 `-`。
- `Required` 检查是否设置参数，`NotEmpty` 检查值是否为空，两者含义不同。Header 参数还应根据需要使用 `NotEmpty`，缺失请求头不会标记为已设置。
- `RequiredIf`、`RequiredWith`、`RequiredWithout` 支持条件必填；同一参数的 `Optional*`（包括 `IgnoreValidatorWhenEmpty`）与 `Required*`、`NotEmpty` 互斥，同时定义会直接抛出配置异常。
- `Optional` 在参数未设置且解析值为 `null` 时跳过校验。未传参数不会触发 `STRING` 转换，无需特意设置 `type: null`。
- BOOLEAN 仅转换明确的布尔表示：字符串 `'false'` 转为 `false`，`'true'` 转为 `true`；不识别的输入保留原值，建议搭配 `IsBool()`。
- JSON 参数按字段名从请求体解码结果取值；XML 参数从根节点的直接子节点取值；RAW_POST 返回整个请求体。
- `ArgContext` 按协程 ID 和格式缓存命名参数使用的 JSON/XML 解码结果。根参数会复用公共参数已读取的结果，只有根参数读取请求体时不额外缓存。每个使用缓存的协程只注册一次 `defer`，结束时清理缓存。约定一个请求对应一个协程，请求体在首次解析后不再修改。子协程拥有独立缓存，协程外解析不缓存。
- XML 解析禁用网络访问，不接受带有 DTD 声明的文档。注释或 CDATA 中的 `<!DOCTYPE` 文本不触发此限制。JSON/XML 格式错误或 XML 含 DTD 时，命名参数按当前来源未取到字段处理，可继续尝试其他来源。需要拒绝整个非法请求体时请使用根参数。

内置校验器位于 `src/Validator`，包括必填、长度、数值、日期、邮箱、文件和字段比较等。控制器在公共参数和 action 参数校验阶段均传入已解析的 `allDefineParams`，支持跨字段比较及条件可选规则；action 同名参数优先，ignoreAction 排除的参数不会进入该集合。

时间范围可使用 `DateDiffWithColumn(compare: 'start_time', maxSeconds: 36 * 3600)`，限制结束时间不早于开始时间且差值严格小于 36 小时。也可用 `7 * 86400` 或 `3 * 86400` 限制小于 7 天或 3 天。格式限制和可选参数的组合用法见 [DateDiffWithColumn](Validate.md#datediffwithcolumn)。

## 空值跳过校验

`NULL_WHILE_EMPTY` 只负责类型转换。需要“未传或传空值时跳过全部规则，非空值正常校验”时，显式搭配 `IgnoreValidatorWhenEmpty`：

```php
use EasySwoole\HttpAnnotation\Validator\IgnoreValidatorWhenEmpty;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\Min;

new Param(
    name: 'queryLimitPeriod',
    from: [ParamFrom::GET],
    type: ParamType::NULL_WHILE_EMPTY,
    validate: [new IgnoreValidatorWhenEmpty(), new Integer(), new Min(1)],
    ignorePassArgWhenNotSet: true,
);
```

在默认值为 `null`、action 使用单数组收集模式的情况下：

| 输入 | 解析结果 | 校验行为 | action 数组 |
| --- | --- | --- | --- |
| 未传 | `null` | 跳过 | 不包含该字段 |
| 空字符串 | `null` | 跳过 | 包含该字段，值为 `null` |
| `0` 或 `'0'` | 保留原值 | 参与校验，`Min(1)` 不通过 | 不调用 action |
| `'10'` | `'10'` | 正常校验，通过 | 包含该字段，值为 `'10'` |
| `'abc'` | `'abc'` | 正常校验，`Integer` 不通过 | 不调用 action |

`IgnoreValidatorWhenEmpty` 在参数未传入，或解析结果为 `null`、空字符串、空数组时跳过全部规则；`0`、`0.0`、`'0'`、`false` 和空白字符串仍参与校验。该规则与 `Required*`、`NotEmpty` 互斥，也适用于 `ObjectParam` 对应的 DTO 内部字段。

## 嵌套请求参数（DTO + ObjectParam / ListParam）

`ObjectParam` 与 `ListParam` 均继承自 `Param`，用于描述嵌套对象与列表参数，支持基于 DTO/Bean 类的反射校验、实例化和自动文档展开。原有单层 `Param` 用法不变。

```php
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\IsFloat;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\MultipleOf;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;

class DangerousDetailDto
{
    #[Param(description: '危险品标识', validate: [new NotEmpty()])]
    public string $id;
}

class BoxDto
{
    #[Param(description: '包裹长，最多三位小数', validate: [new IsFloat(), new Min(0.001), new MultipleOf(0.001)])]
    public float $box_length;

    // 嵌套 DTO：未显式传 class 时自动从属性类型 ?DangerousDetailDto 推断
    #[ObjectParam(description: '危险品详情', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?DangerousDetailDto $dangerous_detail = null;
}

class ShipperAddressDto
{
    #[Param(description: '发件人姓名', validate: [new NotEmpty()])]
    public string $shipper_name;
}

#[Api(
    allowMethod: HttpMethod::POST,
    requestParam: [
        new ListParam(
            name: 'box_list',
            from: [ParamFrom::JSON],
            description: '包裹列表',
            validate: [new NotEmpty()],
            itemClass: BoxDto::class,
        ),
        new ObjectParam(
            name: 'shipper_address',
            from: [ParamFrom::JSON],
            validate: [new NotEmpty()],
            class: ShipperAddressDto::class,
        ),
        new ListParam(
            name: 'ids',
            from: [ParamFrom::JSON],
            itemType: ParamType::INT,
            itemValidate: [new Integer(), new Min(1)],
        ),
    ],
)]
public function create(array $box_list, ShipperAddressDto $shipper_address, array $ids): void
{
    // $box_list 为 list<BoxDto>，已完成内部字段转换，例如 $box_list[0]->box_length 为 float。
    // $ids 为 int[]。
}
```

嵌套字段的约定：

- DTO 类的 `public` 非静态属性上标注 `#[Param]`、`#[ObjectParam]`、`#[ListParam]`；`name`、`type`、`value` 和嵌套 `ObjectParam::class` 默认从属性名、PHP 类型和属性默认值自动推断，显式传入时以显式值为准。请求字段必须可写，禁止使用 `readonly` 或定义 `ignoreAction`。
- 构造器提升属性也会读取对应形参的默认值。默认值参与校验，不会让 `hasSet()` 变为 `true`。显式 `value: null` 优先于属性默认值。注解和属性上的默认值会分别检查，即使显式指定了 `value`，也不能在属性上声明对象实例默认值。反射读取可空类型和数组的提升参数默认值时，PHP 可能执行其中的 `new` 表达式。
- 框架实例化普通 DTO 时，若构造器没有必填参数，会先无参调用构造器，再写入校验后的字段。此时构造器必须为 `public`。有必填参数时，框架跳过构造器。请勿依赖构造器处理请求字段。
- PHP 8.4 及以上版本的请求属性需允许框架从外部写入。请避免使用 `private(set)`、`protected(set)` 或仅提供 getter 的只读虚拟属性。
- DTO 属性类型用于推断转换方式。请按业务要求显式声明校验规则，例如 `#[Param(validate: [new Required(), new IsBool()])] public bool $enabled;`。未校验的值在 PHP 赋值时可能被隐式转换或触发类型错误。普通 `Param` 对应的非可空属性缺少默认值时也可能保持未初始化。
- **推荐继承 `EasySwoole\HttpAnnotation\Bean\AbstractDto`（继承自 `EasySwoole\Spl\SplBean`）**：
  - 不强制继承，普通 POPO 类同样可用；
  - 继承 `AbstractDto`（或 `SplBean`）且沿用 `SplBean` 构造器时，DTO 自动获得 `$dto->toArray()`（递归序列化嵌套 DTO / 列表）、`JsonSerializable`、`__toString()` 能力，且 `DtoSchemaCache::hydrate()` 会在全部字段校验转换完成后通过 `new $class($propData)` 构造，确保 `protected function initialize(): void` 能读取完整的请求数据执行派生计算或清洗。
- `ObjectParam` 默认将校验通过的数据实例化为对应 DTO 对象（设置 `asArray: true` 可保留关联数组）。`ListParam` 支持 `itemClass`（`list<Bean>`）、`itemType`/`itemValidate`（标量列表）和 `itemList`（多维列表），三者互斥。
- DI、Context 等来源可以直接提供目标 DTO 的实例。对象模式保留该实例。`asArray: true` 执行结构校验时要求输入数组，传入 DTO 实例会触发 `ParamValidateFail`，框架不会自动调用 `toArray()`。这也适用于 `ListParam(itemClass: ..., asArray: true)` 的每个元素，错误路径包含元素下标。
- `ListParam` 要求连续列表；来源为 `ParamFrom::XML` 时，SimpleXML 退化的单元素会自动归一化为单元素列表。`ObjectParam` 接受关联数组并兼容空对象 `[]`；需要非空时搭配 `NotEmpty`。
- 所有兄弟字段先解析再校验。`RequiredIf`、`EqualWithColumn` 等跨字段规则仅查找当前对象的兄弟字段，不自动回退到顶层参数。
- 跨字段规则读取当前层的解析值，比较对象或列表时使用子字段转换和 DTO 实例化之前的结构。自定义 `Func` 比较兄弟字段请使用 `$request->allDefineParams['ids']->validationValue()`，`parsedValue()` 在结构校验完成后仍返回最终 DTO 或列表。
- 校验失败仍抛出 `ParamValidateFail`；`getParamName()` 和消息中包含完整路径，例如 `box_list[1].dangerous_detail.id`。嵌套层级最多 32 层，超限抛出 `Annotation`。
- 文档自动展开成 `box_list`、`box_list[]`、`box_list[].box_length` 等参数行，并自动防护自引用 DTO 的环状展开；JSON 的“立即尝试”仍填写完整请求体。

### 嵌套对象的默认值与跳过规则

请求 DTO 的 `#[ObjectParam]` 属性只支持以下四种声明。表中的 `asArray` 指该字段自己的配置，即使外层返回数组，也会检查字段声明。

| PHP 属性类型 | `asArray` | 缺少键时自动创建 | 允许字段外层跳过规则 |
| --- | --- | --- | --- |
| `SettingsDto` | `false`（默认） | 是 | 否 |
| `?SettingsDto` | `false` | 否 | 是 |
| `array` | `true` | 是 | 是 |
| `?array` | `true` | 否 | 是 |

对象模式从属性类型推断 DTO 类。`self` 和 `parent` 不区分大小写，分别指声明该属性的类及其父类。显式指定的 `class` 必须可赋给该属性。数组模式需要同时指定 `class: SettingsDto::class` 和 `asArray: true`。只有未声明默认值且没有外层 `Required` 或 `NotEmpty` 时，非可空字段才会自动创建。

`SettingsDto|null` 和 `array|null` 分别等价于表中的两种可空声明。属性类型不符合要求时，框架会抛出包含类名和属性名的 `Annotation`。若 trait 声明的字段类型为 `parent`，使用该 trait 的 DTO 必须有父类。

请求参数定义会跨请求缓存。`Param`、`ObjectParam` 和 `ListParam` 的默认值只允许标量、`null` 和纯数据数组。数组中也不能包含 PHP 引用（如 `['name' => &$name]`），避免克隆后仍共享可变数据。**禁止使用对象实例作为默认值**，包括构造器提升属性的 `= new SettingsDto()`、`#[ObjectParam(value: new SettingsDto())]` 和列表默认值 `[new SettingsDto()]`。解析到这些定义会抛出 `Annotation`。通过 DI、Context 等来源在请求期间取得的对象不受此限制。

```php
class SettingsDto
{
    #[Param]
    public string $theme = 'dark';
}

class UserDto
{
    #[ObjectParam]
    public SettingsDto $settings;

    #[ObjectParam(validate: [new Optional()])]
    public ?SettingsDto $preview = null;
}
```

请求传入 `{}` 时，每次都会得到独立的 `$user->settings`，其中 `theme` 为 `'dark'`，`$user->preview` 为 `null`。使用构造器提升属性时，同样写成 `public function __construct(#[ObjectParam] public SettingsDto $settings) {}`，省略对象默认值。

| 嵌套字段声明 | 请求未传该字段时的行为 |
| --- | --- |
| 非可空对象，无默认值、无 `Required` 或 `NotEmpty` | 按空对象执行子字段校验，通过后创建 DTO。子字段必填时报告具体路径，如 `settings.id` |
| 声明 `Required` 或 `NotEmpty` 且无默认值 | 在对象字段本身校验失败 |
| 非可空对象，外层声明 `Optional` 等跳过规则 | 解析 DTO 定义时抛出 `Annotation`，需要跳过时请改用可空属性 |
| 可空对象，外层跳过规则命中 | 跳过子字段校验，嵌套 DTO 属性取 `null` |

上例中，缺少 `settings` 时，兄弟字段的 `WhenColumnValueInArray`、`EqualWithColumn` 等规则读取到 `[]`，即使 `settings` 已经转换成 DTO，这个比较值也保持不变。显式传入 `null` 不触发自动创建。仅声明可空类型不会自动跳过校验，允许省略时请搭配 `Optional`。

#### 嵌套字段的缺省与省略赋值

下表适用于 `ObjectParam` 内部的字段。`ignorePassArgWhenNotSet: true` 仅在缺少键时省略赋值，字段和子字段仍须通过相应校验。例如 `settings.id` 必填时，即使省略 `settings` 的赋值，缺少 `id` 仍会报告 `settings.id`。

| 原始输入 | `fieldMissing()` | `hasSet()` | 应用缺省值 | 开启 `ignorePassArgWhenNotSet` 后省略赋值 |
| --- | --- | --- | --- | --- |
| 缺少键 | true | false | 是 | 是 |
| 显式 `null` | false | false | 否 | 否 |
| `0`、`'0'`、`false`、空字符串、`[]` 或其他非 null 值 | false | true | 否 | 否 |
| 已传入的空字符串或 `[]` 经 `NULL_WHILE_EMPTY` 转成 `null` | false | true | 否 | 否 |

`fieldMissing()` 是内部状态，只有从父对象读取字段并确认缺少该键时才为 `true`。直接解析已有值、读取 HTTP 参数、根对象或列表元素时，不会触发嵌套字段的缺键补值。

只有实际省略赋值时才检查属性初始化情况。注解的 `value` 参与校验，但会随字段一起省略。

- 外层返回数组时，结果中不包含该键。
- 普通 DTO 保留 PHP 属性默认值或构造器已设置的值。可空属性尚未初始化时补写 `null`。非可空的 `ObjectParam` 或 `ListParam` 属性仍未初始化时抛出 `Annotation`。构造器有必填参数时框架会跳过构造器，提升属性的默认值也不会生效。
- 沿用 `SplBean` 原生构造器的 DTO 会在构造期间执行 `initialize()`。省略非可空的 `ObjectParam` 或 `ListParam` 属性时，必须声明 PHP 属性默认值，否则框架会在构造前抛出 `Annotation`。

#### 嵌套字段使用数组接收

```php
class UserQueryDto
{
    #[Param]
    public ?int $id = null;

    #[ObjectParam(
        class: SettingsDto::class,
        asArray: true,
        validate: [new OptionalIfParamMiss('id')],
    )]
    public array $settings;
}
```

`settings` 是非可空数组，没有声明默认值。缺少该键时，框架先判断外层跳过规则，再决定是否校验子字段。沿用上面的 `SettingsDto`，结果如下。

| 请求 | 交付的 `settings` | 原因 |
| --- | --- | --- |
| `{}` | `[]` | 缺少 `id`，跳过子字段校验 |
| `{"id":1}` | `['theme' => 'dark']` | 未跳过，按空对象校验并填入子字段默认值 |
| `{"settings":null}` | `ParamValidateFail` | 跳过了结构校验，但非可空数组不能接收 `null` |
| `{"id":1,"settings":null}` | 校验失败 | 显式 `null` 不触发自动创建 |
| `{"settings":{"theme":"light"}}` | `['theme' => 'light']` | 已传入对象，正常校验 |

同样的字段改用 `Optional()` 时，缺省得到 `[]`，显式传入 `{}` 会应用子字段默认值。若属性本身声明了 `= []`，这个显式默认值会参与校验，`Optional()` 不会因缺少该键而跳过。可空数组允许保留 `null`。返回数组时，`ignorePassArgWhenNotSet: true` 仍会省略未传入的键。

跳过校验时，外层返回数组会保留显式输入。外层返回 DTO 时，若 `ObjectParam` 或 `ListParam` 的非可空属性收到显式 `null`，会抛出带完整字段路径的 `ParamValidateFail`，即使该属性有默认值。

对于 `ObjectParam(asArray: true)`，跳过结构校验后，框架只检查最终要写入 DTO 数组属性的值。以 `IgnoreValidatorWhenEmpty` 为例，`?settings=` 传入的空字符串会触发带字段路径的 `ParamValidateFail`（`IsObject`），`[]` 则按原样交付，不再校验子字段。如果缺少键且跳过后需要写入的默认值既不是数组也不是 `null`（例如 `0`），框架会抛出配置异常 `Annotation`。已省略赋值的字段不做此检查。

如果原先用 `array|int` 表达“`0` 代表没有配置”，可以改用可空 DTO 接收。下面的声明允许省略字段，也允许用整数 `0` 跳过校验。两种情况在 DTO 中都得到 `null`，传入对象时则校验并创建 `SettingsDto`。

```php
#[ObjectParam(validate: [
    new Optional(),
    new IgnoreValidatorWhenValueInArray([0], strict: true),
])]
public ?SettingsDto $settings;
```

#### 嵌套列表的缺省值

请求 DTO 中的 `#[ListParam]` 属性只支持 `array` 或 `?array`。`asArray` 仅控制 `itemClass` 对应的列表元素是否以数组交付。即使外层以数组返回，框架也会检查 DTO 的属性声明。列表不会自动创建，允许省略时可以按业务含义选择以下声明。

```php
#[ListParam(itemType: ParamType::INT, validate: [new Optional()])]
public array $ids = [];      // 缺少键得到 []，显式 null 校验失败

#[ListParam(itemType: ParamType::INT, validate: [new Optional()])]
public ?array $tags = null;  // 缺少键或显式 null 都得到 null
```

如果声明 `public array $ids;` 且没有设置默认值，缺少键时 `Optional` 会跳过校验，框架无法给非可空属性赋值，抛出 `Annotation`。非可空的 `ObjectParam(asArray: true)` 若显式配置 `value: null` 并在缺省时跳过校验，也适用这一规则。

例如 `#[ListParam(validate: [new IgnoreValidatorWhenEmpty()])] public array $tags = [];`，缺少 `tags` 时得到 `[]`。显式传入 `{"tags":""}` 时，空字符串命中跳过规则，但无法写入数组属性，框架会抛出 `ParamValidateFail`，失败规则为 `IsList`。若父对象返回数组，则保留显式输入。跳过后已是数组的值原样交付，不再检查下标或转换元素。

### 根对象与根列表

`Api::requestParam` 也支持直接传入单个 `ObjectParam` 或 `ListParam`，将整份请求直接映射为根 DTO 或顶层 JSON 数组：

```php
#[Api(
    allowMethod: HttpMethod::POST,
    requestParam: new ObjectParam(from: ParamFrom::JSON, class: OrderDto::class),
)]
public function create(OrderDto $order): void {}

#[Api(
    allowMethod: HttpMethod::POST,
    requestParam: new ListParam(from: ParamFrom::JSON, itemClass: BoxDto::class, validate: [new NotEmpty()]),
)]
public function batchCreate(array $boxes): void {}
```

根参数只支持 `GET`、`POST`、`COOKIE`、`JSON` 和 `XML`，仍需满足请求方法的来源限制。使用 `HEADER` 等来源时请将其作为普通命名参数。

| 根参数读取 JSON/XML 时的输入 | 处理方式 |
| --- | --- |
| 空请求体或纯空白 | 继续尝试下一个来源，均未命中时按默认值和校验规则处理 |
| 合法 JSON，包括 `null`、`0`、`false` 和字符串 | 已命中，保留原值供跳过规则判断，未跳过时正常校验对象或列表结构 |
| 合法 XML，包括 `<root/>` | 已命中，使用解码结果，空根节点得到 `[]` |
| 非空请求体格式错误或 XML 含 DTD | 在跳过规则前抛出 `ParamValidateFail`，失败规则为 `IsObject` 或 `IsList`，不再尝试其他来源 |

尺寸示例使用 `MultipleOf(0.001)` 判断数值是否为千分之一的整数倍，允许 `11`、`1.234`，不执行四舍五入；它不检查原始文本末尾零的数量。`Decimal` 的既有语义不变。

## 公共参数与继承

在 `onRequest` 上可重复声明 `#[Param]`、`#[ObjectParam]` 和 `#[ListParam]`。公共参数都必须有名称，`ObjectParam` 还需显式指定 `class`。根对象和根列表只能通过 `Api::requestParam` 声明。

**升级提示** 旧版本会忽略 `onRequest` 上的 `ObjectParam` 和 `ListParam`。升级后它们会参与来源检查、校验、传参和文档生成。共用 GET 和 POST 接口时，请检查是否需要用 `ignoreAction` 排除不读取请求体的接口。

根 DTO 和根列表独立解析。文档与“立即尝试”会分开处理生效的公共参数和根字段，并保留各自的草稿。例如公共请求头 `token` 和根 JSON 对象中的 `token` 可以分别填写，根列表在文档中使用的 `body` 也不会覆盖同名公共参数。

### 参数覆盖、校验与传递规则

使用普通命名参数时，控制器先合并定义，再统一解析最终参数。action 同名参数会**完整覆盖**公共参数的来源、类型、默认值和验证规则，不合并两份验证规则。每个最终参数在单次请求中只执行一次校验，避免 `Func` 等自定义规则重复执行。

| 参数定义情况 | 最终使用的定义 | 校验次数 | 参数传递位置 |
| --- | --- | --- | --- |
| 仅公共参数 | 公共定义 | 1 次 | `onRequest` |
| 仅 action 参数 | action 定义 | 1 次 | action |
| 公共和 action 同名 | action 完整覆盖 | 1 次 | `onRequest` 和 action |
| 公共参数通过 `ignoreAction` 排除，action 无同名参数 | 不参与当前请求 | 0 次 | 都不传 |
| 公共参数通过 `ignoreAction` 排除，action 有同名参数 | action 定义，覆盖公共参数的排除配置 | 1 次 | `onRequest` 和 action |

校验顺序为：先按公共参数的声明及继承合并顺序校验，其中同名项使用 action 覆盖后的定义；再按 action 声明顺序校验 action 独有参数。全部参数已提前解析，跨字段规则读取同一份最终参数集合。任一规则失败即停止，不调用 `onRequest` 和 action。

表中的“传递位置”表示参数所属的接收位置；action 使用单个 `array` 接收时，未设置且开启 `ignorePassArgWhenNotSet` 的字段仍会从 action 数组中省略。公共参数单独传给 `onRequest`，不会因为存在于最终参数集合中就自动加入 action 数组。

```php
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;

abstract class BaseController extends AnnotationController
{
    #[Param(name: 'token', from: ParamFrom::HEADER, validate: [new NotEmpty()])]
    public function onRequest(?string $action, ?array $data = null): ?bool
    {
        // 此处可读取 $data['token']，执行实际鉴权逻辑。
        return true;
    }
}
```

例如 POST 接口收到 `{"account":{"id":7},"ids":["1","2"]}` 时，下面的公共参数会交付 `AccountDto` 和整数列表 `[1, 2]`。

```php
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{ListParam, ObjectParam, Param};
use EasySwoole\HttpAnnotation\Enum\{ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Validator\{Integer, Required};

class AccountDto
{
    #[Param(validate: [new Required(), new Integer()])]
    public int $id;
}

abstract class BatchController extends AnnotationController
{
    #[ObjectParam('account', from: ParamFrom::JSON, class: AccountDto::class)]
    #[ListParam('ids', from: ParamFrom::JSON, itemType: ParamType::INT, itemValidate: [new Integer()])]
    public function onRequest(?string $action, ?array $data = null): ?bool
    {
        // $data['account']->id 为 7，$data['ids'] 为 [1, 2]。
        return true;
    }
}
```

公共参数和根参数读取同一份请求体。例如根 JSON 列表 `[{"id":1}]` 中没有顶层的 `account` 字段。此时可将公共信息放在请求头或查询参数中，或通过 `ignoreAction` 排除该公共参数。

覆盖父类 `onRequest` 后，使用 `#[ExtendParam]` 合并父类的公共参数；使用 `#[ExtendParam(parentParamsName: ['token'])]` 只继承指定参数，子类同名定义优先。`ExtendParam` 仅对 `onRequest` 有效。

`ignoreAction` 仅允许用于 `onRequest` 公共参数，例如开放接口不要求 token。在 action 参数或 DTO 属性中配置该选项会抛出 `Annotation`。

同一个 `onRequest` 内不能重复声明同名公共参数，即使使用不同的参数注解也会抛出异常。使用 `ExtendParam` 时子类覆盖父类同名参数，以及 action 覆盖公共同名参数，仍然允许。控制器扫描包装底层异常时，可通过 `getPrevious()` 查看原始异常。

## 前置回调与属性注入

`#[PreCall([Hooks::class, 'before'])]` 可用于控制器类或接口方法，回调返回 `false` 时中止后续执行。

- 类级回调接收 `($actionName, $request, $response)`，在参数解析前执行。
- 方法级回调接收 `($request, $response)`，在参数解析、校验后执行。
- `#[Di(key: 'service')]` 和 `#[Context(key: 'user')]` 可给控制器公开或受保护属性注入值，同一属性不能同时定义这两种属性。注入发生在方法级前置回调之后。

参数解析和校验在调用父控制器 `__hook()` 之前执行，异常不进入父方法内部的 `onException()` 捕获块。接入项目时应核对上层分发器的异常处理，按业务要求返回错误响应。

## 接口说明与示例

请求示例、成功响应示例、失败响应示例中的合法 JSON/XML 会在生成文档时自动缩进展示，不修改示例对象原始内容。JSON 保留大整数和数字精度；普通文本、无效格式，以及混合文本或显式保留空白的 XML 保持原样。

`ApiGroup::description` 和 `Api::description` 支持普通字符串、`Text`、`Markdown`。文档全局说明使用 `Config::setDescription()`，传入 `Text` 或 `Markdown` 对象。

```php
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;

$markdown = new Markdown(__DIR__ . '/docs/message.md');
$text = new Text('消息接口说明');
$textFile = new Text(__DIR__ . '/docs/message.txt', isFile: true);
```

`Markdown` 的构造参数是 **Markdown 文件路径**，不是 Markdown 内容字符串。生成文档时使用 `easyswoole/parsedown` 转成 HTML；Text 按纯文本转义展示。说明文件必须存在，建议用 `__DIR__` 拼接绝对路径。Markdown 渲染可能保留内嵌 HTML，说明文件应来自可信内容。

`Api::requestExamples`、`responseExamples` 接收实现 `ExampleInterface` 的示例对象数组。错误类型会在定义检查时抛出异常，指出属性、元素索引和实际类型：

```php
use EasySwoole\HttpAnnotation\Bean\Example\Array2Json;
use EasySwoole\HttpAnnotation\Bean\Example\ArrayForm;
use EasySwoole\HttpAnnotation\Bean\Example\Raw;

$requestExamples = [
    new Array2Json(['msgId' => '123']),
    new ArrayForm(['page' => 1]),
    new Raw('<request><msgId>123</msgId></request>'),
];
$responseExamples = [
    new Array2Json(['code' => 200, 'data' => []]),
    new Array2Json(['code' => 400, 'message' => '参数错误'], isSuccessResponse: false),
];
```

Raw 也支持 `isFile: true`。响应示例通过 `isSuccessResponse` 分到成功、失败区域，各类示例分别从 1 编号。`Api::deprecated` 只控制废弃标识，不禁止接口执行。

### 响应参数与完整响应示例

`responseParam` 描述各字段，`responseExamples` 展示完整响应，两者分别配置。例如登录方法：

```php
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Bean\Example\Array2Json;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Bean\Example\ResParamType;

#[Api(
    responseParam: [
        new ResParam('code', 200, ResParamType::int, '响应码，200 表示成功'),
        new ResParam('result', null, ResParamType::object, '返回数据'),
        new ResParam('result.access_token', 'token-example', ResParamType::string, '授权 Token'),
        new ResParam('result.user_info', null, ResParamType::object, '用户信息'),
        new ResParam('result.user_info.id', 19, ResParamType::int, '用户 ID'),
        new ResParam('msg', 'Success', ResParamType::string, '响应消息'),
    ],
    responseExamples: [
        new Array2Json([
            'code' => 200,
            'result' => [
                'access_token' => 'token-example',
                'user_info' => ['id' => 19],
            ],
            'msg' => 'Success',
        ]),
        new Array2Json([
            'code' => 401,
            'result' => null,
            'msg' => '账号或密码错误',
        ], isSuccessResponse: false),
    ]
)]
public function login(): void
{
    // 实际登录逻辑与响应由业务实现。
}
```

`ResParam` 的前四个参数依次是 `name`、`exampleValue`、`paramType`、`description`，类型支持 `ResParamType::object`、`array`、`string`、`int`、`bool`、`float`，说明支持字符串或 `Text`。使用数组声明 `responseParam` 时，数组元素必须是 `ResParam`。空名称、纯空白名称和重复字段名会在构造 Api 时抛出配置异常。

手写嵌套字段时使用点分名称，按声明顺序逐行展示。数组元素用 `[]` 表示。

```php
new ResParam('result.items', [['id' => 1]], ResParamType::array, '数据列表');
new ResParam('result.items[].id', 1, ResParamType::int, '列表元素 ID');
```

生成的文档在“请求参数”后显示四列响应参数表，再展示请求示例、成功响应示例及失败响应示例。响应参数为空时显示“暂无示例”。这些定义仅用于文档展示，不会校验实际响应，也不会自动设置 HTTP 状态码；示例中的 `code` 是响应体字段。

### 响应 DTO

多个接口返回相同的数据结构时，可以把 DTO 类名直接传给 `responseParam`。在 DTO 的公开非静态属性上使用 `#[ResParam]` 选择要展示的字段。

```php
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Bean\Example\ResParamType;

class UserInfoDto
{
    #[ResParam(name: 'user_id', exampleValue: 19, description: '用户 ID')]
    public int $id;

    #[ResParam(description: '昵称')]
    public string $nickname = '小明';
}

class UserPageDto
{
    #[ResParam(description: '响应码')]
    public int $code = 200;

    #[ResParam(description: '负责人')]
    public ?UserInfoDto $owner = null;

    #[ResParam(itemClass: UserInfoDto::class, description: '用户列表')]
    public array $items = [];
}

// 控制器内
#[Api(responseParam: UserPageDto::class)]
public function page(): void {}

// 根响应为对象列表，文档字段为 [].user_id、[].nickname
#[Api(responseParam: new ResParam(itemClass: UserInfoDto::class))]
public function users(): void {}

// 保留手写的外层结构，仅复用 result 的字段定义
#[Api(responseParam: [
    new ResParam('code', 200, ResParamType::int),
    new ResParam('result', class: UserInfoDto::class),
])]
public function detail(): void {}
```

`page` 的响应参数表依次展示 `code`、`owner`、`owner.user_id`、`owner.nickname`、`items`、`items[].user_id`、`items[].nickname`。

- 普通 PHP 类和继承 `AbstractDto` 的类均可使用。每个响应 DTO 至少要有一个公开非静态的 `#[ResParam]` 属性。仅标注请求 `#[Param]` 的属性不会出现在响应文档中。
- 字段名和类型从属性名及 PHP 类型推断。响应字段支持 `readonly`。没有可推断类型时默认使用 `string`，联合类型可显式指定 `paramType`。
- 普通属性可从标量和纯数据数组默认值推导示例。构造器提升属性仅自动读取明确声明为 `int`、`float`、`bool` 或 `string` 的默认值，避免求值时创建对象。其他提升属性需要示例时请显式填写 `exampleValue`，显式 `exampleValue: null` 也会保留。
- 嵌套 DTO 仅展开标有 `#[ResParam]` 的子字段，不会将默认对象作为父字段示例。声明 `itemClass` 的列表仅自动保留普通属性的空数组默认值。手工填写的示例会直接进入文档，请勿包含内部字段。
- 类类型的属性会自动展开子字段。`self` 和 `parent` 与请求 DTO 一样不区分大小写，按声明属性的类解析。也可用 `class` 指定对象类型，或用 `itemClass` 指定列表元素类型。两者互斥，分别对应 `object` 和 `array`。若只想展示对象本身，可以只指定 `paramType: ResParamType::object`。
- 文档扫描时才展开字段，遇到循环引用保留当前字段并停止向下展开。同一个 DTO 可以在多个位置复用，展开后的完整路径不能重复。
- 扫描不会实例化 DTO。字段别名、示例值和属性标记只影响文档，实际输出由业务代码决定。完整响应示例仍通过 `responseExamples` 配置。

日期和枚举等类类型字段如果在响应中输出为标量，请显式填写 `paramType`。自动推断遇到枚举、`DateTimeInterface`、`DateTime` 或 `DateTimeImmutable` 时会提示指定 `paramType`。自定义日期子类若有公开、非静态的 `#[ResParam]` 属性，仍按 DTO 展开，否则也会提示指定 `paramType`。

下面的接口将时间序列化为字符串，将订单状态序列化为整数。若实际输出的是枚举名称，请将状态字段的文档类型改为 `ResParamType::string`。

```php
#[ResParam(paramType: ResParamType::string)]
public \DateTimeInterface $createdAt;

#[ResParam(paramType: ResParamType::int)]
public OrderStatus $status;
```

## 生成接口文档

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Document\Document;

$document = new Document(
    __DIR__ . '/App/HttpController',
    'App\\HttpController'
);
$document->getConfig()->setProjectName('消息服务');
$document->getConfig()->setHost('http://127.0.0.1:9501');
$document->getConfig()->setDescription(new Markdown(__DIR__ . '/docs/introduction.md'));

file_put_contents(__DIR__ . '/api.html', $document->scan2html());
// 也可 echo $document->scan2html()，作为 HTTP 响应输出。
```

- `scanAllApiGroup()` 收集控制器属性；`scan2ArrayMap()` 返回文档树；`scan2html()` 返回完整 HTML 字符串，不自动保存文件。
- 文档源码按职责维护：`src/Document/doc.tpl` 是页面骨架，`src/Document/assets/` 保存 CSS 及渲染、搜索、导航、在线调试等 JavaScript 片段。生成时按模板中的资源占位符顺序内联，输出仍是独立 HTML，无需额外部署 assets 或运行前端构建工具。
- 扫描的控制器需能被 Composer 自动加载、继承 `AnnotationController` 且定义 `ApiGroup`。仅带 `Api` 的公开非静态方法进入文档；每个文件目前只使用扫描到的第一个类。
- 分组名称不可重复。`Common.Message`、`Common.Profile` 生成 Common → Message / Profile → action 的侧边栏。没有接口且没有有效后代的节点不展示。
- 控制器命名空间参数必须与实际目录对应。文档路径由控制器类名和方法名生成，各路径层级首字母转小写，尾部 Index 控制器与 index action 有简写处理。
- `Api` 构造函数当前没有 `requestPath` 参数，不要使用 `requestPath: ...`。文档路径应与业务路由配置一致。
- 请求参数表和“立即尝试”按声明的规则显示标记。顶层 `Required` 标为“必填”，`RequiredIf`、`RequiredWith`、`RequiredWithout` 或 `WhenColumnValueInArray` 分支中的必填规则标为“条件必填”。仅声明 `NotEmpty` 时标为“非空”，省略参数时默认值也必须非空。多种标记同时适用时按上述顺序显示一个，文档不会根据输入值动态切换标记。
- `responseParam` 支持手写 `ResParam` 和[响应 DTO](#响应-dto)。文档在请求参数后展示“响应参数”表（参数名、参数值、参数类型、描述说明）。
- 修改定义后应重新生成 HTML、刷新浏览器；常驻服务中的属性缓存还需要通过重启相关工作进程刷新。

## “立即尝试”使用与限制

点击 action 标题旁的“立即尝试”，填写参数后运行。

- 请求方法固定使用 `Api::allowMethod`，不可在窗口内切换；地址可编辑，默认由配置 host 和接口路径组合。
- 表单类型显示参数输入框，预填 `Param::value`。可发送的参数中，标为“必填”或默认值不为 `null` 的参数会预先勾选。勾选的参数才发送，编辑参数后会自动勾选。FILE 类型显示文件选择器，选中文件后自动勾选。
- GET 和 POST 表单中的对象字段填写 JSON 对象。例如 `user` 输入 `{"id":1}` 会按 `user[id]=1` 发送，支持嵌套对象与数组。空对象和空数组无法用表单无损表达，请改用 JSON 请求体。
- JSON、XML、RAW 使用一个多行输入框提交完整请求体，JSON/XML 会检查格式。Header 和 URL 参数仍可单独填写。
- Header 来源的参数作为 HTTP 请求头发送；GET 来源作为 URL 查询参数发送。DI、CONTEXT 不由浏览器填写。COOKIE 参数仅能在与接口同源的 HTTP(S) 文档页中设置。
- 所有 HTTP 状态都显示，包括 4xx、5xx；结果区展示状态码、耗时、响应内容及浏览器允许读取的响应头。JSON 响应会格式化，空响应也有提示。
- 超时可设置为 1–300 秒。网络异常、超时和取消会显示结果；点击关闭或在弹窗内按 Esc 会取消正在进行的请求。
- 打开弹窗时焦点移到关闭按钮，关闭后回到“立即尝试”。焦点在浏览器地址栏、开发者工具或其他窗口时，页面无法接收 Esc。

特别注意浏览器请求的实际限制：

1. 建议通过 HTTP 服务访问生成文档。例如在仓库目录执行 `php -S 127.0.0.1:8080`，再打开 `http://127.0.0.1:8080/api.html`。该服务只用于静态文档预览，业务接口仍需运行自己的服务。
2. 请求使用 `credentials: 'include'`。跨域接口应允许文档的具体 Origin、凭据、请求方法和自定义 Header；需要凭据时不能用 `Access-Control-Allow-Origin: *`。HTTPS 文档请求 HTTP 接口还可能被混合内容策略阻止。
3. 浏览器禁止设置的请求头不能由表单强行发送；跨域响应头的可见范围由服务端 CORS 配置决定。连接失败或 CORS 拦截时通常无法获得 HTTP 状态码。
4. RAW 试运行默认使用 `text/plain`。当前没有单独配置 RAW MIME 类型的界面。
5. “立即尝试”按接口的表单类型发送请求。类型为 `FORM_DATA` 时，即使没有选择文件或填写字段，也使用 `multipart/form-data`。类型为 `FORM_URLENCODED` 时使用 `application/x-www-form-urlencoded`，选择文件会在发送前报错。未指定表单类型时，有文件的表单使用 multipart，无文件的表单使用 URL 编码。
6. HTML 是生成时的静态快照，示例数据、默认值和说明会写入文件，公开前检查是否包含不应公开的信息。

## 启动 Swoole HTTP 服务

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use Swoole\Http\Server;

$dispatcher = new Dispatcher();
$dispatcher->setNamespacePrefix('App\\HttpController');

$http = new Server('127.0.0.1', 9501);
$http->set(['worker_num' => 1]);
$http->on('request', function ($request, $response) use ($dispatcher) {
    $requestPsr = new Request($request);
    $responsePsr = new Response($response);
    $dispatcher->dispatch($requestPsr, $responsePsr);
    $responsePsr->__response();
});
$http->start();
```

控制器路径、命名空间及文档 host 需要与业务项目保持一致。本仓库的可运行文档生成示例见 `test.php`，控制器示例见 `tests/ControllerExample`。

## 验证

开发测试使用 PHPUnit 13.4，需要 PHP **8.4 或以上**；库本身的最低 PHP 版本仍为 8.1。安装开发依赖后，默认读取 `phpunit.xml.dist`，可运行完整测试或指定目录：

```bash
php vendor/bin/phpunit
php vendor/bin/phpunit tests/Attributes
php vendor/bin/phpunit tests/Document
node tests/Document/try-runner.test.cjs
node tests/Document/document-ui.test.cjs
```

Node 测试使用内置的 Fetch、File、FormData 等 API，需使用提供这些全局对象的现代 Node.js（建议 20+）。前端交互测试采用 DOM 替身；浏览器焦点、布局和跨域行为仍需在实际浏览器与服务环境中验证。

验证器测试通过 `Param(type: null, ...)` 保留原始输入类型，专门验证规则行为；默认 `ParamType::STRING` 会先将输入转换为字符串。PHPUnit 数据提供器使用 `#[DataProvider(...)]`，提供器方法必须为 `public static`。

参数来源包含 `ParamFrom::FILE` 时，只允许单一来源 `from: [ParamFrom::FILE]`（兼容 `from: ParamFrom::FILE`）；与其他来源混用或重复定义 FILE 会抛出异常。
