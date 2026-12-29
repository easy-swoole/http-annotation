# 请求来源与报文映射

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

配置来源时先看允许的组合，再确定读取顺序和外部键。找到输入后，按[字段绑定顺序](binding.md#order)处理。

[方法默认来源](#defaults) · [优先级与正文组合](#priority) · [多来源、上传与回调](#mixed) · [外部键与同级引用](#keys) · [XML 字段映射](#xml) · [验收 · 入口与查询](#cases) · [验收 · XML](#xml-cases)

<a id="defaults"></a>
## 方法默认来源

`Api::paramFrom` 和 `OnRequest::paramFrom` 分别指定当前 action 和前置方法的默认参数来源，均声明为 `ParamFrom|array|null $paramFrom = null`。`null` 表示未指定，可传单个来源或按优先顺序排列的非空来源数组。根 DTO 形参的 `Param::from` 可以为这一组属性指定默认来源。每个字段的 `from` 可以完整覆盖默认来源。`Api::allowMethod` 独立限制 HTTP 方法，默认仍为 `HttpMethod::GET`。例如允许 POST 请求读取查询参数，不会同时开放 GET 请求。

`allowMethod` 与 `Request::getMethod()` 精确匹配。HTTP 路由可以把 HEAD 匹配到 GET 路由，但请求方法仍是 HEAD，`#[Api]` 默认的 GET 不接受它。需要处理 HEAD 时显式注册 HEAD 路由和 `allowMethod: HttpMethod::HEAD` 的 action。两者默认读取查询串的规则相同。路由层与注解层拒绝请求的区别见[执行顺序](controller.md#dispatch)。

扫描时，`Api`、`OnRequest` 的 `paramFrom` 和 `Param::from` 都在有声明时调用 `ParamFrom::normalize()`。单个来源转为单元素列表，数组按 PHP 遍历顺序取值并从 0 重新编号，键不表示优先级。`null` 表示未声明。空数组、重复来源和非 `ParamFrom` 元素均报 `Annotation`。PHP 自身拒绝的参数类型仍按 PHP 的规则处理。

`ControllerSchema` 按下表检查方法及根 DTO 的默认来源，即使所有字段都另有来源也检查该声明。`FieldScanner` 把规范化后的显式来源传给 `FieldDefinition`。字段定义按同一约定检查显式来源或继承值。候选来源不合法或混用独占来源时抛出 `Annotation`，指出声明位置及冲突来源。具体分工见[声明检查](scanning.md#discovery)。

| 来源 | 方法或根 DTO 的默认来源 | 普通字段 | 带 `ListItems` 的字段 |
| --- | --- | --- | --- |
| `GET`、`POST`、`JSON`、`XML` | 允许 | 可组合 | 可组合 |
| `COOKIE` | 允许 | 可组合 | 禁止 |
| `HEADER` | 禁止 | 可组合 | 可组合 |
| `ROUTE`、`RAW_POST` | 禁止 | 独占 | 禁止 |
| `FILE` | 禁止 | 独占，普通形参或根 DTO 的单文件属性 | 禁止 |

独占限制仅针对同一字段。上传接口可以分别声明表单字段和文件字段，不能为同一字段指定 `from: [ParamFrom::POST, ParamFrom::FILE]`。

例如方法默认来源为 `[GET, COOKIE]` 时，根 DTO 的 `#[Param] #[ListItems] public array $ids;` 因继承 `COOKIE` 在扫描时失败。改用 `#[Param(from: ParamFrom::GET)] #[ListItems]` 即可。嵌套字段只从当前对象取值，见[多来源示例](#mixed)。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function create(#[Param] CreateUserRequest $request): void
{
}

#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
public function import(#[Param] CreateUserRequest $request): void
{
}
```

两个接口可以复用同一个 DTO，分别读取 JSON 和表单。默认来源只作用于当前方法，不回写共享的 DTO 字段定义。`ApiGroup` 仅用于文档分组，不设置来源。

多个方法共用读取顺序时，可将来源数组放在控制器或业务基类的常量里。每个 action 或前置方法通过 `paramFrom` 显式选用。下例中 `page` 和 `keyword` 各自先查查询串，再查表单，`channel` 只读请求头。

```php
class MerchantController extends AnnotationController
{
    protected const FORM_SOURCES = [ParamFrom::GET, ParamFrom::POST];

    #[Api(allowMethod: HttpMethod::POST, paramFrom: self::FORM_SOURCES)]
    public function search(
        #[Param] int $page = 1,
        #[Param] ?string $keyword = null,
        #[Param(from: ParamFrom::HEADER, key: 'x-channel')] ?string $channel = null,
    ): void {}
}
```

<a id="priority"></a>
## 优先级与正文组合

下表适用于 action 和前置方法的 `#[Param]` 形参及根 DTO 顶层字段。各方法独立解析，前置方法不能借用 action 或其他前置方法的默认来源，也不根据请求的 HTTP 方法推断来源。

| 条件 | 行为 |
| --- | --- |
| 顶层字段显式声明 `from` | 只使用该字段的来源，完整替换默认列表 |
| 根 DTO 属性未声明来源，根 DTO 形参指定 `from` | 只继承该形参的来源，不影响同一方法的其他参数 |
| 以上均未指定，当前方法指定 `paramFrom` | 继承当前方法的默认列表 |
| 仍无来源，当前为 GET 或 HEAD action | 默认读取 `ParamFrom::GET` |
| 仍无来源，当前为其他 action 或任意前置方法 | 扫描时报告该字段缺少来源 |

按上表为每个字段确定最终来源。每个字段独立按声明顺序查找可组合来源，**首个存在对应读取位置的来源即命中**。仅当对应键或 XML 位置不存在时才尝试下一来源。显式 `null` 也算命中。选定来源后才执行[绑定顺序](binding.md#order)的字段预处理。即使预处理失败、命中 `treatAsMissing`、`treatAsNull` 或转换失败，也不回退。

例如 POST 表单中 `password=`，查询参数中 `password=abc`。若字段配置 `treatAsMissing: ['']`，空串按缺失处理，不读取查询参数中的 `abc`。数组来源用 `array_key_exists()` 区分缺键和显式 `null`。

**原始值**指选中来源经 HTTP 或对应正文解析器解码后实际取得的字段值。框架无法还原客户端序列化前的类型或意图。表单的 `proxyId=` 是空字符串，JSON 的 `{"proxyId":null}` 是显式 `null`。字符串 `"null"` 不自动转换为空值。未配置 `preHandler` 时直接用原始值匹配空值策略，配置后按[绑定顺序](binding.md#order)使用处理结果。[更新验收](dto.md#updates)给出解除代理关联的例子。

### 各来源的读取方式

| 来源 | 读取方式与命中条件 |
| --- | --- |
| `GET`、`POST`、`COOKIE` | 分别从 `getQueryParams()`、`getParsedBody()`、`getCookieParams()` 按键查找。不要用 `getRequestParam()` 合并来源，它固定优先读取表单 |
| `HEADER` | 调用 `getHeader($key)`，名称忽略大小写。空列表表示缺失。`array`、`?array` 取该键全部值，其他类型取首值。见[同名请求头](#headers) |
| `ROUTE` | 只从 `getRouteParams()` 按键查找，保留路由捕获值，按普通字段转换与校验。缺键不查查询串或表单 |
| `JSON` | 首次实际读取时解析正文，按键取值，保留[JSON 容器形态](binding.md#json)要求的容器形态 |
| `XML` | 首次实际读取时解析正文，按[XML 字段映射](#xml)从根元素读取。节点或属性存在即命中，空值不回退 |
| `FILE` | 通过 `getUploadedFile($key)` 取得上传值，区分未上传与上传失败，见[多来源示例](#mixed) |
| `RAW_POST` | 用 `(string) $request->getBody()` 读取 HTTP 提供的完整正文，不按键查找。空正文命中 `''`，读取异常向上传播 |

`ParamFrom::POST` 能读取哪些字段取决于 HTTP 解析器及其配置。即使原始正文含有 `id=42`，只要 `getParsedBody()` 中没有 `id`，表单来源就按缺键处理，有下一候选来源时继续查找。注解组件不重新解析表单，也不根据请求方法或 `Content-Type` 推断字段来源。

### 同一请求的请求体来源

扫描时先应用接口豁免，再汇总 action 和生效前置方法中各字段的有效候选来源。被字段完整覆盖的默认值不参与汇总，尚未命中的备选来源仍参与。GET、HEAD 禁止使用任何请求体来源。其他 HTTP 方法在同一次请求中最多使用一种结构化解析方式，冲突时扫描抛出 `Annotation`。框架不根据 `Content-Type` 猜测来源。

| 解析方式 | 来源 | 约束 |
| --- | --- | --- |
| 表单 | `POST`、`FILE` | 可以分别读取同一多段表单的普通字段和文件 |
| JSON | `JSON` | 不与表单或 XML 共用 |
| XML | `XML` | 不与表单或 JSON 共用 |

查询串、路由参数、请求头和 Cookie 不占用请求体解析方式。例如 POST 接口允许按 `[GET, JSON]` 取值。即使某次请求已从查询串命中，扫描时仍要计入候选的 JSON 来源。

`RAW_POST` 独占当前字段，不触发结构化解析。它可与其他字段的 JSON、XML 或普通 POST 表单共用一份正文，仍受上表限制。**同一接口的有效来源同时含 `RAW_POST` 和 `FILE` 时扫描失败**，包括前置方法和 action 分别声明两者的情况。

Swoole 可能将 multipart 附件提前落盘并改写正文。即使接口只声明 `POST` 与 `RAW_POST`，收到 multipart 时也只能取得 HTTP 提供的正文，不能保证与客户端发送的字节一致。框架不读取临时文件或重组字段还原报文。依赖逐字节验签的接口应限定可保证原文的请求格式。

### 解析结果的作用域

HTTP 的默认正文流按需创建。`RAW_POST` 使用流的完整字符串，`getContents()` 只读取当前位置之后的内容。注解组件不再单独缓存原始正文。业务若显式绑定自定义流，须保证能按约定读取完整内容。

在一次 `__executeAction()` 内，所有生效前置方法和 action 共用局部解析状态。注解绑定只在首次实际读取 JSON 或 XML 时解码，同一来源后续复用解析结果，不共享各方法的转换值、DTO 或校验结果。不要用 HTTP 的 `Controller::json()` 绑定字段，它会把非法 JSON、空对象和空列表都返回为 `[]`。解析状态随本次调用结束释放，不写入静态缓存或单例。解码次数只统计注解绑定内部。业务自行解析原文或调用 `$this->json()` 会独立解码，见[前置方法示例](controller.md#hooks)。

<a id="mixed"></a>
## 多来源、上传与回调

### 路由参数与查询参数

HTTP 4.x 的 Dispatcher 命中路由后，先把全部捕获参数写入当前 `Request`，再调用路由回调或分发到控制器。`ParamFrom::ROUTE` 和 `$this->request()->getRouteParams()` 读取同一份参数。类型转换只影响绑定结果，保留请求中的原始捕获值。下面的路由和控制器处于同一个 Dispatcher 命名空间。

```php
use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get('/users/{id:\d+}', '/user/detail');
    }
}

#[ApiGroup('用户查询')]
class User extends AnnotationController
{
    #[Api]
    public function detail(
        #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
        int $userId,
        #[Param(key: 'id')] ?int $queryId = null,
    ): void {
        $this->writeJson(200, ['userId' => $userId, 'queryId' => $queryId]);
    }
}
```

`GET /users/100?id=200` 交付整数 `100` 和 `200`。两个字段的外部键都为 `id`，来源不同，可同时声明。若允许直接按控制器路径访问，`GET /user/detail?id=200` 缺少必填的 `ROUTE.id`，绑定失败。DTO 顶层属性和前置方法同样可显式使用 `ROUTE`，遵循[字段绑定](binding.md#order)的提交状态、原始输入处理和同级引用规则。

`ROUTE` 直接使用路由交付的捕获值，不再执行 URL 解码。若把上例的数字路由改为 `/users/{id}` 并用 `string` 接收，按当前 HTTP 组件的路径处理，`A%2BB` 交付 `A+B`，`A%252FB` 交付字面量 `A%2FB`。`A%2FB` 中的编码斜杠在匹配前已成为路径分隔符，不能作为普通 `{id}` 的一部分。

### JSON、查询参数与请求头

```php
class CreateOrderRequest extends AbstractDto
{
    #[Param(from: ParamFrom::HEADER, key: 'authorization', validate: [new NotEmpty()])]
    public string $token;

    #[Param(from: ParamFrom::GET)]
    public string $channel = 'web';

    #[Param]
    public int $productId;

    #[Param(validate: [new Min(1)])]
    public int $quantity = 1;
}
```

在 `paramFrom: ParamFrom::JSON` 的接口上，`token` 读取请求头 `authorization`，`channel` 读取 URL 查询参数，`productId` 和 `quantity` 读取 JSON 请求体。

HTTP 绑定时，action 和前置方法各自的默认来源只传给普通形参或根 DTO 的顶层字段。根 DTO 从父类或 Trait 取得的属性仍在顶层。带 `key` 的 DTO 形参和 DTO 属性上的嵌套对象都只从该字段命中的对象读取子字段，列表元素只读本项。若子字段显式声明 `from`，扫描该嵌套用法时抛出 `Annotation` 并指出字段路径。同一个类用作顶层请求 DTO 时仍可显式指定来源。扫描每个 HTTP 入口时均须检查 DTO 的当前用途，即使命中了类声明缓存。复用示例见[DTO 继承](dto.md#inheritance)，检查职责见[声明检查](scanning.md#discovery)。

嵌套层保留父级来源用于错误定位、XML 映射和文档展示，不再对每个子字段应用顶层读取限制。例如 `#[Param(from: ParamFrom::HEADER, key: 'X-Filter', preHandler: 'json_decode')] FilterDto $filter` 取首值解码。解码后按原键区分 `token` 和 `Token`，子字段 `ids` 可使用 `#[ListItems(ParamType::INT)]`。

<a id="headers"></a>
### 同名请求头

普通形参、`OnRequest` 和根 DTO 属性按 PHP 声明类型读取指定键。`getHeader($key)` 返回 `[]` 时继续尝试下一来源。非空列表即命中，保留顺序、重复值、空串和 `'0'`。不调用 `getHeaderLine()` 拼接，不按逗号拆分，也不尝试还原上游已合并的值。

```php
#[Api]
public function stores(
    #[Param(from: ParamFrom::HEADER, key: 'X-Token')] ?string $token = null,
    #[Param(from: ParamFrom::HEADER, key: 'X-Tag')] ?array $tags = null,
    #[Param(from: ParamFrom::HEADER, key: 'X-Store-Id')]
    #[ListItems(ParamType::INT, validate: [new Min(1)])]
    array $storeIds = [],
): void {}
```

`ListItems` 只管[列表结构、元素转换与校验](binding.md#lists)。声明 `array` 或 `?array` 时，即使只收到一个值，`preHandler` 也一次接收完整数组。其余类型（含枚举和 DTO）只把首值交给处理器。处理器的返回值再按[绑定顺序](binding.md#order)匹配 `treatAsMissing` 和 `treatAsNull`。命中后不再查找其他来源。只有直接读取 HEADER 的字段应用此规则，业务数组校验和嵌套绑定保持原有取值方式。

### 表单与文件上传

单文件可以直接标注在形参上。以下方法放在 `AnnotationController` 子类中，`Upload` 是 `EasySwoole\Http\Message\UploadFile` 的 PHP 导入别名。

```php
use EasySwoole\Http\Message\UploadFile as Upload;

#[ApiGroup('文件管理')]
class FileController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST)]
    public function create(
        #[Param(from: ParamFrom::FILE, validate: [new IsFile(maxSize: 1024)])]
        Upload $file,
    ): void {
        $this->writeJson(200, ['size' => $file->getSize()]);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function update(
        #[Param(validate: [new NotEmpty()])] string $title,
        #[Param(from: ParamFrom::FILE, key: 'cover')] ?Upload $file = null,
    ): void {
        $this->writeJson(200, ['title' => $title, 'size' => $file?->getSize()]);
    }
}
```

`create` 读取上传键 `file`。`update` 从表单读取 `title`，从上传文件中读取 `cover`。未选择 `cover` 时交付 `null`，部分上传仍失败。两个方法都不需要请求 DTO。文档展示上传控件和表单字段。

若需要记录哪些字段已提交，可将文件与表单字段放入同一个根 DTO。

```php
class UploadController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function upload(#[Param] UploadRequest $request): void
    {
        $name = bin2hex(random_bytes(16)) . '.png';
        $request->file->moveTo(__DIR__ . '/../../storage/' . $name);
        $this->writeJson(201, ['name' => $name]);
    }
}

class UploadRequest extends AbstractDto
{
    #[Param]
    public string $title;

    #[Param(from: ParamFrom::FILE, validate: [
        new IsFile(maxSize: 1024, allowExt: ['png']),
    ])]
    public \EasySwoole\Http\Message\UploadFile $file;
}
```

客户端使用 `multipart/form-data` 提交。`title` 读取表单字段，`file` 直接接收上传文件对象，跳过字符串转换和嵌套 DTO 展开。

`FILE` 适用于 action、`#[OnRequest]` 的普通 `#[Param]` 形参和根 DTO 的 `#[Param]` 属性，类型为 `UploadFile` 或 `?UploadFile`。同一请求可声明多个不同键的单文件字段。`#[Param(from: ParamFrom::FILE)] public array $photos;` 和 `#[Param(from: ParamFrom::FILE)] #[ListItems]` 均在扫描时抛出 `Annotation`。

| HTTP 提供的上传值 | 绑定单文件字段的行为 |
| --- | --- |
| 没有该文件或 `UPLOAD_ERR_NO_FILE` | 按缺键处理，允许使用可空类型或默认值 |
| `UPLOAD_ERR_OK`，大小为 0 | 文件已提供。是否接受零字节由业务规则决定 |
| `UPLOAD_ERR_PARTIAL`、`UPLOAD_ERR_INI_SIZE` 等失败状态 | 在选择来源时抛出 `ParamValidateFail`，即使字段声明 `Optional()` 或未声明 `IsFile()` 也不能放行 |
| 单文件字段收到数组，包括 `[]`、只有一项或下标不连续的数组 | 读取时抛出 `ParamValidateFail`，不取首项、不重排下标，不按缺键处理 |
| 已成功上传但大小或扩展名不符 | 由显式声明的 `IsFile` 报错 |

只读取表单和文件字段时不访问正文流。绑定和校验不得调用 `moveTo()`。同一个上传对象由业务决定何时保存，HTTP 4.x 只允许成功保存一次。

将 `POST /upload` 路由到 `UploadController::upload`，预先创建项目根目录下可写的 `storage/`，准备不超过 1024 字节的 `demo.png`。示例控制器位于 `app/HttpController`。

```sh
curl -i -F 'title=商品图片' -F 'file=@./demo.png' http://127.0.0.1:9501/upload
```

成功时返回 201 和生成的文件名。改传 1025 字节的 PNG 或 JPG 时 `IsFile` 失败，不进入 action。目标目录不可写时由 `moveTo()` 报告保存错误，沿用 `onException`，不返回成功结果。

需要处理 `photos[]` 或嵌套上传时，业务直接调用 `$this->request()->getUploadedFile('photos')`，自行检查各项状态和下标。HTTP 会移除未选择的文件并保留其余键，首项未选择、第二项成功时可能得到 `[1 => UploadFile]`。

### Webhook 原始报文与签名

```php
class WebhookController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST)]
    public function webhook(#[Param] WebhookRequest $request): void
    {
        // 用 $request->body 的原始字节和 $request->signature 验签。
    }
}

class WebhookRequest extends AbstractDto
{
    #[Param(from: ParamFrom::RAW_POST)]
    public string $body;

    #[Param(from: ParamFrom::HEADER, key: 'x-signature', validate: [new NotEmpty()])]
    public string $signature;
}
```

两个字段均显式指定来源，接口可以省略 `paramFrom`。`RAW_POST` 读取完整请求体，即使内容是 JSON，也保留原始字节。

需要先验签再绑定 JSON 字段时，可以把原文和签名交给前置方法。下例假设业务提供 `verifySignature`，按原始字节验证签名。

```php
class PaymentCallback extends AnnotationController
{
    #[OnRequest]
    protected function checkSignature(
        #[Param(from: ParamFrom::RAW_POST)] string $body,
        #[Param(from: ParamFrom::HEADER, key: 'x-signature')] string $signature,
    ): bool {
        if (!$this->verifySignature($body, $signature)) {
            $this->writeJson(401, null, '签名无效');
            return false;
        }
        return true;
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function notify(#[Param] PaymentNotifyRequest $request): void
    {
    }
}

class PaymentNotifyRequest extends AbstractDto
{
    #[Param(validate: [new NotEmpty()])]
    public string $orderNo;
}
```

`checkSignature` 只读原文和请求头。签名不通过时不解析 JSON。签名通过且原生 `onRequest` 放行后才绑定 `PaymentNotifyRequest`。报文中的空白、字段顺序以及 DTO 未映射的字段都保留在验签原文中。

**验签与取值使用同一份数据。** 本例只对请求体签名，`orderNo` 只从 JSON 读取。若改为 `[GET, JSON]`，查询串中的同名值会优先命中，却未参与验签。协议另需查询参数时，可对这些字段单独指定 `from: ParamFrom::GET`。签名覆盖哪些字段由业务协议决定。

<a id="keys"></a>
## 外部键与同级引用

`Param` 的 `?string $key = null` 指定 HTTP 外部键。普通字段省略时用 PHP 字段名（形参名或属性名）。**DTO 形参省略 `key` 时直接读取顶层各字段。要读取嵌套对象，即使外部键与形参同名也须写 `key`。** 详见[方法签名](controller.md#signature)。

| 使用场景 | 使用的名称 |
| --- | --- |
| HTTP 按键读取来源、展示请求文档、生成请求参数错误路径 | `$key`，省略时取 PHP 字段名。XML 属性与文本按[XML 字段映射](#xml)定位 |
| 内部字段索引、跨字段校验 | PHP 字段名 |
| `new SomeDto($data)`、`SomeDto::validate($data)` 及其错误路径、DTO 赋值与属性访问 | 每一层只使用 PHP 属性名 |
| `toArray()` 的输出键、`only`、`except` 和 `hasProvided()` | PHP 属性名 |

**HTTP 按映射取值，业务数组按属性名取值。** HTTP 按键读取实际字段时，显式声明 `key` 就只查该外部键，省略时才使用 PHP 字段名。多来源按[来源优先级](#priority)依次查找。XML 属性按该键查属性，`XmlText` 直接读当前元素的文本。业务数组校验与直接构造只查 PHP 属性名。根 DTO、嵌套 DTO 和列表元素都遵守各自入口的约定。各入口都不回退到另一种键名，不转换命名风格，也不把点号解释成路径。

例如 `#[Param(key: 'channel_id')] public ?int $channelId = 1;` 没有额外输入处理或校验。下表用相同的键值分别表示 JSON 对象和业务数组，结果依次列出属性值与 `hasProvided('channelId')`。

| 输入 | HTTP 绑定 | 直接 `new` 或 `SomeDto::validate($data)` |
| --- | --- | --- |
| `{"channel_id":7}` | `7`，已提交 | `1`，未提交 |
| `{"channelId":8}` | `1`，未提交 | `8`，已提交 |
| `{"channel_id":7,"channelId":8}` | `7`，已提交 | `8`，已提交 |
| `{"channel_id":null,"channelId":8}` | `null`，已提交 | `8`，已提交 |
| `{"channel_id":7,"channelId":null}` | `7`，已提交 | `null`，已提交 |

例如 JSON `{"user.name":"A"}` 用 `key: 'user.name'` 按字面读取。查询串或表单 `user.name=A` 若经 HTTP 层解析为 `['user_name' => 'A']`，则读取 `user_name`。表单 `user[name]=A` 解析为嵌套数组时，用 `user` 对象下的 `name` 属性接收，见[来源验收](#cases)。

**字段路径。** 读取和调试组装都保留逐层的键与列表下标。生成错误路径或文档展示路径时，普通键用点连接，列表下标用 `[0]`。空键或包含 `.`、`[`、`]` 的字面键用方括号包住 JSON 字符串，直接接在父路径后，字符串内的引号等按 JSON 转义。路径只用于展示和定位，不能反向解析为取值指令。

例如 `{"user.name":"A","user":{"name":"B"}}` 中，两个字段的路径分别为 `["user.name"]` 和 `user.name`。列表中某项的字面键 `product.id` 显示为 `items[0]["product.id"]`。

`HEADER`、`ROUTE`、`FILE` 也可指定读取键，例如 `#[Param(from: ParamFrom::HEADER, key: 'X-Token')]`。`RAW_POST` 始终读取 HTTP 提供的完整正文，不按键提取内容。

### 同层重复映射

同一方法顶层（含所有根 DTO 展开的属性）或同一对象内部，两个字段的有效来源有交集且在该来源读取相同位置时，扫描抛出 `Annotation`，指出两个声明（根 DTO 带形参名）、位置和来源。按字段覆盖后的候选来源逐个检查，嵌套对象和列表元素继承所属对象的来源。一般按外部键精确查重，HTTP 请求头忽略大小写。`RAW_POST` 不参与按键查重。XML 按[XML 字段映射](#xml)区分直接子元素、属性和当前节点文本。包装列表占用外层元素名。

| 两个字段的读取方式 | 结果 |
| --- | --- |
| `userId` 和 `operatorId` 都读取 JSON 的 `user_id` | 拒绝 |
| 一个读取查询串的 `id`，另一个读取请求头的 `id` | 允许，来源不同 |
| 一个继承 `[GET, POST]` 的 `id`，另一个指定 `POST` 的 `id` | 拒绝，表单来源重叠 |
| `billing.id` 与 `shipping.id` | 允许，属于不同 DTO 层级实例 |
| 前置方法和 action 分别读取 JSON 的 `id` | 允许，方法独立绑定，不跨方法查重 |

**HTTP 错误定位。** 保留按外部键构成的字段路径。同一路径在多个来源或方法中出现时，错误信息还应能区分来源和所属方法。例如查询串和请求头的 `id` 分别显示为 `GET.id`、`HEADER.id`，前置方法和 action 同读 `JSON.id` 时标明失败的方法。多来源均缺键时，诊断按声明顺序列出候选来源。`formatMessage()` 省略当前字段的方法和来源前缀，保留[跨来源关联字段](binding.md#placeholders)的来源。业务按[绑定错误](binding.md#errors)读取 `methodName` 和 `source`。

XML 属性用 `@` 标记，当前节点文本用 `#text` 标记，例如 `merchant.@id`、`amount.#text`、`products[0].@id`。列表以字段的外部键加下标定位，包装内的元素名不再额外占一层。`@`、`#text` 是 XML 位置的显示方式，不是 `key` 表达式。只有确定来源为 XML 时才使用这两种标记。多来源全部缺键时，各层统一用普通外部键，省略 `key` 的字段用 PHP 字段名。

### 外部键与同级引用示例

```php
class ImportOrderRequest extends AbstractDto
{
    #[Param(key: 'order_type')]
    public int $orderType;

    #[Param(key: 'return-reason', validate: [
        new WhenFieldIn(
            field: 'orderType',
            values: [2],
            then: [new Required(), new NotEmpty()],
            strict: true,
        ),
    ])]
    public ?string $reason = null;

    #[Param(key: 'line-items')]
    #[ListItems(ImportLineDto::class)]
    public array $items;
}

class ImportLineDto extends AbstractDto
{
    #[Param(key: 'product-id')]
    public int $productId;
}
```

假设接口从 JSON 取值，收到 `{"order_type":2,"return-reason":"退货","line-items":[{"product-id":7}]}`。`WhenFieldIn` 引用同一 DTO 内的 `orderType`。业务代码读取 `$request->items[0]->productId` 得到 `7`，`$request->toArray(only: ['orderType'])` 得到 `['orderType' => 2]`。

直接构造同一份订单时使用 `new ImportOrderRequest(['orderType' => 2, 'reason' => '退货', 'items' => [['productId' => 7]]])`。将 `productId` 换成 `product-id` 会因元素缺少 `productId` 而构造失败。`new ImportOrderRequest($request->toArray())` 可直接按各层属性名恢复。

HTTP 退货请求未提交原因或提交 `null`，失败规则为 `Required`，提交空串时为 `NotEmpty`。两者都定位到 `return-reason`。其他订单类型不执行这两条规则。若第一项缺少商品编号，HTTP 错误路径为 `line-items[0].product-id`。文档中的条件说明使用客户提交的 `order_type`。跨字段规则只能引用同级 PHP 属性名，写成 `field: 'order_type'` 属于声明错误。引用范围见[规则组](validation.md#groups)。

<a id="xml"></a>
## XML 字段映射

`ParamFrom::XML` 用于常规业务报文。默认从根元素的**直接子元素**按外部键取值，名称区分大小写，不校验根名，不把根名计入字段路径。嵌套 DTO 在对应子元素上重复此约定，不查找任意深度的同名节点。`<order/>` 是合法的空根，未出现的子字段按缺键处理。仅含文本的根可由 `XmlText` 读取。按子元素映射时，根中只有非空白文本或存在混合内容均报 `parse.xml`。空正文同样报 `parse.xml`。

### 三个可选的映射注解

XML 请求字段注解位于 `Attributes\Xml`，仅补充 `Param` 的读取方式，不指定来源。普通子元素无需额外标注。前置方法可以用 `#[OnRequest(paramFrom: ParamFrom::XML)]` 指定顶层来源，嵌套字段仍不允许另设 `from`。

[XmlAttribute](../../src/Attributes/Xml/XmlAttribute.php) · [XmlText](../../src/Attributes/Xml/XmlText.php) · [XmlItem](../../src/Attributes/Xml/XmlItem.php)

| 声明 | 在当前元素上读取 | 例子 |
| --- | --- | --- |
| `#[Param]` | 至多一个同名直接子元素，`key` 省略时用 PHP 字段名 | `<orderNo>001</orderNo>` 读到 `'001'` |
| `#[Param(key: 'id')] #[XmlAttribute]` | 当前元素的属性，未声明属性为缺键，属性值为空时命中 `''` | `<merchant id="7"/>` 读到 `'7'` |
| `#[Param] #[XmlText]` | 当前元素自身的文本及 CDATA，按文档顺序拼接，不含后代文本 | `<amount currency="CNY">19.90</amount>` 读到 `'19.90'` |
| `#[Param(key: 'id')] #[ListItems]` | 直接子元素中全部 `id`，按出现顺序组成列表。没有匹配项为缺键，仅一项也保留列表 | `<id>7</id>` 读到 `['7']` |
| `#[Param] #[ListItems] #[XmlItem('id')] public array $ids;` | `ids` 为唯一的包装元素，只读取其直接子元素 `id` | `<ids><id>7</id></ids>` 读到 `['7']` |

字段标记只在实际使用 XML 时生效。JSON 等其他 HTTP 来源仍按[外部键](#keys)的外部键读取。`new` 与 `validate()` 各层都用 PHP 属性名。`XmlItem` 的名称只指定包装内的元素名，不改变字段名、元素类型或同级引用。

**扫描约束。** 违反以下约定时抛出 `Annotation`。

- 一个字段最多附加一个 XML 标记，不能单独使用。`XmlAttribute`、`XmlText` 只修饰标量 `Param`（含具体 `BackedEnum` 及可空类型）。`XmlAttribute` 沿用 `key`，`XmlText` 读取自身，不允许指定 `key`。
- `XmlItem` 可用于 action、前置方法的普通形参及 DTO 属性，须同时声明 `Param` 和 `ListItems`，名称必须是非空、无命名空间的元素名，不支持路径表达式。其余元素配置仍遵守[列表与普通数组](binding.md#lists)。
- 对实际使用 XML 的每一层，属性可与子元素或文本共存。同层最多一个 `XmlText`，且不能同时映射 XML 子元素。其他来源的字段不占用 XML 位置。按方法独立检查，属性与同名子元素是不同位置。

### 普通形参与嵌套 DTO

普通形参可直接读取根元素的属性和文本。例如 `<amount currency="CNY"><![CDATA[19.90]]></amount>` 调用下例时，两个实参分别为 `'CNY'` 和 `'19.90'`。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::XML)]
public function quote(
    #[Param] #[XmlAttribute] string $currency,
    #[Param(validate: [new Decimal(2)])] #[XmlText] string $value,
): void {
    $this->writeJson(200, [$currency, $value]);
}

#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::XML)]
public function delete(
    #[Param] #[ListItems(type: ParamType::INT)] #[XmlItem('id')]
    array $ids,
): void {
    // <request><ids><id>1</id><id>2</id></ids></request> 得到 [1, 2]。
    $this->writeJson(200, $ids);
}
```

订单示例同时包含嵌套金额、商品属性和包装列表。PHP 示例省略导入，命名空间见[注解约定](controller.md#attributes)。

```xml
<order>
    <orderNo><![CDATA[001]]></orderNo>
    <amount currency="CNY">19.90</amount>
    <products count="1">
        <product id="7"><quantity>2</quantity></product>
    </products>
</order>
```

<details>
<summary>查看代码 · 订单 XML 的嵌套金额和商品明细</summary>

```php
class XmlAmount extends AbstractDto
{
    #[Param]
    #[XmlAttribute]
    public string $currency = 'CNY';

    #[Param(validate: [new Decimal(2)])]
    #[XmlText]
    public string $value = '0.00';
}

class XmlProduct extends AbstractDto
{
    #[Param(key: 'id', validate: [new Required()])]
    #[XmlAttribute]
    public int $productId;

    #[Param(validate: [new Min(1)])]
    public int $quantity = 1;
}

class OrderInput extends AbstractDto
{
    #[Param]
    public string $orderNo;

    #[Param]
    public XmlAmount $amount;

    #[Param(validate: [new NotEmpty()])]
    #[ListItems(XmlProduct::class)]
    #[XmlItem('product')]
    public array $products;
}

#[ApiGroup('订单接入')]
class ImportOrders extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::XML)]
    public function create(#[Param] OrderInput $order): void
    {
        $this->writeJson(200, $order->toArray());
    }
}
```

</details>

`$order->orderNo` 保留前导零，`$order->amount->value` 为 `'19.90'`，`$order->products[0]->productId` 和 `quantity` 分别为整数 `7`、`2`。`products` 的 `count` 不进入 DTO，列表长度由实际的 `product` 节点数决定。将接口来源换成 JSON，以下报文交付相同的字段值。业务数组则用 `productId` 代替 `id`。

```json
{"orderNo":"001","amount":{"currency":"CNY","value":"19.90"},"products":[{"id":7,"quantity":2}]}
```

### 空节点、空列表与提交状态

下面列出[绑定顺序](binding.md#order)第 1 步获得的输入。`<x/>` 与 `<x></x>` 等价，实际出现的节点先算命中。对象以 `stdClass` 保留形态，列表为连续 PHP 数组。标量先读取字符串，不自动裁剪、转换或推断 `null`。

| 字段与 XML | 交给后续输入处理的值 | 无额外输入处理时的结果 |
| --- | --- | --- |
| 标量 `<x/>`、`<x>  </x>`、`<x>0</x>` | `''`、两个空格、`'0'` | `string` 原样保留。`?int` 收到 `''` 仍报 `type.int`，若要清空可用 `treatAsNull: ['']` |
| 不含 `XmlText` 的嵌套 DTO，`<x/>` 或只有格式化空白 | 空对象 | 即使可空也创建实例，父层已提交。子字段按缺键执行默认值与规则 |
| 含 `XmlText` 的 DTO，`<x/>` | 含文本字段 `''` 的对象 | 文本字段已提交。缺少属性仍按缺键处理。纯空格文本原样保留 |
| 普通 `#[Param] array`，`<x><enabled>1</enabled></x>` | 对象结构 | 交付 `['enabled' => '1']`，不推断子字段类型。空节点交付空关联数据，`containerType()` 为 `'object'` |
| 无包装的 `#[Param(key: 'id')] #[ListItems]`，没有 `id` | 缺键 | 使用默认值或按[绑定错误](binding.md#errors)检查交付，未提交 |
| 无包装的 `<id/>` 或有包装的 `<ids><id/></ids>` | 单元素列表。普通元素为 `['']`，对象元素为 `[{}]`（有 `XmlText` 时同上） | 标量整数在第 0 项转换失败。对象元素仍执行子字段规则 |
| `XmlItem('id')` 对应的 `<ids/>` 或仅有格式化空白 | `[]` | 已提交空列表，可清空关联。缺少整个包装节点才是缺键 |

**自动创建不生成 XML 节点。** 上例缺少 `amount` 时，按[嵌套对象](binding.md#objects)保留子 DTO 的完整字段定义，用空输入数组 `[]` 绑定子层，`value` 用默认值 `'0.00'`。父层 `amount` 与子层 `value` 均未提交。提交 `<amount/>` 时，`value` 的输入为 `''`，在 `amount.#text` 报 `Decimal` 失败。若移除该规则，父层 `amount` 与子层 `value` 均已提交。显式的 `treatAsMissing`、`treatAsNull` 和 `preHandler` 仍按[绑定顺序](binding.md#order)生效。

### 结构错误与复杂协议

- 普通字段或包装元素出现多次时拒绝，不能只取第一项或最后一项。普通 `array` 只接收按唯一子元素名组织的关联数据，逐层保留叶子文本，不把重复键自动合并为列表。需要属性、文本与子字段约束时显式声明 DTO。
- `XmlItem` 忽略包装元素自身的普通属性，不用 `count` 等属性推断或核对数量。元素 DTO 仍可通过 `XmlAttribute` 读取每一项的属性。包装内只能出现声明的直接子元素及格式化空白。名称不符、混入其他子元素或非空文本报 `type.list`，不可当作空列表。一般 DTO 仍忽略额外的普通字段。
- 同一元素含非空白文本和子元素属于不支持的混合内容。标量不拼接后代文本。没有 `XmlText` 的对象不把纯文本当成空对象。错误定位见[绑定错误](binding.md#errors)。
- 自动映射不加载外部实体，拒绝 DTD、命名空间及 `xsi:nil`，不自动切换为原文处理。注释或 CDATA 中的字面文本不构成 DTD 声明。

**XML 映射错误在读取当前字段时报告。** 提取对象或列表时，须先按声明识别其内部节点，遇到重复标量、错误包装等无法映射的结构立即失败。此时还未运行本层规则或该字段的预处理器。子字段的类型转换、预处理与校验仍在递归进入子层时执行。未读取的其他字段和方法不提前映射。

需要校验根名、使用命名空间、XPath、XSD、SOAP、混合内容或按协议验签、解密时，由业务显式读取 `RAW_POST`，自行解析。大文件可另用流式导入流程。以下 `PartnerXml` 由业务提供，返回按各层 PHP 属性名组织的数组，`validate()` 复用现有规则与提交状态。自定义解析异常由业务处理。

```php
#[Api(allowMethod: HttpMethod::POST)]
public function callback(
    #[Param(from: ParamFrom::RAW_POST)] string $body,
): void {
    $data = PartnerXml::parse($body);
    $order = OrderInput::validate($data);
    $this->writeJson(200, $order->toArray());
}
```

### XML 的请求级读取

`RequestInput` 按[来源优先级](#priority)延迟创建 `XmlInput`。每次分发只保留一份 DOM，按当前方法的生效字段提取，业务回调只能取得映射后的输入。

- 用 DOM 解析完整正文。空正文直接报 `parse.xml`。禁用网络访问，不启用实体替换选项、外部 DTD 加载或 XInclude，按实际文档节点拒绝 DTD 和命名空间。不在原文中搜索关键字判定结构。
- 不修改 libxml 的错误收集模式。若解析前 `libxml_get_last_error() === false`，在 `finally` 中调用 `libxml_clear_errors()`，关闭内部收集时也清理最后一次错误。若已有错误，不清空调用方的记录。此时解析可能覆盖最后一次错误，开启收集时还可能追加记录。同一 Worker 内的协程可能共享这些状态，组件不提供隔离。调用方应在自己的解析范围内读取并清理错误、恢复模式，避免在此期间切换协程。
- 只遍历当前元素的直接子节点，按文档顺序读取文本、CDATA 和子元素，忽略注释及处理指令。用 `hasAttribute()` 区分属性不存在和空串。不得将整棵 DOM 经 JSON 往返转换或用后代节点搜索代替逐层读取。
- [绑定顺序](binding.md#order)第 1 步，`XmlInput` 按字段声明提取字符串、对象或列表。为对象保留 `stdClass` 形态，按 XML 外部位置组织成员，例如 `amount` 对应 `{"@currency":"CNY","#text":"19.90"}`。外层列表只用 `products`，不额外包一层 `product`。提取当前字段时按[XML 字段映射](#xml)检查其内部节点结构，失败立即按[绑定错误](binding.md#errors)定位。此时不转换标量、不运行子字段处理器或规则，也不创建 DTO。
- `ArgumentBinder` 随后按正常顺序对当前字段执行一次预处理、匹配与绑定。子层按当前有效容器中的 XML 位置读取，处理器返回新容器后以该返回值为准。自动创建时传入完整子字段定义和空输入 `[]`，不凭空补 `#text`。元素及子字段的转换、规则和最终交付仍在[绑定顺序](binding.md#order)规定的阶段执行。

<a id="cases"></a>
## 验收 · 入口与查询

### 普通形参的取值与校验

下表使用[方法签名](controller.md#signature)、[规则组](validation.md#groups)的签名，除标明 POST 的用例外，另列的独立声明均为 GET action。记录业务方法实际收到的参数列表。校验失败时不调用方法。

| 声明与输入 | 预期结果 |
| --- | --- |
| `search` 仅传 `q=book`，另有未声明的 `extra=1` | 位置参数为 `[1, 20, 'book']`，不传入 `extra` |
| `search(#[Param] string $account, #[Param] int $page = 1)` 只传 `account=A` | 交付 `['A', 1]`。另测将 `$page = 1` 写在 `$account` 前的签名，PHP 将其视为必需形参，反射无默认值时缺页码即交付失败，不恢复 `1` |
| `search?page=0&pageSize=bad` | `pageSize` 转换失败，`ruleClass` 为 `null`。`page` 的 `Min` 尚未运行 |
| `search?page=0&pageSize=50` | 转换全部成功，报告 `page` 的 `Min` 失败 |
| `range?min-price=2&max-price=10`，再将上限改为 `2` | 先交付整数 `[2, 10]`，第二次在 `max-price` 报 `GreaterThanField` 失败。引用名为 `minPrice` |
| `detail(#[Param(validate: [new Required()])] int $id = 1)` 缺键 | 默认值不满足 `Required`。显式传 `id=0` 时交付 `[0]` |
| `filter(#[Param] bool $enabled)` 分别传 `false`、`0`、`off` 三个字符串 | 前两次交付 `[false]`，最后一次转换失败 |
| `batch(#[Param] array $ids)` 收到 `ids[]=1&ids[]=2&other=3` | 只有一个实参 `[['1', '2']]`。不展开数组，不推断元素类型 |
| `find(#[Param(validate: [new MinLength(2)])] ?string $q = null)` 缺键 | `MinLength` 失败。显式在规则组加入 `Optional` 后交付 `[null]` |
| [列表与普通数组](binding.md#lists) `batchDetail` 分别提交 `ids[]=1&ids[]=2`、`ids[]=0` 和 `ids[]=bad` | 依次收到一个整数列表实参、在 `ids[0]` 报 `Min`、在同一路径报 `type.int`。仅去掉 `ListItems` 后保留原字符串元素 |
| [列表与普通数组](binding.md#lists) `quote` 提交 POST JSON `{"items":[{"productId":7},{"productId":8,"quantity":2}]}` | 两个独立的 `OrderItemDto`，数量分别为 `1`、`2`，`hasProvided('quantity')` 分别为 `false`、`true`。第二项数量改为 `0` 时在 `items[1].quantity` 报 `Min`。直接提交顶层列表仍失败 |
| 给普通形参或 DTO 属性单独标注 `ListItems`、在 `string` 上附加 `ListItems`，或使用 `ListItems(UserDto::class, validate: [new Required()])` | 均在扫描时拒绝。另测 `#[Param] #[ListItems] ?array $ids = null`，缺键交付 `null`，非连续下标报 `type.list` |

### 根 DTO 与形参中的嵌套对象

下例放在独立控制器中，复用[订单响应示例](document.md#orders)的 `AddressDto`。`sender` 与 `receiver` 是同级字段，各自在本对象内校验地址。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function calculateFreight(
    #[Param(key: 'sender', validate: [new Required()])] AddressDto $sender,
    #[Param(key: 'receiver', validate: [new Required()])] AddressDto $receiver,
    #[Param(validate: [new Min(1)])] int $weight,
): void {
    // $sender 和 $receiver 独立，$weight 单位为克。
}
```

```json
{
    "sender": {"province":"广东省","city":"深圳市","address":"南山路1号"},
    "receiver": {"province":"广东省","city":"广州市","address":"中山路2号"},
    "weight": "500"
}
```

| POST JSON 请求或声明变体 | 应断言的行为 |
| --- | --- |
| 上例原样提交，再让两个地址的内容完全相同 | 两次均依次交付两个不同的 `AddressDto` 实例和整数 `500`。各自记录子字段，修改其中一个实例不影响另一个 |
| 去掉 `receiver`，再分别改为 `{}` 和 `[]` | 缺键在 `receiver` 报 `Required`。空对象通过外层规则，在 `receiver.province` 报 `NotEmpty`。空列表在 `receiver` 报 `type.object`，尚未执行本层规则 |
| 仅将 `receiver` 的外部键改为 `key: 'shipTo'`，按新键提交且城市为空串 | 报错路径为 `shipTo.city`。即使额外提供顶层 `city` 或 `receiver.city` 也不补值 |
| 对照[方法签名](controller.md#signature)，分别给 `#[Param] SettingsDto $settings` 和 `#[Param(key: 'settings')] SettingsDto $settings` 提交 `{"notification":false}` | 前者 `notification` 为 `false` 且已提交。后者缺少 `settings`，自动创建后 `notification` 仍为 `true`，`hasProvided('notification')` 为 `false` |
| 对 `#[Param(key: 'settings')] SettingsDto $settings` 和同类型映射属性分别执行[嵌套对象](binding.md#objects)的必填、非空与跳过用例 | 字段规则与交付结果相同。将 `language` 设为必填，缺键且外层 `Optional` 命中时仍在 `settings.language` 失败 |
| [嵌套对象局部更新](dto.md#partial) `updatePreferences` 的路由 `id=8`，依次提交 `{}`、`{"settings":null}`、`{"settings":{}}`、`{"settings":{"unknown":1}}` 和 `{"settings":{"notification":false}}` | 前四次不写入，仅最后一次调用 `updateSettings(8, ['notification' => false])`。另用根 DTO `UpdateUserRequest` 重测，显式 `null` 可由 `hasProvided('settings')` 识别并清空 |
| 根 DTO 与另一根 DTO、普通字段、`ROUTE` 或 `FILE` 并列，每个形参标注 `#[Param]`，互换参数顺序 | 按签名交付。若两个参数同时读取 `GET.id`，扫描报告两处声明。分别读 `GET.id` 和 `JSON.id` 则允许 |
| 根 DTO 以 `[GET, JSON]` 为默认来源，查询串 `state=0`，JSON 提交 `{"state":1,"page":2}` | 逐字段选择。`state` 取 GET 的 `0`，`page` 取 JSON 的 `2` |
| 同样的来源列表用于 `key: 'filter'` 的对象，GET 提交 `filter[state]=0`，JSON 提交 `{"filter":{"page":2}}` | 整个 `filter` 选中 GET，`page` 按缺键处理。若为必填，错误定位到 `GET.filter.page` |

### 直接交付文件

用[多来源示例](#mixed)的 `FileController`，各行独立测试 POST 请求，除指定字段外均提供合法值。

| 声明或输入 | 应断言的结果 |
| --- | --- |
| `create` 上传 1024 字节的文件，再改为 1025 字节 | 首次收到与 `getUploadedFile('file')` 相同的实例，第二次在字段 `file` 上报 `IsFile`。别名 `Upload` 与完整类名等效 |
| `create` 缺文件，或分别传单元素文件数组、部分上传的文件 | 缺失时 `IsFile` 校验失败。后两者在读取阶段失败，均不调用方法 |
| `update` 只提交 `title=A`，另测提交同名文本字段 `cover` | 两次均按位置交付 `['A', null]`，不从普通表单字段取文件。文档只提供 `title` 和文件控件 `cover` |
| `update` 的 `cover` 为 `UPLOAD_ERR_NO_FILE`、`UPLOAD_ERR_PARTIAL` | 前者交付 `null`，后者报 `input.upload`。可空性不掩盖上传失败 |
| `create(Upload $file)` 缺少注解、`#[Param] Upload $file` 继承 POST 来源、`FILE` 形参声明为数组，或根 DTO 形参缺少 `#[Param]` | 各自扫描失败。普通形参和根 DTO 文件属性共用[多来源示例](#mixed)的文件约束 |

### 通道 DTO 的复用与嵌套验收

使用[DTO 继承](dto.md#inheritance)的示例。`FormPassageDetail` 和 `ContentOnly` 分别作为独立 POST 表单接口的根 DTO，涉及 `content` 的表单用例除特别说明外均提交 `content=hello`。扫描失败的变体在独立控制器中测试。

| 声明与输入 | 预期结果 |
| --- | --- |
| `passageInfo` 和 `update` 的查询串均有 `passageId=123`，更新表单另有 `passageId=999` | 两个入口都得到整数 `123`。更新时只导出 `content` 写入，文档中编号只出现一次，来源为 `GET` |
| `update` 只在表单传编号，或查询串传 `passageId=0` | 前者不回退到表单，后者保留父类的 `Min(1)`。两者均不调用 action，异常方法为 `update`、来源为 `GET`、路径为 `passageId` |
| `FormPassageDetail` 的查询串有 `passageId=123`，表单有 `passage_id=0` | 交付 `passageId=0`，不执行父类的 `Min`。文档只展示新编号键。删除表单编号后失败，路径为 `passage_id` |
| `ContentOnly` 的查询串和表单都传编号 | 两处编号均忽略。`hasProvided('passageId')` 为 `false`，实例的 `passageId` 仍为 `0`，无参 `toArray()`、`FILTER_PROVIDED` 和 JSON 均只含 `content` |
| `ContentOnly` 的 `content` 新增 `RequiredIf('passageId', 1)`，或从 `PassageInfo` 派生并取消其唯一字段的映射 | 前者引用未映射属性，后者没有有效请求字段。均在扫描时抛出 `Annotation` |
| `CopyPassage` 输入 `{"passageId":"123","targetId":123}`，再将目标改为 `456` | 首次在 `targetId` 报 `DifferentFromField` 失败，第二次通过。将 `CopyPassage` 改成继承 `PassageRef` 并移除 `use HasPassageId` 后结果相同 |
| `NestedPassageDetail` 输入 `{"passage":{"passageId":123},"content":"hello"}` | 外层 `hasProvided('passage')` 为真、`hasProvided('passageId')` 为假，内层 `hasProvided('passageId')` 为真 |
| 上例将编号改为 `0`，或把编号移到外层、保留 `"passage":{}` | 均定位到 `passage.passageId`，来源为 `JSON`。内层不向外查找编号。外层规则若引用 `passageId` 或 `passage.passageId`，扫描失败 |
| 将 `$passage` 改为 `PassageInfo`，或在嵌套使用的 Trait 字段上显式声明 `from` | HTTP 入口扫描抛出 `Annotation`，指出 `passage.passageId`。作为列表元素使用时同样拒绝 |
| `update` 同时收到 `passageId=0`、`content=`，随后把编号改为 `abc` | 首次依据当前反射顺序报告先遇到的 `Min` 或 `NotEmpty`。第二次在准备阶段先报编号转换错误，两条规则均未执行 |

### 需要导出筛选条件的订单查询

订单查询允许 POST 请求同时携带查询参数和表单字段。分页直接使用 DTO 属性，查询条件仅导出允许筛选、实际提交且当前值非 `null` 的字段。

<details>
<summary>查看代码 · 订单筛选条件的 DTO 与查询方法</summary>

```php
class OrderQuery extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    #[Param(validate: [new Between(1, 50)])]
    public int $pageSize = 10;

    #[Param]
    public ?int $agentId = null;

    #[Param]
    public ?string $orderNum = null;

    #[Param(from: ParamFrom::HEADER, key: 'x-channel')]
    public ?string $channel = null;
}

class OrderController extends AnnotationController
{
    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: [ParamFrom::GET, ParamFrom::POST],
    )]
    public function orderList(#[Param] OrderQuery $request): void
    {
        $where = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED | AbstractDto::FILTER_NOT_NULL,
            only: ['agentId', 'orderNum'],
        );
        // 业务查询另取 $request->page、$request->pageSize 和 $request->channel。
    }
}
```

</details>

| 请求输入 | 校验、交付与导出 |
| --- | --- |
| POST，未提交字段 | 通过，分页为 `1`、`10`，`$where` 为 `[]` |
| 查询串 `agentId=7`，表单 `agentId=8&page=2` | 通过，`page` 为整数 `2`，`$where` 为 `['agentId' => 7]` |
| 查询串分别给出 `pageSize=1`、`pageSize=50`、`pageSize=0`、`pageSize=-1` | 前两项通过，后两项违反下界 |
| 查询串 `pageSize=51`，表单 `pageSize=10` | 校验失败，不使用表单值重试 |
| 查询串和表单都有 `x-channel`，请求头未提供该键 | `channel` 为 `null`。补上请求头 `x-channel: web` 后只交付 `'web'` |
| GET 请求，即使查询字段全部合法 | HTTP 方法检查失败，不调用 action |
| 另以 JSON 来源复用 `OrderQuery`，提交 `{"agentId":null,"orderNum":"0"}` | `hasProvided('agentId')` 为 `true`，`$where` 只含 `['orderNum' => '0']`。若只用 `FILTER_PROVIDED`，则还会导出 `agentId => null` |

补充用例覆盖独立形参和来源冲突。

| 声明与输入 | 预期结果 |
| --- | --- |
| `#[Param] ?string $targetUrl = null` 继承上例来源，查询串与表单给出不同值 | 形参接收查询串的值，文档按 GET、POST 排列。业务可使用该形参重定向 |
| `?string $id = null` 的 `#[Param]` 声明 `from: [ParamFrom::GET, ParamFrom::COOKIE], treatAsMissing: ['']`，Cookie 含 `id=7` | 查询串缺键时交付 `'7'`，查询串为 `id=` 时交付 `null` |
| `Api` 或 `OnRequest` 的 `paramFrom` 含 `HEADER` 或 `ROUTE` | 扫描报 `Annotation`，即使未被字段使用。改为在字段上单独指定则合法 |
| 方法 `paramFrom`、根 DTO 或字段 `from` 分别传 `[]`、`[GET, GET]` 或含非枚举元素的数组 | 均在扫描时报 `Annotation`，指出声明位置 |
| 三处分别传 `[3 => GET]` 和 `['first' => COOKIE, 2 => GET]` | 规范化为 `[GET]` 和 `[COOKIE, GET]`。必填字段全部缺键时前者 `source` 为 `ParamFrom::GET`，后者为 `null` 且诊断按 COOKIE、GET 排列 |
| 字段来源为 `[RAW_POST, GET]`、`[ROUTE, GET]` 或 `[FILE, POST]` | 均在扫描时拒绝。不同字段分别使用 `POST` 和 `FILE` 时允许上传 |
| 字符串字段读取 `X-Channel`，`x-channel` 提供 `['', 'web']`，候选顺序为 HEADER、GET，查询串也有值 | 命中首值 `''`。若配置 `treatAsMissing: ['']` 则按缺失处理，不再读取第二个值或查询串 |
| [Swoole 解析原始报文](../../tests/Binding/HeaderTest.php)，依次收到 `X-Token: 0`、`x-token: a,b`、`X-Token: 0` | 同一请求中，前置方法的 `?string` 取 `'0'`，action 的 `?array` 取 `['0', 'a,b', '0']`，保留顺序、重复值和逗号 |
| [同名请求头](#headers)的 `stores` 未收到任何请求头，或分别收到 `X-Token` 的 `['a', 'b']`、`X-Tag` 的 `['a,b']` 和 `X-Store-Id` 的 `['12', '34']` | 缺失时使用默认值 `null`、`null`、`[]`。有值时分别交付 `'a'`、`['a,b']`、`[12, 34]`。第二个 ID 改为 `'x'` 报 `type.int`，改为 `'0'` 在 `Min` 失败，路径均为 `X-Store-Id[1]` |
| `array` 字段候选顺序为 HEADER、GET，配置 `treatAsMissing: [['']]`，查询串提供列表 | 请求头缺键才读查询串。`['']` 命中后按缺失处理，不回退。`['0']` 保留原值 |
| `X-Tag` 配置 `preHandler: 'array_reverse'` 和 `#[ListItems(validate: [new NotEmpty()])]`，收到 `['', 'b']` | 整个数组只逆序一次，空串在 `X-Tag[1]` 失败 |
| 同一方法两个字段分别读取 `HEADER.X-Id` 和 `HEADER.x-id` | 扫描失败。改为 `ROUTE.id` 和 `GET.id` 后独立取值 |
| `#[Param] #[ListItems(type: ParamType::INT)]` 继承 `[GET, COOKIE]` | 在扫描时抛出 `Annotation`。显式覆盖为 `GET` 后，查询参数 `ids[]=1` 交付 `[1]` |
| POST JSON 的订单号按[JSON 容器形态](binding.md#json)分别用字符串形参和 DTO 字段接收 | 两个相邻的超长整数交付为两个不同的十进制字符串。改用 `int` 后，两种声明均在 `JSON.orderNo` 失败 |
| 同一 DTO 分别用于默认来源为 `JSON` 和 `[GET, POST]` 的两个 POST 接口 | 两个接口各自继承来源。交换扫描及调用顺序，文档和交付结果保持不变 |
| [方法默认来源](#defaults)的 `MerchantController::search` 收到查询串 `page=2`、表单 `page=3&keyword=book` 和请求头 `x-channel: web` | `self::FORM_SOURCES` 与内联数组等价。交付 `2`、`'book'`、`'web'`。同名表单字段不能覆盖请求头 |

### 表单内的 JSON 字符串

`Administrator::updateAccessModule` 使用表单传递权限配置。可将形参声明为 `#[Param] string $permissions`，接口使用 `allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST`。以表单解码后的字段值为准。

| `permissions` 表单值 | 框架交付 | 业务处理 |
| --- | --- | --- |
| `{"view":1}` | 原样交付字符串 | 解码并检查权限键和值 |
| `{` | 仍交付字符串，不触发 JSON 请求体解析 | 业务可拒绝格式错误的配置 |

也可在绑定阶段要求权限配置为 JSON 对象。[字段预处理](binding.md#handler)的 `InputHandler::permissions` 保留对象形态，由返回类型 `\stdClass` 限定根节点。按[规则对照表](validation.md#rules)将对象交付为 PHP 数组，业务仍须检查权限键、取值与授权。若直接解码成关联数组，`{}` 和 `[]` 都会得到 `[]`，此后无法区分。以下两个接口分别接收表单权限和批量编号。`savePermissions`、`applyBatch` 由业务实现。

```php
class BatchAccess extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function update(
        #[Param(preHandler: [InputHandler::class, 'permissions'])]
        #[ParamDoc('权限配置，提交 JSON 字符串', examples: '{"ordersView":1}')]
        array $permissions,
    ): void {
        $this->savePermissions($permissions);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function batch(#[Param] BatchIds $request): void
    {
        $this->applyBatch($request->ids);
    }
}
```

| 输入 | 预期结果 |
| --- | --- |
| 表单 `permissions` 是字符串 `{"ordersView":1}` 或 `{}` | 处理器分别返回含属性的对象和空对象，形参分别收到 `['ordersView' => 1]` 和 `[]` |
| 表单 `permissions` 是字符串 `[]`、`[1]`、`123` 或 `null` | 处理器返回类型要求 `\stdClass`，在 `POST.permissions` 报 `input.preHandler`，原因为 `TypeError` |
| 表单 `permissions` 是 `{` | 同一字段报 `input.preHandler`，原因为 `JsonException`。以上失败均不调用 `savePermissions` |
| JSON 的 `ids` 分别为 `"1,2"`、`["1","2"]` | 每次对整个字段调用一次 `ids`，两次都交付 `[1, 2]` |
| `ids` 为 `""` 或 `"1,,3"` | 分别在 `ids[0]`、`ids[1]` 报 `type.int`，空元素保留原下标 |
| `ids` 为 `"1,abc"` | `ids[1]` 的 `type.int` 转换错误，元素规则尚未执行 |
| `ids` 为 `"0"` 或 `"1,0"` | 分别在 `ids[0]`、`ids[1]` 报 `rule.Min` |
| `ids` 为 `false` | `ids` 的 `input.preHandler` 失败，未进入列表检查 |
| `ids` 为 `{"0":"1"}` | 按[JSON 容器形态](binding.md#json)传入 `stdClass`，处理器只接受字符串或数组，在 `ids` 报预处理失败 |

### 表单列表与嵌套对象

以下接口采用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]`，唯一形参为 `#[Param] BatchForm $request`。`SettingsDto` 沿用[嵌套对象](binding.md#objects)的声明。表单以 HTTP 提供的数组为准，示例直接展示方括号以便阅读。

<details>
<summary>查看代码 · 表单中的用户对象和批量记录</summary>

```php
class FormUser extends AbstractDto
{
    #[Param]
    public string $name;
}

class BatchItem extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $id;

    #[Param]
    public SettingsDto $settings;

    #[Param]
    #[ListItems(type: ParamType::INT)]
    public array $roles = [];
}

class BatchForm extends AbstractDto
{
    #[Param]
    #[ListItems(type: ParamType::INT)]
    public ?array $ids = null;

    #[Param]
    public ?FormUser $user = null;

    #[Param]
    #[ListItems(BatchItem::class)]
    public ?array $items = null;
}
```

</details>

| 独立输入（默认表单） | 预期结果 |
| --- | --- |
| `ids[0]=1&ids[1]=2` 或 `ids[]=1&ids[]=2` | HTTP 解析为连续列表，两种写法均交付整数列表 `[1, 2]` |
| 省略 `ids`、`ids=`、`ids[]=` | 依次为 `null` 且未提交、`ids` 报 `type.list`、`ids[0]` 报 `type.int`。后两者的原始值分别是 `''` 和 `['']` |
| 同一 DTO 改读 JSON，分别提交 `{"ids":[]}`、`{"ids":null}` | 依次交付 `[]` 与 `null`，两次 `hasProvided('ids')` 均为 `true` |
| `ids[1]=2` | 在 `POST.ids` 报 `type.list`，不重排下标 |
| `user[name]=Tom` | `$request->user->name` 为 `'Tom'`，子字段只读 `user` 内的数据 |
| `items[0][id]=1` | `items[0]` 为 `BatchItem`，`id` 为整数 `1`，自动创建 `settings`，`roles` 默认为 `[]`。该元素只记录 `id` 已提交 |
| `items[0][id]=1&items[0][roles][]=7&items[0][settings][notification]=0` | 角色列表为 `[7]`，通知开关为 `false`，`settings` 和 `roles` 均登记为已提交 |
| 客户端把 `items: [{}, {id: 2}]` 编码成 `items[1][id]=2` | HTTP 只提供下标 1，在 `POST.items` 报 `type.list`，不补第一个对象 |
| 客户端编码 `ids: []` 时省略整个键 | `ids` 为 `null`，`hasProvided('ids')` 为 `false`。若改用 JSON 来源提交 `{"ids":[]}`，则交付 `[]` 且记录已提交 |

<a id="xml-cases"></a>
## 验收 · XML

以[XML 字段映射](#xml)的订单报文为基准，每行独立变更，其他输入均合法。除多来源对照外，自动绑定 XML 的字段错误断言 `source === ParamFrom::XML`、当前方法名和表中路径，失败后不调用该方法。

| 输入或声明 | 预期结果 |
| --- | --- |
| 原报文，将根名改为 `request`，另将 `orderNo` 改为普通文本 | 三次结果相同。`001` 保留前导零，CDATA 与普通文本等价。未声明的普通兄弟字段忽略 |
| `quote` 的根属性 `currency` 缺失、`currency=""`，两次均给文本 `19.90` | 缺失报 `@currency` 的 `field.missing`。属性存在但值为空时交付 `''`。另用 `string` 文本字段测试前后空格保留 |
| `amount` 缺失、`<amount/>`、`<amount currency="USD">0</amount>` | 依次为自动创建且两层都未提交、`amount.#text` 的 `rule.Decimal`、币种 `USD` 和文本 `'0'`。仅移除 `Decimal` 后，空节点交付 `''` 且两层都已提交 |
| 单独测试 `?SettingsDto $settings = null`，其子字段 `language` 声明 `Required` | 缺节点交付 `null` 且未提交。`<settings/>` 和只含格式化空白的节点都进入子层，在 `settings.language` 报 `Required`。非空文本报 `type.object` |
| 上例改为非可空 `SettingsDto $settings`，缺少节点，根另有 `<language>en</language>` | 自动创建时仍执行子字段规则，在 `settings.language` 报 `Required`，不读取根的同名节点 |
| [XML 字段映射](#xml) `delete`，另在前置方法用 `#[OnRequest(paramFrom: ParamFrom::XML)]` 和未指定来源的 `#[Param]` 声明相同列表，分别测试 | 两处均能实例化 `XmlItem`。两项得到 `[1, 2]`，`<ids/>` 得到 `[]`，缺包装报 `field.missing`，第二项为 `x` 在 `ids[1]` 报 `type.int` |
| 将 `products` 中的商品改为两项，第二项 `id="bad"`，随后删去该属性 | 分别在 `products[1].@id` 报 `type.int` 和 `Required`。单个 `<product/>` 也要在第 0 项执行属性规则 |
| `<products count="3" version="1"><product id="7"/><product id="8"/></products>` | 交付两项，`productId` 依次为 `7`、`8`。忽略包装属性，仍按实际元素校验 |
| `<products/>` 或 `<products count="0"/>`，另测 `<products count="1"><other/></products>`、`<products>1</products>`、正确商品中混入 `other` | 前两种均为已提交的空列表，在 `products` 报 `NotEmpty`。其余均报 `type.list`，不能触发清空操作 |
| 单独测试无包装的整数列表 `#[Param(key: 'id')] #[ListItems(type: ParamType::INT)]` | 无节点为缺键，`<id>1</id>` 得到 `[1]`，两个节点按顺序交付。`<id/>` 报 `id[0]` 的 `type.int` |
| `#[Param] array $config` 读取 `<config><enabled>1</enabled></config>`，再增加同名子节点 | 首次交付 `['enabled' => '1']`。重复时在 `config.enabled` 报 `input.xml`。同样检查两个 `orderNo`、两个包装节点 `products` |
| `<merchant id="7"><id>8</id></merchant>` 分别映射属性和子元素到两个不同的 PHP 字段，外部键均为 `id` | XML 得到两个值，分别以 `merchant.@id` 和 `merchant.id` 定位。换为 JSON 用法时同层键冲突，扫描失败 |
| `Param + XmlItem`、`Param + ListItems + XmlAttribute`、`XmlText` 指定 `key`、`XmlItem('')`、同字段使用多个 XML 标记 | 在构建字段声明时抛 `Annotation`，即使首次使用是业务数组校验 |
| 同层多个 `XmlText`，或同层同时映射 XML 文本与子元素 | `ControllerSchema` 扫描 XML 用法时抛 `Annotation`。单独的 GET 参数与 XML 文本可同时声明 |
| 空正文、损坏的 XML、含 DTD 或命名空间的报文（包括 `xsi:nil`） | `parse.xml`，路径及 `ruleClass` 为 `null`。另测注释和 CDATA 中仅出现 `<!DOCTYPE` 字样时允许。`<order/>` 能解析，按缺键绑定 |
| 开启或关闭 libxml 内部错误收集，初始无错误，连续提交损坏的 XML | 每次均报 `parse.xml`，收集模式不变，`libxml_get_last_error()` 返回 `false`，错误列表为空。若调用方已收集错误，则不清空已有记录，见[XML 错误缓冲区](../../design.md#isolation) |
| `<amount>10<discount>1</discount></amount>` | `amount` 报 `input.xml`，不拼接成 `101` |
| POST 字段 `#[Param(from: [ParamFrom::XML, ParamFrom::GET], key: 'id', validate: [new Required()])] #[XmlAttribute] int $merchantId` | `<r id="bad"/>` 即使有 `?id=3` 仍报 `XML`、`@id`、`type.int`。改为 `<r/>` 且查询串为 `id=bad` 报 `GET`、`id`、`type.int`。两处均缺时返回来源 `null`、路径 `id`、`rule.Required`，诊断按顺序列出 XML、GET。同级规则引用该字段时文档展示 `XML.@id → GET.id` |
| 给订单的 `orderNo` 增加 `NotEmpty` 并提交 `<orderNo/>`，同时在首个商品中重复 `quantity` 节点 | 先在 `products[0].quantity` 报 `input.xml`，未执行 `NotEmpty`。改为单个 `<quantity>bad</quantity>` 时先在 `orderNo` 报 `rule.NotEmpty`，未进入商品的类型转换 |
| `callback` 仅声明 `RAW_POST`，业务解析器将特殊协议转换为含 `products[0].productId` 的业务数组 | 原文完整交给业务，不创建 `XmlInput`。`OrderInput::validate()` 只读取 PHP 名，错误路径不含 `@`、`#text` 或包装内元素名，来源为 `null` |

**混合更新。** 下例作为 XML 接口的根 DTO，未配置额外规则。

```php
class UpdateAccess extends AbstractDto
{
    #[Param(preHandler: 'trim', treatAsMissing: [''])]
    public ?string $password = null;

    #[Param(treatAsNull: [''])]
    public ?string $remark = null;

    #[Param]
    #[ListItems(type: ParamType::INT)]
    #[XmlItem('id')]
    public array $roles = [];
}
```

| 输入 | `toArray(AbstractDto::FILTER_PROVIDED)` 或错误 |
| --- | --- |
| `<user/>` | `[]`，即使 `roles` 有默认值也不导出 |
| `<user><password>  </password><remark/><roles/></user>` | `['remark' => null, 'roles' => []]` |
| `<user><roles><id>0</id><id>2</id></roles></user>` | `['roles' => [0, 2]]`。另给 `roles` 加记录输入并原样返回的处理器，只调用一次，收到 `['0', '2']`。再让处理器返回 `['9']`，只交付 `[9]`，不重读原节点 |
| `<user><roles><id/></roles></user>` | `roles[0]` 报 `type.int` |
| `<user><roles><other>1</other></roles></user>` | `roles` 报 `type.list`。不执行后续处理 |
