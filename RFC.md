# RFC-0001 控制器、请求参数与前置处理

| 项目 | 内容 |
| --- | --- |
| 目标版本 | 5.x |
| 修订 | Revision 14（DTO 提交状态、容器校验与条件必填） |
| 状态 | Draft，待讨论 |
| 变更类型 | 不兼容变更（Breaking Change） |
| 对照版本 | 4.x，`ddf8b94` |
| 实施状态 | 尚未实施 |

5.x 以方法签名作为请求参数的唯一声明入口。简单接口直接在形参上标注 `#[Param]`，需要嵌套结构、列表校验、复用或按提交字段导出时使用一个请求 DTO。无参数方法无需创建空 DTO。

第 2～7 节定义请求契约。第 6.5 节列出必填、跳过与分支规则，第 6.6 节按业务场景列出其余内置规则及正反例。第 8 节给出完整示例，第 9 节列出可独立验证的业务场景。第 10 节划分后续工作，第 11 节汇总关键决策。代码示例均为 5.x 提案。

## 1. 动机与范围

**5.x 的设计目标是覆盖真实业务行为。** 以 `pay-api` 中的登录、查询、配置更新、订单和回调为样本。判断一项设计是否够用，要看能否声明所需的输入规则、按约定顺序执行检查，并向业务代码交付正确的字段和值。允许改变声明方式，不要求保留 4.x 的每个开关。

5.x 采用以下契约。

- **业务接口**由 `#[Api]` 标识。按序执行生效的 `#[OnRequest]`，再调用原生 `onRequest`。全部放行后才绑定 action 参数。各方法独立声明、独立绑定。
- **方法签名**确定绑定模式、字段类型和交付顺序。
- **字段定义**从 PHP 形参或属性读取名称、类型、默认值。注解补充来源、外部读取键、输入处理和验证规则。
- **交付保证**由字段类型和列表元素声明决定。跳过规则只影响本组业务校验，结构绑定、子字段校验与类型检查仍须完成。
- **执行与文档**共用扫描结果。每个方法执行前才解析自己的字段，全部字段可交付后才调用该方法。
- **业务更新**用 `hasProvided()` 判断单个属性是否有效提交，用 `AbstractDto::FILTER_PROVIDED` 导出本层已提交字段。两者均能区分未提交与显式清空。

具体验证规则及输入示例见第 6.5、6.6 节。鉴权策略、数据库写入和响应内容由业务代码决定。

**请求参数的声明范围**　形参和 DTO 均区分缺键与显式 `null`。5.x 不提供 `Api::requestParam`、整包数组收集或公共参数合并，首阶段暂缓顶层 JSON 列表。

## 2. 控制器与 action

### 2.1 接口声明

```php
#[ApiGroup('用户管理')]
class UserController extends AnnotationController
{
    #[Api(
        description: '用户列表',
        responseParam: UserListResponse::class,
    )]
    public function list(UserListRequest $request): void
    {
    }

    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::JSON,
        description: '创建用户',
        responseParam: CreateUserResponse::class,
    )]
    public function create(CreateUserRequest $request): void
    {
    }

    #[Api(
        allowMethod: HttpMethod::DELETE,
        paramFrom: ParamFrom::GET,
        description: '通过查询参数指定要删除的用户',
    )]
    public function delete(
        #[Param(validate: [new Min(1)])] int $id,
    ): void
    {
    }

    #[Api(description: '获取版本号')]
    public function version(): void
    {
    }
}
```

`list` 和 `create` 各接收一个 DTO，`delete` 直接接收 `$id`，`version` 无参数。`ParamFrom::GET` 表示读取 URL 查询参数，`delete` 仍使用 HTTP DELETE 方法。

### 2.2 哪些方法可以成为接口

建议仅将声明了 `#[Api]` 的公开、非静态业务方法注册为 action。`onRequest`、`onException`、`afterAction` 等生命周期方法保留原有职责。

```php
class CacheController extends AnnotationController
{
    #[Api]
    public function info(CacheInfoRequest $request): void
    {
    }

    public function clearCache(): void
    {
    }
}
```

上例只注册 `info`。外部请求 `clearCache` 与请求不存在的方法走同一条路径。分发入口先检查 action 是否已注册，再决定是否执行业务处理。

未注册的方法直接进入 `actionNotFound`，即使缺少鉴权字段，也跳过两级 `PreCall`、请求绑定、`#[OnRequest]` 和原生 `onRequest`。不提供 `allowUnannotatedAction` 兼容开关。已注册接口按第 7.4 节分发。

#### action 的继承与重写

以具体控制器上最终生效的 PHP 方法为准。只读取该方法的 `#[Api]` 和形参声明，父子声明不合并。

| 父类方法 | 子类行为 | 子类接口 |
| --- | --- | --- |
| 已声明 `#[Api]` | 直接继承 | 注册，沿用父类的方法和注解 |
| 已声明 `#[Api]` | 重写并声明 `#[Api]` | 注册，使用子类的完整声明 |
| 已声明 `#[Api]` | 重写但未声明 `#[Api]` | 不注册，访问时进入 `actionNotFound` |
| 普通方法 | 重写并声明 `#[Api]` | 签名符合第 2.3 节时注册 |

重写仍须满足 PHP 签名兼容性及 `final` 限制。即使直接继承 action，也要按最终控制器重新确定前置方法、应用该 action 的豁免并检查有效来源。运行时与文档使用同一份结果。第 7.2 节对 `#[OnRequest]` 有单独的重写约束，遗漏前置注解时扫描失败。

### 2.3 双模式与方法签名

`#[Api]` 和 `#[OnRequest]` 共用以下签名规则。选择哪种写法取决于字段结构和业务用途，不设参数数量阈值。

| 形式 | 声明示例 | 交付 |
| --- | --- | --- |
| 无参数 | `version()` | 空参数列表 |
| 形参模式 | `detail(#[Param] int $id)` | 按声明顺序传递每个字段的最终值 |
| DTO 模式 | `create(CreateUserRequest $request)` | 一个已完成校验和初始化的请求 DTO |

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
public function login(
    #[Param(validate: [new NotEmpty()])] string $account,
    #[Param(validate: [new Length(32)])] string $password,
): void {
}

#[Api]
public function search(
    #[Param(validate: [new Min(1)])] int $page = 1,
    #[Param(validate: [new Min(1), new Max(100)])] int $pageSize = 20,
    #[Param(key: 'q')] ?string $keyword = null,
): void {
}
```

- **形参模式**要求每个形参显式声明一个 `#[Param]`，仅支持 `string`、`int`、`float`、`bool`、普通 `array` 及其可空形式。默认值遵循第 2.4 节。`#[Param] array $ids` 只读取 `ids` 字段。需要对象、`#[ListParam]`、元素校验或 `toArray()` 时使用 DTO。
- **DTO 模式**要求唯一形参为具体、非可空的 `AbstractDto` 子类，不标注 `#[Param]`，不提供默认值。形参名不影响读取，字段由 DTO 属性声明。
- 两种模式均禁止引用传递、可变参数、联合类型和交叉类型。`?T` 按可空的单一类型处理。

| 拒绝的声明 | 原因 |
| --- | --- |
| `detail(int $id)`、`update(array $data)`、`search(#[Param] $q)` | 缺少字段注解或明确的类型 |
| `search(#[Param] int $page, int $limit)` | 只标注了部分形参 |
| `import(#[ListParam] array $rows)`、`create(#[Param] AddressDto $address)` | 对象与列表结构只在 DTO 内声明 |
| `create(CreateUserRequest $dto, #[Param] int $id)` | 混合两种模式 |
| `create(CreateUserRequest $dto, OtherRequest $other)` | 多个根 DTO |
| `create(?CreateUserRequest $dto)`、`create(CreateUserRequest $dto = new CreateUserRequest())` | 根 DTO 可空或带默认值 |
| `create(AbstractRequest $dto)`、`create(RequestInterface $dto)`、`create(PlainRequest $dto)` | 抽象类、接口或未继承 `AbstractDto` 的普通类 |

不合法的声明在扫描阶段抛出 `Annotation`，指出控制器、方法、形参和原因。禁止在某种模式解析失败后尝试另一种模式。

### 2.4 共用一套绑定流程

扫描时将 `ReflectionParameter` 和 `ReflectionProperty` 归入同一套字段定义，记录声明顺序、是否有默认值及默认值本身。只缓存可跨请求复用的定义。运行时按第 6 节处理字段。

**默认值隔离。** 形参和映射属性共用同一检查。只接受 `null`、标量及递归满足此条件的数组。数组中也不得包含对象、资源或 PHP 引用。浮点值须有限。非法声明在扫描时抛出 `Annotation` 并指出方法或 DTO 及字段。例如 `#[Param] array $options = [new stdClass()]` 必须拒绝，避免两个请求使用同一个可变对象。无需为每次请求深拷贝默认值。

形参模式为每个位置提供一个值，包括补入的默认值或 `null`。例如上例只传 `q=book`，调用参数为 `[1, 20, 'book']`。DTO 模式按 PHP 属性名组装数据并构造单个对象。没有参数时直接使用 `[]`。三个结果均可按位置展开调用，不按字段名猜测参数位置，也不向 action 追加前置参数。

## 3. 请求来源

### 3.1 接口默认来源

`Api::paramFrom` 指定当前 action 的默认参数来源，声明为 `ParamFrom|array|null $paramFrom = null`。`null` 表示未指定，可传单个来源或按优先顺序排列的非空来源数组。`Param::from` 和 `ListParam::from` 可为单个字段完整覆盖默认来源。`Api::allowMethod` 独立限制 HTTP 方法，默认仍为 `HttpMethod::GET`。例如允许 POST 请求读取查询参数，不会同时开放 GET 请求。

扫描时将单个来源视为单元素列表。`paramFrom` 与字段 `from` 均拒绝空数组及非 `ParamFrom` 元素。超出下表范围或混用独占来源时，抛出 `Annotation` 并指出接口、字段及冲突来源。

| 来源 | 接口默认来源 | 字段来源 |
| --- | --- | --- |
| `GET`、`POST`、`JSON`、`XML`、`COOKIE` | 允许 | 可组合，须符合第 3.2 节的请求体限制 |
| `HEADER` | 禁止 | 可与上行来源组合 |
| `FILE`、`RAW_POST`、`DI`、`CONTEXT` | 禁止 | 每个字段只能单独使用其中一种 |

独占限制仅针对同一字段。上传接口可以分别声明表单字段和文件字段。禁止同一字段在请求数据与注入值之间回退，例如 `from: [ParamFrom::GET, ParamFrom::CONTEXT]`。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function create(CreateUserRequest $request): void
{
}

#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
public function import(CreateUserRequest $request): void
{
}
```

两个接口可以复用同一个 DTO，分别读取 JSON 和表单。默认来源只作用于当前接口，不回写共享的 DTO 字段定义。

#### 使用 PHP 常量复用来源

多个接口采用相同的读取顺序时，可以在业务基类中定义常量，由每个 action 显式选用。`ApiGroup` 不提供默认参数来源。

```php
abstract class FormController extends AnnotationController
{
    protected const FORM_SOURCES = [ParamFrom::GET, ParamFrom::POST];
}

class MerchantController extends FormController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: self::FORM_SOURCES)]
    public function search(
        #[Param] int $page = 1,
        #[Param] ?string $keyword = null,
        #[Param(from: ParamFrom::HEADER, key: 'x-channel')] ?string $channel = null,
    ): void {
    }
}
```

`page` 和 `keyword` 分别先查查询串、再查表单。`channel` 只读请求头。其他 action 仅继承该常量不会改变自身的来源。

### 3.2 来源优先级

下表只适用于 action 的 `#[Param]` 形参和根 DTO 的顶层字段。`#[OnRequest]` 的形参及其根 DTO 顶层字段必须显式声明 `from`，不继承 action 来源，也不套用 GET 默认值。

| 条件 | 行为 |
| --- | --- |
| 字段显式声明 `from` | 只使用字段声明的来源，完整替换接口默认列表 |
| 字段未声明 `from`，接口指定 `paramFrom` | 继承接口默认来源 |
| 两处均未指定，HTTP 方法为 GET 或 HEAD | 默认读取 `ParamFrom::GET` |
| 两处均未指定，HTTP 方法为其他方法 | 扫描时报告该字段缺少来源 |
| 所有字段均显式指定来源 | 可以省略 `paramFrom` |
| action 无参数 | 无需指定来源 |

按上表为每个字段确定最终来源。每个字段独立按声明顺序查找可组合来源，**首个存在该键的来源即命中**。仅当键不存在时才尝试下一来源。显式 `null` 也算命中。选定来源后再按第 6.1 节处理输入，即使命中 `treatAsMissing`、`treatAsNull` 或转换失败，也不回退。

例如 POST 表单中 `password=`，查询参数中 `password=abc`。若字段配置 `treatAsMissing: ['']`，空串按缺失处理，不读取查询参数中的 `abc`。数组来源用 `array_key_exists()` 区分缺键和显式 `null`。

独占来源分别按以下方式判断是否有输入，命中后仍执行第 6.1 节的原始输入处理。

- `DI` 和 `CONTEXT` 返回 `null` 视为缺失，`false`、`0` 和 `''` 均算命中。此处不使用 `empty()`。
- `FILE` 按上传字段取文件，未提供文件时视为缺失。
- `RAW_POST` 读取完整原始字节，空请求体按命中空字符串处理，不按键查找。

#### 同一请求的请求体来源

扫描时先应用接口豁免，再汇总 action 和生效前置方法中每个字段的所有候选来源。GET、HEAD 禁止声明任何请求体来源。其他 HTTP 方法在同一次请求中最多使用一种结构化解析方式，冲突时扫描抛出 `Annotation`。框架不根据 `Content-Type` 猜测来源。

| 解析方式 | 来源 | 约束 |
| --- | --- | --- |
| 表单 | `POST`、`FILE` | 可以分别读取同一多段表单的普通字段和文件 |
| JSON | `JSON` | 不与表单或 XML 共用 |
| XML | `XML` | 不与表单或 JSON 共用 |

查询串、请求头和 Cookie 不占用请求体解析方式。例如 POST 接口允许按 `[GET, JSON]` 取值。即使某次请求已从查询串命中，扫描时仍要计入候选的 JSON 来源。

`RAW_POST` 独占当前字段，读取原始字节，不触发结构化解析。底层能提供完整原文时，可在其他字段同时使用上述一种解析方式。不得用解析后的数据重新拼装原文。多段表单和上传文件的原文可用性留给 RFC-0002 核实。

### 3.3 混合来源

#### JSON、查询参数与请求头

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

DTO 模式下，action 的默认来源只传给根 DTO 的顶层字段。嵌套 DTO 和列表元素 DTO 只从所属对象中取值。若其字段显式声明 `from`，扫描该嵌套用法时抛出 `Annotation` 并指出字段路径。同一个类用作顶层请求 DTO 时仍可显式指定来源。

#### 表单与文件上传

```php
class UploadController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function upload(UploadRequest $request): void
    {
    }
}

class UploadRequest extends AbstractDto
{
    #[Param]
    public string $title;

    #[Param(from: ParamFrom::FILE)]
    public \EasySwoole\Http\Message\UploadFile $file;
}
```

客户端使用 `multipart/form-data` 提交。`title` 读取表单字段，`file` 直接接收上传文件对象，跳过字符串转换和嵌套 DTO 展开。

#### Webhook 原始报文与签名

```php
class WebhookController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST)]
    public function webhook(WebhookRequest $request): void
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
    public function notify(PaymentNotifyRequest $request): void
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

### 3.4 外部读取键与 PHP 字段名

`Param` 和 `ListParam` 移除 `name`，增加可选的 `?string $key = null`。下文的 PHP 字段名指形参模式的形参名或 DTO 模式的属性名。仅当来源中的键与字段名不一致时才指定 `key`。

| 使用场景 | 使用的名称 |
| --- | --- |
| 按键读取来源、展示请求文档、生成请求参数错误路径 | `$key`，省略时取 PHP 字段名 |
| 内部字段索引、跨字段校验 | PHP 字段名 |
| DTO 赋值与属性访问 | PHP 属性名 |
| `toArray()` 的输出键、`only` 和 `except` | PHP 属性名 |

显式指定 `key` 后只按该键读取。缺键时按第 6 节处理，不再尝试 PHP 字段名。多来源字段在各来源使用同一个读取键。框架不自动转换驼峰、下划线或连字符。`key` 表示当前层的一个键，`user.name` 按字面读取。嵌套层级由 DTO 结构表达。

`HEADER`、`FILE`、`DI` 和 `CONTEXT` 也可指定读取键，例如 `#[Param(from: ParamFrom::DI, key: 'user.service')]`。`RAW_POST` 始终读取完整请求体，不按键提取内容。

#### 同层重复映射

在同一方法的形参列表或同一 DTO 层内，两个字段的外部读取键相同且有效来源有交集时，扫描抛出 `Annotation`，指出冲突的两个 PHP 字段、外部键和重叠来源。先解析接口默认值与字段覆盖，再逐个候选来源检查。请求头名称按大小写不敏感比较。`RAW_POST` 不按键取值，不参与按键查重。嵌套 DTO 和列表元素 DTO 只从所属对象取值，同一对象内的外部键不得重复。

| 两个字段的读取方式 | 结果 |
| --- | --- |
| `userId` 和 `operatorId` 都读取 JSON 的 `user_id` | 拒绝 |
| 一个读取查询串的 `id`，另一个读取请求头的 `id` | 允许，来源不同 |
| 一个继承 `[GET, POST]` 的 `id`，另一个指定 `POST` 的 `id` | 拒绝，表单来源重叠 |
| `billing.id` 与 `shipping.id` | 允许，属于不同 DTO 层级实例 |
| 前置方法和 action 分别读取 JSON 的 `id` | 允许，方法独立绑定，不跨方法查重 |

**错误定位。** 保留按外部键构成的字段路径。同一路径在多个来源或方法中出现时，错误信息还应能区分来源和所属方法。例如查询串和请求头的 `id` 分别显示为 `GET.id`、`HEADER.id`，前置方法和 action 同读 `JSON.id` 时标明失败的方法。多来源均缺键时按声明顺序列出候选来源。来源和方法只用于定位，不改变实际读取键或同级引用名。

#### 外部键与同级引用示例

```php
class ImportOrderRequest extends AbstractDto
{
    #[Param(key: 'order_type')]
    public int $orderType;

    #[Param(key: 'return-reason', validate: [new RequiredIf('orderType', 2)])]
    public ?string $reason = null;

    #[ListParam(key: 'line-items', itemClass: ImportLineDto::class)]
    public array $items;
}

class ImportLineDto extends AbstractDto
{
    #[Param(key: 'product-id')]
    public int $productId;
}
```

假设接口从 JSON 取值，收到 `{"order_type":2,"return-reason":"退货","line-items":[{"product-id":7}]}`。`RequiredIf` 引用同一 DTO 内的 `orderType`。业务代码读取 `$request->items[0]->productId` 得到 `7`，`$request->toArray(only: ['orderType'])` 得到 `['orderType' => 2]`。

若缺少退货原因，参数错误指向 `return-reason`。若第一项缺少商品编号，错误路径为 `line-items[0].product-id`。文档中的条件说明也使用客户提交的 `order_type`。跨字段规则只能引用同级 PHP 属性名，写成 `RequiredIf('order_type', 2)` 属于声明错误。引用范围见第 6.5 节。

## 4. 请求 DTO 与数组导出

**顶层请求 DTO、嵌套请求 DTO 和 `ListParam::itemClass` 指定的 DTO 均须直接或间接继承 `EasySwoole\HttpAnnotation\Bean\AbstractDto`。** `AbstractDto` 继续继承 `EasySwoole\Spl\SplBean`。仅继承 `SplBean` 不满足请求 DTO 契约。扫描时拒绝不合规的声明并指出接口或字段路径。

该约束适用于框架需要构造的请求 DTO。`FILE`、`DI`、`CONTEXT` 直接提供的文件、服务等对象沿用各自类型。响应文档类的约束保持不变，见第 8 节。

- 每个需要构造的请求 DTO 都必须是具体、可实例化的类，至少声明一个有效请求字段。通过父类或 Trait 引入的字段也计入。
- 参与映射的属性必须公开、非静态、具有受支持的 PHP 类型，且允许 `SplBean` 正常写入。扫描时拒绝 `readonly`、PHP 8.4 的 `public private(set)` 等无法写入的声明，不强制绕过访问限制。
- 支持可空字段，如 `?string`、`?AddressDto`、`?array`。不为 `array|int` 等联合类型或交叉类型推断转换策略。
- 字段以 PHP 属性名标识，外部读取键遵循第 3.4 节。
- 映射属性的默认值遵循第 2.4 节，仅在字段有效缺失时使用。

**循环引用。** 扫描请求 DTO 时，沿嵌套 DTO 属性和 `ListParam::itemClass` 展开。若同一个类在当前展开路径中再次出现，抛出 `Annotation` 并指出循环路径。可空属性和列表同样适用。只检查当前路径，退出该层后可再次使用同一个类。

| 请求 DTO 的字段关系 | 扫描结果 |
| --- | --- |
| `DepartmentDto::$parent` 的类型为 `?DepartmentDto` | 拒绝直接循环 |
| `OrderDto::$items` 的元素为 `ItemDto`，其 `$order` 又指向 `OrderDto` | 拒绝间接循环，指出 `OrderDto.items[].order` |
| `OrderDto::$shippingAddress` 和 `$billingAddress` 均为 `AddressDto` | 允许，两个字段分别绑定 |

该检查仅沿框架构造的请求 DTO 展开，不遍历注入的服务对象，也不改变响应文档的处理方式。

### 4.1 构造器

**请求 DTO 禁止重写 `__construct()`，统一沿用 `SplBean::__construct(?array $data = null)`。** 顶层、嵌套及列表元素 DTO 适用同一规则。即使自定义构造器没有必填参数、签名与父类相同或调用了 `parent::__construct()`，也不允许。

扫描请求 DTO 时，通过反射检查实际生效的构造器是否由 `SplBean` 声明。若构造器来自 DTO 自身、业务父类或 Trait，抛出 `Annotation` 并指出请求 DTO 和构造器声明类。此限制仅在请求 DTO 扫描时生效。

框架完成字段转换、校验和嵌套构造后，只将已映射字段按 PHP 属性名组装为 `$data`，统一执行 `new $class($data)`。`SplBean` 填充属性后调用一次 `initialize()`。该方法用于读取已绑定字段并计算派生数据。业务代码不得在其中修改或 `unset` 映射字段。框架不保留属性快照，也不在回调后重复校验。

当前 DTO 的提交集合在 `initialize()` 返回、构造完成后才由框架写入。`initialize()` 内可以读取已绑定的属性值，不能依赖当前实例的 `hasProvided()` 或 `toArray(AbstractDto::FILTER_PROVIDED)` 判断提交状态。需要区分缺键与显式清空时，在接收 DTO 的业务方法中判断。

```php
class PageRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    public int $offset;

    protected function initialize(): void
    {
        $this->offset = ($this->page - 1) * 10;
    }
}

// 扫描时拒绝，即使构造器可以无参调用。
class InvalidPageRequest extends AbstractDto
{
    public function __construct(#[Param] public int $page = 1)
    {
        parent::__construct();
    }
}
```

传入 `page=3` 时，`PageRequest::$offset` 为 `20`。`offset` 没有标注 `#[Param]`，客户端无法直接赋值。统一构造顺序可避免 `initialize()` 提前读取默认页码 `1` 而得到错误的偏移量 `0`。

### 4.2 提交状态与数组导出

`AbstractDto` 提供 `final public function hasProvided(string $property): bool`，直接查询当前实例的提交集合，无需导出数组或递归序列化子对象。它和 `FILTER_PROVIDED` 使用同一份记录，判断依据是第 6.1 节的 `!fieldMissing`。

- 使用本层 PHP 属性名。`#[Param(key: 'display_name')] public ?string $displayName;` 对应 `$dto->hasProvided('displayName')`。不解析点路径，未映射或不存在的属性返回 `false`。
- 所有来源均参与，包括 `DI` 和 `CONTEXT`。显式清空保留提交记录。缺键、命中 `treatAsMissing`、仅靠默认值或自动创建补出的属性均无提交记录。
- 提交集合按实例隔离，在构造完成后、业务方法调用前可用。后续修改属性值、重复查询或导出都不改变提交记录。

例如 `#[Param(treatAsMissing: [null], treatAsNull: [''])] public ?string $remark = '默认备注';` 的结果如下。

| 输入 | `$dto->remark` | `$dto->hasProvided('remark')` | `isset($dto->remark)` |
| --- | --- | --- | --- |
| 缺键或原始 `null` | `'默认备注'` | false | true |
| `''` | `null` | true | false |
| `'新备注'` | `'新备注'` | true | true |

#### `AbstractDto::toArray()`

保留 `SplBean::toArray()` 的首个参数，增加两个可选的字段名列表。方法签名如下。

```php
public function toArray(
    int|callable|null $filter = null,
    ?array $only = null,
    array $except = [],
): array;
```

`AbstractDto::FILTER_PROVIDED` 按以上提交集合导出属性的**当前值**。写库时用 `only` 限定可写属性。若已经生成待写入的 `$changes`，字段授权直接检查 `array_key_exists('apiKey', $changes)`，让授权和写入使用同一份数据，见第 9.4 节。

| 调用 | 结果 |
| --- | --- |
| `$dto->toArray()` | 保留 `SplBean` 原有导出行为 |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED)` | 仅导出当前层有效提交的映射字段，包括可交付的 `null` |
| `$dto->toArray(AbstractDto::FILTER_NOT_NULL)` | 按值删除 `null`，保留未提交的非空默认值 |
| `$dto->toArray(only: ['nickname', 'sort'])` | 只保留指定属性，沿用父类输出顺序 |
| `$dto->toArray(except: ['id', 'token'])` | 排除指定属性 |
| `$dto->toArray(only: ['id', 'sort'], except: ['id'])` | 只保留 `sort`，排除优先 |
| `$dto->toArray(only: [])` | 返回空数组。省略 `only` 或传 `null` 才表示不限字段 |

先应用 `$filter`，再应用 `only`、`except`。`only` 不能重新加入已过滤的字段。两者均使用当前 DTO 的 PHP 属性名，忽略不存在的键。例如 `#[Param(key: 'display_name')] public string $displayName;` 使用 `'displayName'` 选择。字段选择只作用于当前层，不解析点路径，也不向子 DTO 传递过滤参数。嵌套 DTO 和列表沿用父类递归导出行为。

无参调用仍会导出父类可见的公开和受保护实例属性，包括未标注 `#[Param]` 的辅助属性。私有的提交集合不出现在数组或 JSON 中。

筛选条件只对本次调用生效。多次导出和 `json_encode($dto)` 不互相影响。

### 4.3 插入和更新示例

```php
class UpdateProfileRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $id;

    #[Param(treatAsMissing: [null, ''], validate: [new Optional(), new Length(32)])]
    public ?string $password = null;

    #[Param(treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = null;

    #[Param]
    public ?string $nickname = null;

    #[Param(treatAsMissing: [null, ''])]
    public int $sort = 100;

    #[Param(treatAsMissing: [null, ''])]
    public bool $enabled = true;
}
```

例如 POST 接口从 JSON 绑定 `UpdateProfileRequest`。密码留空不修改，备注传 `null` 不修改、传空串清空，昵称允许直接传 `null` 清空。下表省略每次均提交的 `"id":7`，假设其余字段未传。

| 提交的其他字段 | `FILTER_PROVIDED` 排除 `id` 后的结果 |
| --- | --- |
| `{}` | `[]`，`sort` 和 `enabled` 在 DTO 上仍为 `100` 和 `true` |
| `{"password":"","remark":null}` | `[]` |
| `{"password":null,"remark":"","nickname":null}` | `['remark' => null, 'nickname' => null]` |
| `{"sort":0,"enabled":false}` | `['sort' => 0, 'enabled' => false]` |
| `{"password":"abc"}` | 长度校验失败，不调用 action |
| `{"remark":false}` | 布尔值不能交付为字符串，不调用 action |

```php
// $request 为已校验的 UpdateProfileRequest，示例只允许写入资料字段。
$changes = $request->toArray(
    filter: AbstractDto::FILTER_PROVIDED,
    only: ['remark', 'nickname', 'sort', 'enabled'],
);
if ($changes !== []) {
    $repository->updateById($request->id, $changes);
}
```

更新条件 `id` 单独传递。`only` 限制可写属性，密码由业务代码另行处理。新增记录可调用创建 DTO 的 `toArray(only: [...])` 带上默认值。`FILTER_NOT_NULL` 会丢失清空意图，`FILTER_NOT_EMPTY` 还会删除 `0` 和 `false`。数据库列名映射、嵌套数据存储及实际写入由业务层决定。

### 4.4 嵌套对象的局部更新

沿用第 5.1 节的 `SettingsDto`，`language` 默认为 `'zh-CN'`，`notification` 默认为 `true`。假设更新接口允许显式清空整份设置。

```php
class UpdateUserRequest extends AbstractDto
{
    #[Param]
    public ?SettingsDto $settings = null;
}
```

提交 `{"settings":{"language":"en"}}` 时，父 DTO 的 `FILTER_PROVIDED` 选中 `settings`，递归导出得到 `['settings' => ['language' => 'en', 'notification' => true]]`。若直接覆盖已有设置，用户已关闭的通知可能被重新开启。

局部更新时，在父层用 `hasProvided()` 区分缺键与显式清空。提交了对象时，再从子 DTO 导出可写且已提交的字段。

```php
if ($request->hasProvided('settings')) {
    if ($request->settings === null) {
        $repository->clearSettings($userId);
    } else {
        $changes = $request->settings->toArray(
            AbstractDto::FILTER_PROVIDED,
            only: ['language', 'notification'],
        );
        if ($changes !== []) {
            $repository->updateSettings($userId, $changes);
        }
    }
}
```

| JSON 输入 | 本例的业务处理 |
| --- | --- |
| `{}` | 未提交设置，不写入 |
| `{"settings":null}` | 显式清空整份设置 |
| `{"settings":{}}` | 提交了对象，子层没有提交字段，不写入 |
| `{"settings":{"language":"en"}}` | 仅更新语言，保留原有通知设置 |
| `{"settings":{"notification":false}}` | 仅关闭通知，保留原有语言 |

若 `settings` 为非可空的 `SettingsDto`，且只需更新子字段，可直接导出子 DTO 的 `FILTER_PROVIDED`。缺键时自动创建的对象没有提交键，导出结果为 `[]`，跳过写入即可。

## 5. 字段注解

`#[Param]` 可标注普通形参和 DTO 属性。`#[ListParam]` 仅用于 DTO 属性，沿用相同的公共配置并增加元素配置。每个字段只能有一个请求字段注解。移除公开的 `ObjectParam`、`Param::type`、`Param::value`、`ignoreAction` 和 `ignorePassArgWhenNotSet`。前置方法的豁免见第 7.3 节。

```php
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Param
{
    public function __construct(
        public ParamFrom|array|null $from = null,
        public ?string $key = null,
        public array $validate = [],
        public array $treatAsMissing = [],
        public array $treatAsNull = [],
        public bool $deprecated = false,
        public string|Text|null $description = null,
    ) {}
}
```

| 声明 | 语义 |
| --- | --- |
| `#[Param] int $page = 1` | 普通形参，缺失时使用默认值 |
| `#[Param] public string $name` | 按第 5.4 节转换字符串，拒绝布尔值 |
| `#[Param] public array $extra` | 普通数组，允许关联数组 |
| `#[Param] public AddressDto $address` | 从属性类型推断嵌套 DTO |
| `#[Param] public ?AddressDto $address` | 可空嵌套 DTO |
| `#[ListParam] public array $items` | 连续列表 |
| `#[ListParam(itemClass: UserDto::class)] public array $users` | DTO 列表 |
| `#[ListParam(itemType: ParamType::INT)] public array $ids` | 整数列表 |

### 5.1 普通字段与嵌套对象

形参模式遵循第 2.3 节的类型限制。扫描 DTO 的 `#[Param]` 属性时，先按第 3 节确定来源，再判断 PHP 属性类型。

1. `FILE`、`DI`、`CONTEXT` 直接交付来源提供的值，仍须满足显式校验规则和属性类型。框架不为这些值构造 DTO。例如 `#[Param(from: ParamFrom::DI)] public UserServiceInterface $service;` 可以接收实现该接口的实例。
2. 其他来源的标量和普通数组按属性类型处理。类类型只有满足第 4 节的 DTO 约束，才展开为嵌套请求字段。
3. 需要框架构造对象时，遇到接口、抽象类、枚举、`DateTimeInterface` 及其实现类或没有有效请求字段的类，扫描阶段抛出 `Annotation`。错误应指出 DTO、属性及原因。日期和枚举值可先用标量接收，再由业务代码转换。

```php
class SettingsDto extends AbstractDto
{
    #[Param]
    public string $language = 'zh-CN';

    #[Param]
    public bool $notification = true;
}

class CreateUserRequest extends AbstractDto
{
    #[Param(validate: [new NotEmpty()])]
    public string $name;

    #[Param(description: '用户设置')]
    public SettingsDto $settings;

    #[Param]
    public ?AddressDto $address = null;
}
```

#### 自动创建与同级引用

上例只提交 `{"name":"张三"}` 时，`address` 保持 `null`。`settings` 在字段规则通过后按空对象绑定，生成独立的 `SettingsDto`，`language` 为 `'zh-CN'`。如另有 `Required`、`NotEmpty` 等拒绝缺失的约束，先报字段错误。子字段缺少必填值也会导致绑定失败。

下表只列出 `settings` 的输入和父 DTO 中的结果。

| 输入 | `fieldMissing` | `hasSet` | 同级规则读取的值 | 最终交付 | `FILTER_PROVIDED` |
| --- | --- | --- | --- | --- | --- |
| 缺键或命中 `treatAsMissing` | true | false | `null` | 自动创建 `SettingsDto` | 不含该键 |
| 显式 `null` 或命中 `treatAsNull` | false | false | `null` | 非可空，绑定失败 | 不交付 |
| 提交 `{"language":"en"}` | false | true | 提交的对象数据 | `SettingsDto` 实例 | 包含该键 |

缺键时，若同级的 `remark` 也未设置，`OptionalIfFieldUnset('settings')` 会跳过 `remark` 的规则组。若另一个字段的 `WhenFieldIn` 条件为 `field: 'settings', values: [null], strict: true`，则命中 `then`。构造出来的 DTO 只用于交付，不回写解析值或提交状态。交换字段声明顺序，结果相同。

#### 非可空对象与跳过规则（暂定）

暂时保留原限制。框架构造的非可空嵌套 DTO 禁止在字段最外层声明任何 `SkipConditionInterface` 规则，包括 `Optional`、`OptionalIf*`、`OptionalUnlessFieldIn`、`SkipIf*` 和自定义跳过规则。此限制不扩大到列表、标量或直接注入的对象。

| 字段声明 | 行为 |
| --- | --- |
| `#[Param(validate: [new Optional()])] public SettingsDto $settings;` | 扫描时拒绝 |
| `#[Param(validate: [new OptionalIfFieldSet('templateId')])] public SettingsDto $settings;` | 扫描时拒绝，与请求是否携带 `templateId` 无关 |
| `#[Param] public SettingsDto $settings;` | 缺键时按空对象校验子字段并创建实例 |
| `#[Param] public ?SettingsDto $settings = null;` | 缺键或显式 `null` 时交付 `null`，提交对象时照常绑定 |

可空对象允许 `OptionalIfFieldSet('templateId')`。当前字段未设置且已设置 `templateId` 时只跳过本组规则。条件未命中本身不产生必填约束。需要条件必填时可使用 `RequiredIf`。

`WhenIn` 和 `WhenFieldIn` 的分支独立成组，分支中的跳过规则不属于字段最外层。命中后只结束该分支，外层规则与子字段校验继续执行。详见第 6.5 节。

### 5.2 列表与普通数组

普通 `#[Param] array` 允许关联数组。`#[ListParam]` 要求从下标 0 开始的连续列表。PHP 的 `array` 类型只约束容器，框架按以下声明保证每个元素的最终类型。PHPDoc 仅用于 IDE 提示。

`validate` 校验整个列表，可以与任一合法的元素声明组合。`itemValidate` 校验当前元素。框架不从验证器或 PHPDoc 推断元素类型。

`ListParam::itemType` 可省略，指定时仅允许 `ParamType::STRING`、`ParamType::INT`、`ParamType::FLOAT`、`ParamType::BOOLEAN`，分别对应第 5.4 节的四种标量。其他类型在扫描时拒绝。对象列表使用 `itemClass`。

| 元素声明 | 处理方式 |
| --- | --- |
| 全部省略 | 只检查列表结构及显式的列表规则 |
| 仅 `itemValidate` | 按下标逐项检查原值，不做元素类型转换 |
| 仅 `itemType` | 按第 6.1 节转换标量元素并检查交付类型 |
| `itemType` 和 `itemValidate` | 先转换，再逐项校验。列表规则、同级引用与元素规则共用转换结果 |
| 仅 `itemClass` | 每项绑定为指定的具体请求 DTO，由该 DTO 的属性声明字段规则 |
| `itemClass` 同时配置 `itemType` 或非空 `itemValidate` | 扫描时抛出 `Annotation`，指出冲突的列表字段与配置 |

例如 `itemValidate: [new Integer()]` 收到 `["12"]` 时检查字符串格式，通过后仍交付 `["12"]`。加上 `itemType: ParamType::INT` 后检查并交付 `[12]`。DTO 列表若要限制每项的用户名，应在元素 DTO 的 `username` 属性上声明规则。

列表默认值须满足列表结构与元素约束。元素规则通过或跳过后仍需检查交付类型。可空的 `?array` 允许整个列表为 `null`，声明了标量类型或 DTO 类的元素仍不能为 `null`。失败时抛出 `ParamValidateFail`，路径保留下标和子字段外部键。

```php
class BatchUpdateRequest extends AbstractDto
{
    /** @var UserDto[] */
    #[ListParam(itemClass: UserDto::class, validate: [new NotEmpty()])]
    public array $users;

    /** @var int[] */
    #[ListParam(
        itemType: ParamType::INT,
        itemValidate: [new Min(1)],
        validate: [new NotEmpty()],
    )]
    public array $ids;

    /** @var UserDto[]|null */
    #[ListParam(itemClass: UserDto::class)]
    public ?array $reviewers = null;

    #[Param]
    public array $extra = [];
}
```

上例 `reviewers` 缺键或显式为 `null` 时交付 `null`，传入 `[]` 时交付空列表，传入非空列表时逐项校验并构造 `UserDto`。无需为接受 `null` 额外声明 `Optional`。

单独验证 `#[ListParam(itemType: ParamType::INT)] public array $ids;`，不附加上例的 `Min(1)` 和 `NotEmpty`。

| `ids` 输入 | 交付或报错 |
| --- | --- |
| `["1", "2"]` | `[1, 2]`，每一项都是整数 |
| `[1, "abc"]`、`[1, null]` | 在 `ids[1]` 报错 |
| `[1.25]` | 在 `ids[0]` 报错 |
| `[]` | 交付空列表 |

下面各行给上述整数列表添加不同规则。原始匹配始终在转换前进行，业务规则统一读取转换后的值。

| 附加规则 | 原始 `ids` | 验收结果 |
| --- | --- | --- |
| `new DistinctInArray(strict: true)` | `[1, "1"]` | 列表规则读到 `[1, 1]`，拒绝重复值 |
| `new SkipIfIn([[0]], strict: true)` | `["0"]` | 命中并跳过列表这组规则，仍交付 `[0]` |
| 上行规则和 `itemValidate: [new Min(1)]` | `["0"]` | 仍检查元素，在 `ids[0]` 报错 |

若改为 `itemType: ParamType::STRING`，`["001", "1"]` 在 `DistinctInArray(strict: true)` 下通过。去重规则无需自行猜测目标类型。

### 5.3 顶层 JSON 数组

首阶段要求按字段映射的 JSON 请求体使用对象，暂缓顶层列表、`root: true` 和 `#[Root]`。批量接口优先采用下面的结构。

```json
{
    "users": [
        {"id": 1},
        {"id": 2}
    ]
}
```

这样可以直接使用 `#[ListParam(itemClass: UserDto::class)] public array $users`，将来新增 `batchNo` 等字段时无需改变最外层结构。

按字段读取 JSON 时须保留容器类型。`{}` 和 `{"0":"a"}` 是对象，`[]` 和 `["a"]` 是列表，根级列表触发 `ParamValidateFail`。原始输入匹配见第 6.1 节。空请求体、根级 JSON `null` 和容器识别细节留给 RFC-0002。依赖顶层列表的第三方协议需单独评估。

### 5.4 标量转换与交付类型

`#[Param]` 从 PHP 形参或属性类型确定转换目标。先按第 6.1 节处理原始输入，再对剩余值应用下表。`?T` 与 `T` 对非 `null` 输入使用相同规则。缺键和显式 `null` 按第 6 节处理。以下约定适用于普通请求数据，`FILE`、`DI`、`CONTEXT` 直接提供的值不参与标量转换，仍须满足类型和显式校验规则。

| PHP 类型 | 接受的输入 | 拒绝示例 |
| --- | --- | --- |
| `string` | 字符串原样保留，整数和有限浮点数按 PHP 的字符串转换规则处理 | `true`、`false`、数组、对象、非有限浮点数 |
| `int` | 原生整数，或通过 `FILTER_VALIDATE_INT` 的十进制整数字符串 | `true`、`1.0`、`"1.5"`、超出 PHP 整数范围的字符串 |
| `float` | 有限浮点数、整数、可转换为有限浮点数的十进制字符串，允许科学计数法 | `true`、`""`、`"1,25"`、`"NaN"`、`"INF"`、`"1e999"` |
| `bool` | 原生布尔值、整数 `0` / `1`、字符串 `"0"` / `"1"` / `"true"` / `"false"`，英文大小写不敏感 | `2`、`1.0`、`"yes"`、`"off"`、`" false "`、`""` |

**字符串**　普通形参、DTO 字段和 `itemType: ParamType::STRING` 的列表元素遵循同一规则。JSON 布尔值不能隐式转换为 `'1'` 或 `''`。例如第 4.3 节的 `remark` 收到 `""` 时清空，收到 `false` 时校验失败。字符串 `"false"` 仍是原文。原始值匹配顺序见第 6.1 节。

**浮点数**　原生 `float` 通过 `is_finite()` 后保留原值，避免转成字符串再解析造成精度损失。整数转换为 `float`。字符串使用 `FILTER_VALIDATE_FLOAT`，结果必须严格不等于 `false` 且有限，确保 `"0"` 和 `"0.0"` 都交付 `0.0`。`"1.25e-3"` 交付 `0.00125`。需要十进制精确值的字段可用字符串配合业务校验，或使用最小单位的整数。

**布尔值**　对字符串做大小写归一化后按类型严格匹配。`false`、`0`、`"0"`、`"FALSE"` 交付 `false`，`true`、`1`、`"1"`、`"TRUE"` 交付 `true`。禁止直接用 `(bool)` 转换输入，也不将不认识的值当成 `false`。`false` 和 `0` 均算已传入。

`IsBool()` 对收到的解析值采用相同的接受范围，校验通过后保持原值。例如输入 `"FALSE"`，`bool` 字段交付 `false`，声明 `IsBool()` 的 `string` 字段仍交付 `'FALSE'`。仅设置 `itemValidate: [new IsBool()]` 的列表也保留原元素类型。

```php
class UpdateMetricsRequest extends AbstractDto
{
    #[Param(validate: [new Min(0)])]
    public float $weight;

    #[Param]
    public bool $enabled = true;
}
```

表单 `weight=0.25&enabled=false` 和 JSON `{"weight":0.25,"enabled":false}` 交付相同的 `float(0.25)` 与 `bool(false)`。省略 `enabled` 使用默认值 `true`。显式传入 `"abc"` 触发字段错误。

转换失败时保留原值，供显式验证器报告具体错误。即使规则通过或跳过，交付值仍须满足完整的类型约束，违反时抛出带字段路径的 `ParamValidateFail`。例如 JSON 数字 `1e999` 可能被解码为 `INF`，仅检查 `is_float()` 无法拒绝它。浮点字段和浮点列表元素一律要求有限，直接提供的浮点值也须满足该约束。非法默认值按第 2.4 节在扫描时拒绝。

优先用 PHP 声明交付类型。例如 `#[Param] public ?int $status = null;` 已能处理缺键、`null` 和整数转换。单独声明 `Optional()` 时本组没有其他规则可跳过，可以省略。`#[Param(validate: [new Optional(), new Length(32)])]` 则在解析值为 `null` 时跳过长度检查。

`Integer`、`IsFloat`、`IsNumeric`、`IsBool` 和 `AllDigital` 可用于额外的格式检查或指定错误消息。框架不自动添加或删除类型验证器。例如 `int $page = 1` 只需加 `Min(1)` 限制下界。商户编号用 `string` 配合 `AllDigital()`，可保留 `'0012'` 的前导零。需要合法整数格式但仍交付字符串时可用 `string` 配合 `Integer()`。

## 6. 原始输入、缺失与校验

### 6.1 输入处理顺序

两种绑定模式使用相同的字段语义。`treatAsMissing` 和 `treatAsNull` 默认为空数组，只匹配所选来源的原始字段值。匹配固定使用 `in_array($raw, $values, true)`。同一字段的两组配置含有严格相同的值时，扫描阶段抛出 `Annotation`，指出字段与冲突值。

1. **选择来源。** 按第 3.2 节确定原始输入或缺键状态。只有查找当前字段时实际用到 `ParamFrom::JSON`，才按 JSON 解析请求体。非空请求体的 JSON 格式错误时立即抛出 `ParamValidateFail`，不能按缺键回退到其他来源，也不能用 `Optional` 等规则跳过。
2. **只匹配一次。** 缺键时不匹配。命中 `treatAsMissing` 视为缺键。否则命中 `treatAsNull` 则保留该键，值变为 `null`。转换结果不再匹配，不能把新产生的 `null` 再当作缺失。
3. **确定提交状态。** `fieldMissing` 表示有效缺失。DTO 按 `!fieldMissing` 记录本层提交键。形参即使缺失也保留参数位置。
4. **补入默认值并转换。** 只为缺失字段补默认值，默认值不再做原始匹配。按第 5.4 节转换普通请求中的标量和声明了标量 `itemType` 的列表元素。每个元素只转换一次，保留下标和转换失败的原值。不得把非法容器重排成列表。
5. **执行当前层规则。** 备齐同级解析值后再执行规则。列表级规则及引用该列表的条件均使用第 4 步的结果。嵌套对象和 DTO 列表此时尚未构造。 JSON 对象和列表的普通业务校验均使用 PHP 数组。容器形态判断遵循第 6.6 节。
6. **绑定结构并交付。** 确认容器结构，执行元素规则，递归绑定子 DTO 并检查最终交付类型。不得回写同级解析值。所有字段均可交付后，初始化当前 DTO 或按位置传递形参。

`hasSet` 表示字段有效提供且解析值非 `null`，按第 4 步的结果计算。补入默认值和自动创建对象都不会让缺失字段变为已设置。

| 输入处理结果 | `fieldMissing` | `hasSet` | 应用声明的默认值 | `hasProvided()` 为真且 `FILTER_PROVIDED` 选中 |
| --- | --- | --- | --- | --- |
| 缺键或命中 `treatAsMissing` | true | false | 是 | 否 |
| 显式 `null` 未被忽略，或命中 `treatAsNull` | false | false | 否 | 是 |
| 其他已提交值，包括 `0`、`false`、`''`、`[]` | false | true | 否 | 是 |

表中导出结果以校验通过且可交付为前提。默认值不能代替 `Required` 所要求的提交。各验证器对默认值的判断见第 6.5 节。

**跳过只结束当前业务规则组。** 跳过不会修改值、提交状态或导出集合，也不会免除结构绑定和类型检查。对象或列表的值只要不为 `null`，即使是 `{}` 或 `[]`，也要检查容器结构并按声明处理子字段或元素。可空字段的值为 `null` 时按第 6.2 节交付。

例如 `?SettingsDto $settings` 收到空列表 `[]` 时，仅声明 `SkipIfEmpty` 不能把列表转换为对象或 `null`。若业务要求清空，声明 `treatAsNull: [[]]`，导出带键的 `null`。若要求忽略，声明 `treatAsMissing: [[]]`，导出时排除该键。JSON 输入匹配须区分空列表 `[]` 与空对象 `{}`，上述配置不匹配 `{}`。

原始匹配与业务比较发生在不同阶段。例如 `#[Param] public array $extra;` 未配置原始值处理时，JSON `{}` 与 `[]` 的解析值均为 PHP 空数组，`WhenIn([[]], then: [new IsList()], strict: true)` 对二者都选中 `then`，其中只有 `[]` 能通过 `IsList()`。若配置 `treatAsMissing: [[]]`，只有 JSON `[]` 会在第 2 步被视为缺键。

#### 原始值与业务值

| 需求 | 字段配置或校验 |
| --- | --- |
| 密码留空不改，有值时校验长度 | `treatAsMissing: [null, '']`，配合 `Optional` 和 `Length(32)` |
| 原始 `null` 不改，空串清空 | `treatAsMissing: [null], treatAsNull: ['']` |
| 原始整数 `0` 或表单字符串 `'0'` 不改 | `treatAsMissing: [0, '0']` |
| 原始整数 `0` 或字符串 `'0'` 清空 | 可空字段声明 `treatAsNull: [0, '0']` |
| 频率限制为零表示不限，其余值至少为 10 | 保留 `0`，在整型转换后按下例校验 |

```php
class LimitRequest extends AbstractDto
{
    #[Param(
        treatAsMissing: [null, ''],
        validate: [
            new Optional(),
            new SkipIfIn([0], strict: true),
            new Min(10),
        ],
    )]
    public ?int $queryLimit = null;
}
```

`0`、`'0'`、`0.0` 和 `false` 是不同的原始值。`[0, '0']` 也不会匹配 `'+0'`、`'-0'` 或 `' 0 '`，即使它们随后可转换成整数 `0`。上例按转换后的整数判断，表单 `'0'` 和 JSON `0` 均导出 `['queryLimit' => 0]`，`5` 校验失败。不要用宽松比较或 `empty()` 合并这些输入。

### 6.2 调用前的类型与初始化保证

调用方法前，每个形参都必须有值，所有层级的 DTO 映射属性都必须已初始化。未映射属性由业务管理。下表假设没有额外业务规则。普通数组和列表共用缺键与可空规则，列表另须满足第 5.2 节的结构和元素约束。

| 字段声明 | 缺键 | 显式 `null` |
| --- | --- | --- |
| `string $name` 或 `array $items` | 参数异常 | 参数异常 |
| `?string $name` 或 `?array $items` | `null` | `null` |
| `string $name = 'abc'` 或 `array $items = []` | 声明的默认值 | 参数异常 |
| `?string $name = 'abc'` 或 `?array $items = []` | 声明的默认值 | `null` |
| `SettingsDto $settings` | 按第 5.1 节自动创建，子字段仍须合法 | 参数异常 |
| `?SettingsDto $settings` | `null` | `null` |

字段规则先执行。可空对象或列表的值为 `null` 且字段规则允许时直接交付，无需展开。非可空声明不会隐式增加 `Required`。显式 `Required` 仍可拒绝有默认值或能自动创建的缺失字段。

`#[Param] ?string $name` 即使未声明 PHP 默认值，缺键时也显式传入 `null`。`#[Param(validate: [new Optional()])] string $name` 即使跳过本组校验，缺键时仍无合法交付值。参数异常统一抛出带字段路径的 `ParamValidateFail`，不调用对应方法。

### 6.3 PATCH 与部分更新

**推荐使用 POST 定义更新接口。** 保留 `HttpMethod::PATCH`，与 POST 共用输入处理、校验和导出规则，不增加 PATCH 专属机制。

对于 `#[Param] public ?string $nickname = null;`，`{}` 和 `{"nickname":null}` 在 DTO 属性上都得到 `null`。通过 `toArray(AbstractDto::FILTER_PROVIDED)` 分别得到 `[]` 和 `['nickname' => null]`。如果显式 `null` 也应忽略，在该字段声明 `treatAsMissing: [null]`。需要区分提交状态的更新接口使用 DTO，普通形参只交付最终值。详见第 4.3 节。

### 6.4 文档中的必填判断

文档和在线调试共用运行时的字段定义及各 action 生效的前置方法列表。先按来源确定客户端能提交的内容，再判断这些输入是否必填。框架内部的交付要求仍按第 6.2 节执行。

| 来源 | 请求文档与在线调试 |
| --- | --- |
| `GET`、`POST`、`JSON`、`XML` | 按查询串、表单或对应的请求体结构展示和提交 |
| `HEADER`、`COOKIE` | 分别列出请求头和 Cookie，按来源填写 |
| `FILE` | 展示上传字段，提供文件选择 |
| `RAW_POST` | 展示原始请求体。与结构化来源共用时只提交一份报文，不额外生成 `body` 字段 |
| `DI`、`CONTEXT` | 不列为客户端参数，不提供输入框。非可空且无默认值时仍须由服务端提供 |

按读取顺序展示有效来源，保留外部键、类型、默认值、`treatAsMissing` 与 `treatAsNull` 的原始匹配值，区分数字和字符串。同名字段按来源区分。同一来源的同一路径被多个方法读取时，客户端只填写一次，分别展示各方法的约束，不相互覆盖。

对客户端字段分别说明是否允许缺键、能否接收 `null`、哪些值被视为未提交。下表适用于按键读取的字段。`RAW_POST` 遇到空请求体时按第 3.2 节读取到空字符串，是否允许空报文取决于输入处理和校验规则。

| 声明或条件 | 展示 |
| --- | --- |
| 非可空、无默认值的标量、数组或列表 | 必填，业务规则可跳过也不能放宽交付类型 |
| 可空字段或有默认值的字段，无额外约束 | 可选 |
| 允许自动创建的非可空嵌套对象 | 标注自动创建并展示子字段约束，缺失必填子字段仍可能失败 |
| 最外层无条件执行的 `Required` | 必填，即使有默认值 |
| `WhenIn` 或 `WhenFieldIn` 分支中的 `Required` | 保留分支条件。基础约束已要求必填时仍标必填，否则展示条件必填 |
| `RequiredIf` 等条件规则 | 基础约束已要求必填时仍标必填，否则展示条件必填 |
| `NotEmpty` | 标明非空要求，结合默认值判断缺键能否通过 |

例如 `#[ListParam] public ?array $items = [];` 允许省略，也接受显式 `null`。若最外层额外声明 `Required`，则必须提供非 `null` 的值。列表文档分别展示容器可空性、元素类型和元素规则。

第 6.5 节的 `CredentialRequest` 中，`certificate` 应展示为“`mode=1` 时必须提交，其他模式允许缺键或 `null`”。生成文档时保留外层跳过条件及 `then`、`else` 的归属，不将分支中的 `Required` 提升到字段最外层。复杂组合按声明展示，无需推导所有输入的逻辑等价式。具体呈现交由 RFC-0004 处理。

### 6.5 规则组、条件校验与同级引用

**同级指同一个方法内的映射形参，或同一个 DTO 实例内的映射属性。** 通过父类或 Trait 引入的映射属性也计入。字段来源可以不同。每个前置方法、action、嵌套对象和列表元素都有独立的引用范围。前置方法与 action 即使使用同名字段也不能相互引用。

凡引用其他字段的规则，包括分支内的规则，均按同级 PHP 字段名查找目标。目标未声明、未映射或使用跨层路径时，扫描阶段抛出 `Annotation` 并指出方法或 DTO、当前字段、规则和目标。已声明但缺失的目标按规则自身语义处理。

```php
#[Api]
public function range(
    #[Param(key: 'min-price')] int $minPrice,
    #[Param(key: 'max-price', validate: [new GreaterThanField('minPrice')])] int $maxPrice,
): void {
}
```

上例允许引用 `minPrice`，拒绝 `min-price` 或其他方法的字段。

| 声明位置 | 允许 | 扫描时抛出 `Annotation` |
| --- | --- | --- |
| 字段 `amount` | `WhenIn` 检查本字段，`WhenFieldIn` 读取另一个同级字段 | `WhenFieldIn('amount', …)` 引用自身 |
| 标量列表 `amounts` 的 `itemValidate` | `WhenIn` 检查当前元素 | `WhenFieldIn('mode', …)`、`GreaterThanField('min', …)` 等跨字段规则。标量元素没有同级命名字段 |
| DTO 列表 `items` 中的 `amount` 属性 | `WhenFieldIn('mode', …)` 读取当前元素的 `mode` | 引用外层 DTO 或另一元素的字段 |

以上检查也覆盖分支内部。列表字段自己的 `validate` 仍可引用该列表所在层的同级字段。

#### 规则组的扫描与执行

字段的 `validate`、列表的 `itemValidate`、每个 `WhenIn` 和 `WhenFieldIn` 的 `then`、`else` 各自成组。扫描时检查所有组，包括运行时可能永远不会命中的分支。声明错误抛出 `Annotation`，指出字段、规则组及相关规则。

- **同组规则名唯一。** 同一组中每个 `ruleName()` 只能出现一次。两个 `Min` 或两个 `WhenFieldIn` 即使参数不同也会报错。`WhenIn` 和 `WhenFieldIn` 可各声明一次，分别判断。不同组可复用同名规则。
- **同组必填与跳过互斥。** `Required*`、`NotEmpty` 均不能与实现 `SkipConditionInterface` 的规则同组。即使调换顺序，`[new Optional(), new RequiredIf('mode', 1)]` 仍然报错。分支与外层分别检查。
- **先判断跳过条件（OR）。** 内置和自定义跳过规则均通过 `shouldSkip(ValidateRequest $request): bool` 表达判断结果。按声明顺序检查，任一返回 `true` 就结束本组。`false` 表示本条件未命中，继续检查下一条。未声明跳过规则或全部未命中时，进入普通校验。
- **再执行普通规则（AND）。** 按声明顺序依次执行，遇到分支时先完成选中的组，再继续外层。首条失败立即抛出 `ParamValidateFail`，报告实际失败的规则与字段路径。外层跳过时不进入分支，分支跳过时只结束该分支。第 6.1 节的结构与交付要求始终有效。

例如可空字段 `?int $value = null` 使用 `[new OptionalIfFieldUnset('a'), new OptionalIfFieldSet('b'), new Min(1)]`，`a`、`b` 均为已声明的可空整数，默认值为 `null`。

| 请求 | 第一条跳过条件 | 第二条跳过条件 | 本组结果 |
| --- | --- | --- | --- |
| `{}` | 命中 | 无需执行 | 跳过，交付 `null` |
| `{"a":1}` | 未命中 | 未命中 | `Min(1)` 失败 |
| `{"a":1,"b":1}` | 未命中 | 命中 | 跳过，交付 `null` |
| `{"a":1,"b":1,"value":0}` | 未命中 | 未命中 | 已设置 `value`，`Min(1)` 失败 |

#### 必填、可选与跳过规则

下表中的“已设置”指第 6.1 节的 `hasSet` 为真。“空”仅指 `null`、`''`、`[]`，不含 `0`、`'0'`、`false`。JSON 空对象 `{}` 作为业务数组时也是 `[]`，因此 `NotEmpty()` 失败，`SkipIfEmpty()` 命中。示例中的 `x` 是当前字段，其余为同级字段。各行独立，省略的字段默认值为 `null`。除特别说明外，输入已经过转换。

| 规则 | 场景与通过条件 | 通过输入 | 失败输入 |
| --- | --- | --- | --- |
| `Required()` | 必须实际设置开关或字段，允许空串和空列表 | `x=0`、`x=false`、`x=''`、`x=[]` | 缺键，即使有默认值，或 `x=null` |
| `NotEmpty()` | 名称等解析值必须非空，可用默认值 | `x='A'`、`x=0`、缺键且默认值为 `'A'` | `x=null`、`x=''`、`x=[]` |
| `RequiredIf('mode', 1)` | 已设置的模式匹配时要求凭据 | `mode=0` 且缺 `x`，或 `mode=1, x='A'` | `mode=1` 且缺 `x` 或 `x=''` |
| `RequiredWith(['a', 'b'])` | 任一目标已设置且非空时要求配套字段 | `a='', b=null` 且缺 `x` | `a=0` 且缺 `x` |
| `RequiredWithout(['a', 'b'])` | 任一目标未设置或为空时要求备用字段 | `a=0, b=1` 且缺 `x` | 仅传 `a=1`，或 `a=1, b=''` 且缺 `x` |

后三条触发后都要求当前字段已设置且非空。未触发时该条通过，后续规则仍会执行。多目标条件按“任一”判断，`a=1` 且缺 `b` 时，`RequiredWith` 和 `RequiredWithout` 各自的触发条件都成立。

| 规则 | 场景与跳过条件 | 命中，跳过本组 | 未命中，继续判断 |
| --- | --- | --- | --- |
| `Optional()` | 可选备注，解析值严格等于 `null` | 缺键且默认值为 `null`、`x=null` | `x=''`、`x=0`、缺键且默认值为 `0` |
| `OptionalIfFieldUnset('a')` | 区间两端可一起省略，当前和目标都未设置 | 都缺键，或 `a=null` 且缺 `x` | `a=0` 或 `x=0` |
| `OptionalIfFieldSet('a')` | 已有模板时允许省略配置，当前未设置且目标已设置 | `a=0` 且缺 `x` | 都缺键，或 `a=1, x=''` |
| `OptionalIfFieldIn('mode', [1, 2])` | 指定模式允许省略凭据，当前未设置且目标已设置并命中 | `mode=1` 且缺 `x` | 都缺键、`mode=3` 或 `mode=1, x=''` |
| `OptionalUnlessFieldIn('mode', [1, 2])` | 凭据未设置时，若模式未设置或不在集合内就跳过 | 都缺键，或 `mode=3` 且缺 `x` | `mode=1` 且缺 `x`，或 `mode=3, x=''` |
| `SkipIfEmpty()` | 搜索条件允许留空，暂按当前未设置或解析值为空判断，见第 11 节 | 缺键即使有默认值、`null`、`''`、`[]` | `0`、`'0'`、`false` |
| `SkipIfIn([0], strict: true)` | `0` 表示不限，当前解析值命中集合，包含补入的默认值 | `x=0`、缺键且默认值为 `0` | `x=null`、`x=1`、解析值为字符串 `'0'` |

四条带同级条件的可选规则都要求当前字段未设置。即使目标满足条件，只要当前字段已设置，就要继续检查。未命中本身不会产生必填错误。`OptionalIfFieldIn` 和 `OptionalUnlessFieldIn` 的集合比较均支持 `strict`，暂定默认 `false`。

**可选规则的组合。** `Optional()` 在解析值严格等于 `null` 时跳过本组，等价于 `SkipIfIn([null], strict: true)`。跳过不修改提交状态，显式清空仍可进入 `FILTER_PROVIDED`。

- 默认值为 `null` 或未声明默认值时，`Optional()` 已覆盖四条条件可选规则的跳过范围。例如 `?string $certificate = null` 上同时声明 `Optional()` 和 `OptionalIfFieldIn('mode', [1])`，缺键时任何模式都会跳过。若只允许指定模式跳过，应去掉 `Optional()` 并保留需要执行的业务规则。
- 有非空默认值时不能照搬上述简化。例如 `int $limit = 0` 缺键，`Optional()` 未命中，`OptionalIfFieldUnset('mode')` 在 `mode` 也未设置时仍可命中。
- `SkipIfEmpty()` 已覆盖 `Optional()` 的跳过范围。两者同组时可省略后者。

跳过条件的范围可以重叠。只要符合本节的唯一性与互斥要求，就按同组 OR 语义判断。

#### 条件分支

`WhenIn` 读取当前字段的解析值，`WhenFieldIn` 读取另一个同级字段的解析值。两者都允许补入的默认值参与判断，选中的规则始终校验被标注的当前字段。

```text
WhenIn(array $values, array $then = [], array $else = [], bool $strict = false)
WhenFieldIn(string $field, array $values, array $then = [], array $else = [], bool $strict = false)
```

- 按 `strict` 指定的比较方式判断解析值是否属于 `values`。命中选 `then`，未命中选 `else`。选择本身不会导致校验失败。选中的组为空时直接继续外层。
- 允许只写 `then` 或只写 `else`。两组都为空时扫描报错。只对集合外的值施加约束时，单独声明 `else`。
- 对于集合本身的准入或排除，使用 `InArray` 或 `NotInArray`。需要免除本组所有业务校验时使用 `SkipIfIn`。只有部分规则随条件变化时使用分支。

例如给金额上限 `max` 声明 `new WhenIn([0], then: [new EqualToField('min', strict: true)], strict: true)`，两个字段均为整数。只有 `max=0` 时才检查它与下限是否相等。`min=0, max=0` 通过，`min=10, max=0` 失败，`min=10, max=20` 未命中，继续外层校验。完整区间约束见下文的 `OrderLimits`。

下面的频率限制允许 `0` 表示不限。正数至少为 `10`，普通模式最多 `100`，白名单模式（`mode=1`）最多 `1000`。

```php
class RateLimitRequest extends AbstractDto
{
    #[Param(validate: [new InArray([0, 1], strict: true)])]
    public int $mode = 0;

    #[Param(validate: [
        new WhenIn(values: [0], else: [new Min(10)], strict: true),
        new WhenFieldIn(field: 'mode', values: [1], else: [new Max(100)], strict: true),
        new Max(1000),
    ])]
    public int $limit;
}
```

| 请求 | `WhenIn` 读取 `limit` | `WhenFieldIn` 读取 `mode` | 结果 |
| --- | --- | --- | --- |
| `{"limit":"0"}` | 转为 `0`，命中空 `then` | 默认 `0`，执行 `Max(100)` | 外层上限通过，交付 `0` |
| `{"limit":5,"mode":1}` | 执行 `Min(10)`，失败 | 未执行 | 拒绝 |
| `{"limit":101}` | `Min(10)` 通过 | 执行 `Max(100)`，失败 | 拒绝 |
| `{"limit":101,"mode":"1"}` | `Min(10)` 通过 | 转为 `1`，命中空 `then` | 外层上限通过 |
| `{"limit":1001,"mode":1}` | `Min(10)` 通过 | 命中空 `then` | 外层 `Max(1000)` 失败 |

要验证跳过的作用范围，可将 `limit` 的第二条规则换成下面的声明。

```php
new WhenFieldIn(
    field: 'mode',
    values: [1],
    then: [new SkipIfIn([1001], strict: true), new Max(500)],
    else: [new Max(100)],
    strict: true,
)
```

表中最后一行只跳过分支内的 `Max(500)`，仍会在外层 `Max(1000)` 失败。把同一条 `SkipIfIn` 移到最外层则会跳过整组。

下面的凭据示例分别声明两个分支，允许同名规则出现在不同组。

```php
class CredentialRequest extends AbstractDto
{
    #[Param]
    public int $mode;

    #[Param(validate: [
        new WhenFieldIn(
            field: 'mode',
            values: [1],
            then: [new Required(), new MinLength(10)],
            else: [new Optional(), new MinLength(10)],
            strict: true,
        ),
    ])]
    public ?string $certificate = null;
}
```

| `certificate` 输入 | `mode=1`，执行 `then` | `mode=0`，执行 `else` |
| --- | --- | --- |
| 缺键或显式 `null` | `Required` 失败 | `Optional` 跳过分支，交付 `null` |
| `""` | `Required` 通过，`MinLength` 失败 | `Optional` 未命中，`MinLength` 失败 |
| `"1234567890"` | 通过 | 通过 |

#### 条件必填与格式校验

当多个字段共同决定是否必填时，先用 `RequiredWith` 或 `RequiredWithout` 判断提交要求，再用 `WhenIn` 只对非 `null` 值校验格式。例如提交了银行卡号或银行名称中的任一非空值，就必须同时提交至少 6 字节的凭据。两项都未填写时可省略凭据，主动填写仍要检查长度。

```php
class BankRequest extends AbstractDto
{
    #[Param]
    public ?string $bankCard = null;

    #[Param]
    public ?string $bankName = null;

    #[Param(validate: [
        new RequiredWith(['bankCard', 'bankName']),
        new WhenIn([null], else: [new MinLength(6)], strict: true),
    ])]
    public ?string $credential = null;
}
```

若业务规定只有银行卡号和银行名称都非空时才能省略凭据，将第一条规则换成 `new RequiredWithout(['bankCard', 'bankName'])`。下表两列分别使用这两种写法。

| 卡号和银行名称 | `credential` | `RequiredWith` 组合 | `RequiredWithout` 组合 |
| --- | --- | --- | --- |
| 两项都缺失 | 缺键或 `null` | 通过 | 必填失败 |
| 仅卡号有值 | 缺键或 `null` | 必填失败 | 必填失败 |
| 两项都有非空值 | 缺键或 `null` | 必填失败 | 通过 |
| 两项都缺失 | `''` | 长度失败 | 必填失败 |
| 两项都有非空值 | `'abc'` | 长度失败 | 长度失败 |
| 任意组合 | `'abcdef'` | 通过 | 通过 |

`WhenIn` 只控制长度检查，不跳过同组的必填规则。这里显式指定 `strict: true`，防止空串与 `null` 宽松匹配后漏掉长度检查。同组仍禁止将 `Optional()` 与 `Required*` 搭配。

#### 默认值与提交状态的对照

例如 `int $limit = 0` 同时声明 `Min(1)` 和下列一种跳过规则。同级 `mode` 已声明但未提交。

| 跳过规则 | 缺少 `limit`，默认值为 `0` | 显式提交 `limit=0` |
| --- | --- | --- |
| `Optional` | 解析值非 `null`，`Min(1)` 失败 | `Min(1)` 失败 |
| `SkipIfEmpty` | 未设置，跳过并交付 `0` | `0` 非空，`Min(1)` 失败 |
| `OptionalIfFieldUnset('mode')` | 两个字段均未设置，跳过并交付 `0` | 当前字段已设置，`Min(1)` 失败 |

后两行因缺键交付的 `0` 均不进入 `FILTER_PROVIDED`。

例如 `#[Param] public ?int $mode = 0;` 与 `#[Param] public ?string $text = null;` 属于同一 DTO。对 `text` 分别单独使用以下两条规则，且请求均省略 `text`。

- 规则 A 为 `new RequiredIf('mode', 0, strict: true)`，要求客户端实际提交匹配值才触发。
- 规则 B 为 `new WhenFieldIn('mode', [0], then: [new Required()], strict: true)`，按生效值选择分支。

| 输入 | `mode` 解析值 | `mode.hasSet` | 规则 A | 规则 B |
| --- | --- | --- | --- | --- |
| `{}` | `0` | false | 通过 | 失败 |
| `{"mode":null}` | `null` | false | 通过 | 通过 |
| `{"mode":0}` 或 `{"mode":"0"}` | `0` | true | 失败 | 失败 |
| `{"mode":1}` | `1` | true | 通过 | 通过 |

若改为对 `text` 使用 `OptionalIfFieldUnset('mode')`，前两行都会跳过本组。两行的 `FILTER_PROVIDED` 结果分别为 `[]` 和 `['mode' => null]`。跳过判定看 `hasSet`，导出看 `!fieldMissing`。

#### 同级金额区间

对于订单约定“两个金额均为 0 表示不限，否则上限大于下限”，应保留 `0` 参与分支判断。

```php
class OrderLimits extends AbstractDto
{
    #[Param(
        treatAsMissing: [null, ''],
        validate: [new OptionalIfFieldUnset('maxOrderAmount'), new Min(0)],
    )]
    public ?int $minOrderAmount = null;

    #[Param(
        treatAsMissing: [null, ''],
        validate: [
            new OptionalIfFieldUnset('minOrderAmount'),
            new Min(0),
            new WhenFieldIn(
                field: 'minOrderAmount',
                values: [0],
                then: [new Equal(0, strict: true)],
                else: [new GreaterThanField('minOrderAmount')],
                strict: true,
            ),
        ],
    )]
    public ?int $maxOrderAmount = null;
}
```

本例将原始 `null` 和空串视为缺失。处理后两端都缺失时不更新，只有一端有值时校验失败。`'0'` 与 `0` 经过整数转换后组成合法的零值区间。`0 / 100` 和 `10 / 10` 均失败，`10 / 20` 通过。

#### 嵌套对象的同级边界

```php
class PriceRangeDto extends AbstractDto
{
    #[Param(key: 'min-price')]
    public int $minPrice;

    #[Param(key: 'max-price', validate: [new GreaterThanField('minPrice')])]
    public int $maxPrice;
}

class PriceRequest extends AbstractDto
{
    #[Param]
    public int $basePrice;

    #[Param]
    public PriceRangeDto $standard;

    #[ListParam(itemClass: PriceRangeDto::class)]
    public array $ranges;
}
```

| 规则所在字段 | 引用目标 | 结果 |
| --- | --- | --- |
| `standard.maxPrice` | `minPrice` | 允许，只读取 `standard.minPrice` |
| `ranges[1].maxPrice` | `minPrice` | 允许，只读取 `ranges[1].minPrice` |
| `standard.maxPrice` | `basePrice` | 拒绝，不能向上查找父对象字段 |
| `basePrice` | `standard.minPrice` | 拒绝，不能向下读取子对象字段 |
| `ranges[1].maxPrice` | `ranges[0].minPrice` | 拒绝，不能跨列表元素比较 |
| `ranges[1].maxPrice` | `min-price` | 拒绝，外部读取键不参与内部引用 |

表中路径用于说明字段位置。若第二个区间的上限不大于下限，`ParamValidateFail` 报告外部路径 `ranges[1].max-price`。该路径只用于定位错误，不能作为规则的引用目标。

### 6.6 其他内置验证器与验收样例

5.x 拟提供 **66 条内置规则**。第 6.5 节定义 5 条必填与非空规则、7 条跳过规则和 2 条分支规则。本节按使用场景列出其余 52 条规则。

下表省略 `new`，每行单独执行。通过与失败列给出**验证器收到的解析值**，只表示该规则的结果。比如 `int` 字段原始输入 `"1"` 会先转成 `1`，`string` 字段的 `"1"` 仍是字符串。类型转换及最终交付见第 5.4 节。

#### 集合、枚举与相等判断

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `InArray([0, 1], strict: true)` | 状态必须属于白名单 | `0` | `2` |
| `NotInArray([0, -1], strict: true)` | 禁止保留编号 | `1` | `0` |
| `Equal(1, strict: true)` | 协议版本须完全相等 | `1` | `'1'` |
| `Different(0, strict: true)` | 排除一个特定值 | `1` | `0` |
| `Enum(Status::class, strict: true)` | 校验值枚举，假设 `Status` 仅有整数值 `0`、`1` | `1` | `'1'` |

无值枚举按区分大小写的成员名匹配。`Enum` 只校验，不将标量转成枚举实例。

`Equal` 与 `Different` 的比较参数为 `string|int|float|bool|null $compare`，保留传入的类型。例如 `Equal(true, strict: true)` 接受布尔值 `true`，拒绝整数 `1`。`Different(false, strict: true)` 拒绝布尔值 `false`，接受整数 `0`。`Different(null, strict: true)` 拒绝 `null`，接受空串。比较参数的类型与第 5.4 节的请求字段转换相互独立。

凡支持 `strict` 的规则暂定默认 `false`，是否改为 `true` 见第 11 节。以集合 `[0]` 为例，`InArray` 命中即通过，`NotInArray` 命中即失败，`SkipIfIn` 命中跳过本组，`WhenIn` 命中选 `then`。下表只比较值，涉及 `hasSet` 的规则还须满足第 6.5 节对应的前提。

| 字段声明 | 原始输入 | 解析值 | `strict: false` | `strict: true` |
| --- | --- | --- | --- | --- |
| `int $x = 0` | 缺键或 `"0"` | `0` | 命中 | 命中 |
| `string $x` | `"0"` | `'0'` | 命中 | 未命中 |
| `?int $x = null` | 显式 `null` | `null` | 命中 | 未命中 |
| `bool $x` | `false` | `false` | 命中 | 未命中 |

#### 数值、精度与金额

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `Integer()` | 整数或合法整数字符串 | `'12'` | `1.5` |
| `IsFloat()` | 能解析为有限浮点数 | `'1.25'` | `'1e999'` |
| `IsNumeric()` | 数字或数值字符串，允许科学计数法 | `'1e3'` | `'12元'` |
| `IsBool()` | 与第 5.4 节的 `bool` 接受范围一致，校验不改变值 | `false`、`1`、`'0'`、`'TRUE'`、`'false'` | `2`、`1.0`、`'yes'`、`' false '`、`''` |
| `AllDigital()` | 仅含数字的编码，保留前导零时用字符串 | `'0012'` | `'-12'` |
| `Min(10)` | 最低金额，含下界 | `10` | `9` |
| `Max(100)` | 单页条数，含上界 | `100` | `101` |
| `Between(1, 10)` | 闭区间内的数量 | `1` | `11` |
| `MultipleOf(5)` | 以 5 为步长的数量 | `15` | `16` |
| `Decimal(2)` | 金额或比率，最多两位小数，允许整数 | `'12.50'` | `'12.501'` |

**金额与比率共用 `Decimal(int $precision)`。** `precision` 必填，表示最大小数位数，负数在扫描时拒绝。按解析值的十进制表示校验，允许负号，须有整数部分。出现小数点时其后至少有一位数字。禁止科学计数法，不做舍入或截断。`Decimal(0)` 要求整数格式。

| 解析值 | `Decimal(0)` | `Decimal(2)` |
| --- | --- | --- |
| `'100'` | 通过 | 通过 |
| `'100.0'`、`'100.00'`、`'-100.01'` | 失败 | 通过 |
| `'100.001'`、`'100.'`、`'1e3'` | 失败 | 失败 |

```php
class AmountRequest extends AbstractDto
{
    #[Param(validate: [new Decimal(2), new Min(0)])]
    public string $amount;
}
```

上例中 `'-100.01'` 通过精度检查，在 `Min(0)` 失败。JSON 布尔值 `true` 不能转成金额 `'1'`，即使业务规则跳过也无法交付。需要保留输入格式时，客户端传字符串，字段也声明为 `string`。JSON 数字解码或 `float` 转换可能丢失末尾的零和原始指数写法。必须恰好两位小数时使用 `Regex`。若按最小货币单位传整数，可直接声明 `int` 并配合 `Min(0)`。

#### 字符、格式与长度

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `Alpha()` | 纯英文字母 | `'Ab'` | `'A1'` |
| `AlphaNum()` | 英文字母或数字 | `'A1'` | `'A-1'` |
| `AlphaDash()` | 英文字母、短横线或下划线，排除数字 | `'a_b-c'` | `'a_1'` |
| `Regex('/^P[0-9]{3}$/D')` | 自定义订单编码 | `'P001'` | `'P01'` |
| `IsEmail()` | 通知邮箱 | `'a@example.com'` | `'a@'` |
| `IsUrl(['https'])` | 回调 URL 限定协议 | `'https://example.com'` | `'http://example.com'` |
| `IsIp('IPV4')` | 只接收 IPv4 地址 | `'192.0.2.1'` | `'::1'` |
| `IsDomain()` | 域名及顶级域名格式 | `'example.com'` | `'localhost'` |
| `IsPhoneNumber()` | 11 位手机号，前两位符合 `1[3-9]` | `'13800138000'` | `'12800138000'` |
| `Length(3)` | 固定字节数或元素数 | `'中'` | `'中文'` |
| `MinLength(2)` | 至少两个元素 | `[1, 2]` | `[1]` |
| `MaxLength(2)` | 至多两个字节 | `'ab'` | `'中'` |
| `BetweenLength(2, 4)` | 字节数或元素数在闭区间内 | `'abcd'` | `'a'` |
| `MbLength(2)` | 固定字符数 | `'中文'` | `'中'` |
| `MinMbLength(2)` | 最少字符数 | `'中文'` | `'中'` |
| `MaxMbLength(2)` | 最多字符数 | `'中文'` | `'中文名'` |
| `BetweenMbLength(2, 4)` | 字符数在闭区间内 | `'中文名'` | `'中'` |

长度示例采用 UTF-8。普通长度规则对数组计算元素数，`Mb` 系列按字符计数。数字按其字符串形式计算长度。

两个边界共用一条错误消息时可写 `Between(1, 50)`，需要分别提示下限和上限时写 `Min(1)`、`Max(50)`。字节数和字符数的区间规则同理。

#### 同级比较、日期与时间戳

数值和相等比较假定同级 `base=10`。日期示例统一使用 UTC，`start='2025-01-01 00:00:00'`，`end='2025-01-02 00:00:00'`。同级比较读取解析值，包含默认值。数值大小比较要求两端均为数值。

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `GreaterThanField('base')` | 上限严格大于下限 | `11` | `10` |
| `LessThanField('base')` | 下限严格小于上限 | `9` | `10` |
| `EqualToField('base', strict: true)` | 两次录入一致 | `10` | `'10'` |
| `DifferentFromField('base', strict: true)` | 新旧值必须不同 | `11` | `10` |
| `Date('2025-01-01')` | 与指定日期为同一天 | `'2025-01-01 12:00:00'` | `'2025-01-02'` |
| `DateFormat('Y-m-d')` | 日期合法且文本完全符合格式 | `'2024-02-29'` | `'2025-02-29'`、`'2025-3-1'` |
| `DateAfter('2025-01-01')` | 晚于固定时间 | `'2025-01-02'` | `'2025-01-01'` |
| `DateBefore('2025-01-02')` | 早于固定时间 | `'2025-01-01'` | `'2025-01-02'` |
| `DateAfterField('start')` | 结束时间晚于起点 | `'2025-01-01 00:00:01'` | `'2025-01-01 00:00:00'` |
| `DateBeforeField('end')` | 起点早于结束时间 | `'2025-01-01'` | `'2025-01-02'` |
| `DateDiffWithField('start', 60)` | 查询跨度满足 `0 ≤ 当前时间 − start < 60 秒` | `'2025-01-01 00:00:59'` | `'2025-01-01 00:01:00'` |
| `Timestamp()` | 可按整数秒解析并往返的 Unix 时间戳 | `1700000000` | `'1700000000.5'` |
| `TimestampAfter('1700000000')` | 时间戳严格晚于阈值 | `1700000001` | `1700000000` |
| `TimestampBefore('1700000000')` | 时间戳严格早于阈值 | `1699999999` | `1700000000` |

**日期。** 七条日期规则都要求输入为有效日期。跨字段比较还要求目标日期有效。例如 2025 年 2 月只有 28 天，`'2025-02-29'` 在 `Date('2025-03-01')` 和 `DateAfter('2025-02-28')` 下均失败。`DateFormat` 还要求文本与指定格式完全一致。对于 `Y-m-d`，`'2025-03-01'` 通过，`'2025-3-1'` 失败。

**时间戳。** `Timestamp`、`TimestampAfter` 和 `TimestampBefore` 均要求合法的整数秒时间戳，支持整数及整数字符串。浮点数、小数文本、科学计数法和超出范围的值均失败。例如 `TimestampAfter('1700000000')` 接受 `1700000001`，拒绝 `1700000000.5`、`'1e11'` 和 `'1e999'`。使用时间戳比较规则时无需额外声明 `Timestamp()`。

#### 结构、去重、上传与自定义

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `IsObject()` | JSON 对象或非列表的 PHP 数组 | `['id' => 1]` | `[1, 2]` |
| `IsList()` | JSON 列表或从下标 0 开始的连续 PHP 列表 | `[1, 2]` | `['id' => 1]` |
| `DistinctInArray(strict: true)` | 整数或字符串元素无重复 | `[1, '1']` | `[1, 1]` |
| `DistinctInString(',')` | 按分隔符拆分后各项唯一 | `'a,b'` | `'a,a'` |
| `IsFile(maxSize: 1024, allowExt: ['png'])` | 成功上传，大小按字节，扩展名转小写后匹配 | `a.PNG`，1024 字节 | `a.png`，1025 字节，或 `a.jpg`，512 字节 |
| `Func([OrderRules::class, 'valid'])` | 自定义校验，示例回调要求当前值为正偶数 | `2` | `3` |

**容器形态。** `IsObject()`、`IsList()`、嵌套 DTO 和 `ListParam` 检查当前有效值的容器形态。当 JSON 输入未被替换时，按第 5.3 节区分对象和列表，包括空对象和只有数字键的对象。若原始值处理后改用默认值或 `null`，按替换后的值判断，`null` 既非对象也非列表。仅有 PHP 数组时，从下标 0 开始的连续整数键数组及空数组为列表，其余数组按对象判断。

普通业务规则使用解析值。JSON 对象和列表在 `Func` 的校验上下文中均为 PHP 数组，普通长度规则按当前层的元素个数计算。下表以 `#[Param] public array $extra;` 为例，各规则独立执行。

| 字段输入 | 业务解析值 | `NotEmpty()` | `Length(1)` | `IsObject()` | `IsList()` |
| --- | --- | --- | --- | --- | --- |
| JSON `{}` | `[]` | 失败 | 失败 | 通过 | 失败 |
| JSON `[]` | `[]` | 失败 | 失败 | 失败 | 通过 |
| JSON `{"a":1}` | `['a' => 1]` | 通过 | 通过 | 通过 | 失败 |
| JSON `{"0":"a"}` | `[0 => 'a']` | 通过 | 通过 | 通过 | 失败 |
| JSON `["a"]` | `[0 => 'a']` | 通过 | 通过 | 失败 | 通过 |
| 仅有 PHP 数组 `[]` | `[]` | 失败 | 失败 | 失败 | 通过 |
| 仅有 PHP 数组 `[0 => 'a']` | `[0 => 'a']` | 通过 | 通过 | 失败 | 通过 |
| 仅有 PHP 数组 `['id' => 1]` | `['id' => 1]` | 通过 | 通过 | 通过 | 失败 |

普通 `#[Param] array` 需要限制容器形态时才额外使用这两条规则。嵌套 DTO 和 `#[ListParam]` 自带结构检查，无需重复声明。第 5 节的结构绑定要求始终有效。

去重使用转换后的元素，声明 `itemType: ParamType::INT` 时输入 `[1, "1"]` 会先转为 `[1, 1]`。`Func` 接收校验上下文，返回 `true` 通过，返回 `false` 触发当前字段校验失败。自定义业务逻辑同样遵守本组跳过和同级引用范围。

## 7. 公共字段与控制器生命周期

### 7.1 声明前置方法

#### 一个登录检查

以下独立示例中，业务希望缺少 Cookie、长度不符和会话失效都返回 401。前置方法用可空形参接收会话，自行检查，成功后把管理员保存在控制器属性上。`findActiveAdmin` 由业务实现，仅在会话有效且管理员可用时返回该管理员，否则返回 `null`。

```php
abstract class SessionBase extends AnnotationController
{
    protected ?AdminUser $who = null;

    #[OnRequest]
    protected function checkLogin(
        #[Param(from: ParamFrom::COOKIE, key: 'admin_session')]
        ?string $session = null,
    ): bool {
        if ($session !== null && strlen($session) === 32) {
            $this->who = $this->findActiveAdmin($session);
        }
        if ($this->who === null) {
            $this->writeJson(401, null, '请先登录');
            return false;
        }
        return true;
    }
}

class ProfileController extends SessionBase
{
    #[Api]
    public function info(): void
    {
        $this->writeJson(200, ['adminId' => $this->who->adminId]);
    }
}
```

若希望缺键或格式不符走统一参数异常，可像下文 `AdminBase` 那样使用 `string $session` 和 `Length(32)`。此时参数校验失败会进入 `onException`，不会调用 `checkLogin`。格式正确但会话失效时才由方法写入 401。两种方式都无需额外的验证失败回调。

#### 多个前置方法与三种签名

业务字段优先通过 PHP 继承和 Trait 复用。例如分页字段可以放入抽象父类，租户信息可以放入 Trait。

```php
trait HasTenant
{
    #[Param(from: ParamFrom::HEADER, key: 'x-tenant-id')]
    public int $tenantId;
}
```

需要在调用 action 前执行的租户检查、登录检查、签名验证等逻辑，直接声明为 `#[OnRequest]` 方法。原生 `onRequest(?string $action): ?bool` 保留原有生命周期职责，不承担公共字段绑定。两者分别执行，不能将生命周期方法再标注为前置方法。

```php
#[Attribute(Attribute::TARGET_METHOD)]
class OnRequest
{
    public function __construct(public ?int $order = null) {}
}
```

前置方法必须为 `protected`、非静态，显式返回 `bool`。每个方法只注册一次，不能同时作为 `#[Api]`。按照第 2.3 节检查签名，所有顶层字段都必须显式指定 `from`。不合规的声明在扫描阶段抛出 `Annotation`。

同一个控制器可以同时使用三种前置方法。框架仅在方法声明了 DTO 参数时构造请求 DTO。

| 声明方式 | 示例 | 方法收到的数据 |
| --- | --- | --- |
| 单一非可空 DTO | `checkTenant(TenantRequest $request)` | 已完成校验和初始化的 `TenantRequest` |
| 所有形参均标注 `#[Param]` | `checkLogin(…)` | 按位置传入的会话字符串 |
| 无参数 | `checkPermission()` | 空参数列表，可读取当前控制器的属性 |

```php
class TenantRequest extends AbstractDto
{
    use HasTenant;
}

abstract class AdminBase extends AnnotationController
{
    protected ?TenantRequest $tenantRequest = null;
    protected ?AdminUser $who = null;

    #[OnRequest(order: 10)]
    protected function checkTenant(TenantRequest $request): bool
    {
        if (!$this->selectTenant($request->tenantId)) {
            $this->writeJson(403, null, '租户不可用');
            return false;
        }

        $this->tenantRequest = $request;
        return true;
    }

    #[OnRequest(order: 20)]
    protected function checkLogin(
        #[Param(
            from: ParamFrom::COOKIE,
            key: 'admin_session',
            validate: [new Length(32)],
        )]
        string $session,
    ): bool {
        $user = $this->findActiveAdmin($this->tenantRequest->tenantId, $session);
        if ($user === null) {
            $this->writeJson(401, null, '登录已失效');
            return false;
        }

        $this->who = $user;
        return true;
    }

    #[OnRequest(order: 30)]
    protected function checkPermission(): bool
    {
        if (!$this->canAccess($this->who, $this->getActionName())) {
            $this->writeJson(403, null, '没有操作权限');
            return false;
        }
        return true;
    }

    protected function onRequest(?string $action): ?bool
    {
        // login 豁免登录检查，此时 $this->who 为 null。
        return $this->allowAction($action, $this->who);
    }

    protected function afterAction(?string $actionName): void
    {
        $this->recordAccess(
            $actionName,
            $this->tenantRequest?->tenantId,
            $this->who?->adminId,
        );
    }
}
```

上例的租户选择、管理员查询、权限判断、放行策略和日志记录由业务实现。`findActiveAdmin` 只返回指定租户下通过会话检查的有效管理员，失败时返回 `null`。`allowAction` 接受可空的管理员，拒绝时由业务决定响应。依赖 action 字段的权限检查见第 9.4 节。

### 7.2 继承、重写与排序

扫描时从业务基类向最终控制器逐层检查每一层自己声明的方法。方法名按 PHP 的大小写不敏感规则识别。同名替换，不同名追加。

| 子类行为 | 生效实现 | 生效顺序 |
| --- | --- | --- |
| 不重写 | 继承父类实现 | 保持原顺序 |
| 新增 `#[OnRequest]` | 新方法 | 未指定时为 `0` |
| 重写并声明 `#[OnRequest]` | 子类实现 | `order` 为 `null` 时继承最近一次生效的顺序 |
| 重写并指定 `order` | 子类实现 | 使用新值，显式 `0` 同样有效 |
| 重写但遗漏 `#[OnRequest]` | 扫描失败 | 即使更下层重新标注也不能掩盖中间层错误 |

重写遵循 PHP 签名兼容规则。形参模式必须完整重写字段注解，父子方法的 `#[Param]` 不合并。框架只调用最终生效的方法。是否调用 `parent::方法名(...)` 由子类决定。`final` 禁止重写，仍允许接口显式豁免。

```php
class OrderController extends AdminBase
{
    #[OnRequest]
    protected function checkLogin(
        #[Param(
            from: ParamFrom::HEADER,
            key: 'x-admin-session',
            validate: [new Length(32)],
        )]
        string $session,
    ): bool {
        return parent::checkLogin($session);
    }

    #[OnRequest(order: 25)]
    protected function checkMerchant(): bool
    {
        return $this->merchantIsActive();
    }

    #[Api]
    public function list(#[Param] int $page = 1): void
    {
    }
}
```

先完成同名覆盖，再检查不同方法的最终 `order`。重复时抛出 `Annotation`，指出控制器、冲突顺序和方法名。按整数升序排列，最后才应用各 action 的豁免。两个首次声明且均省略 `order` 的方法同为 `0`，也属于冲突。禁止依赖声明位置或反射返回顺序。

上例的前置顺序为 `10 checkTenant → 20 checkLogin → 25 checkMerchant → 30 checkPermission`。登录字段只从请求头读取一次，父类接收子类显式传入的值，不重复绑定。若租户检查返回 `false`，连登录字段都不会读取。

### 7.3 接口豁免

`Api` 增加 `public array $ignoreOnRequest = []`，扫描时按第 7.2 节的大小写不敏感规则逐项匹配生效方法名。指向同一方法的项自动去重，只豁免一次。指定未知方法、普通方法、原生 `onRequest` 或通配符时扫描失败。不支持用布尔值关闭全部检查。豁免不连带跳过其他方法。

```php
class Auth extends AdminBase
{
    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::POST,
        ignoreOnRequest: ['checkLogin', 'checkPermission'],
    )]
    public function login(
        #[Param(validate: [new NotEmpty()])] string $account,
        #[Param(validate: [new Length(32)])] string $password,
    ): void {
        $this->loginForTenant($this->tenantRequest->tenantId, $account, $password);
    }

    #[Api(ignoreOnRequest: ['checkPermission'])]
    public function info(): void
    {
        $this->writeJson(200, [
            'tenantId' => $this->tenantRequest->tenantId,
            'adminId' => $this->who->adminId,
        ]);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(UpdateProfileRequest $request): void
    {
    }
}
```

| Action | 依次执行的前置方法 | 文档中的公共字段 |
| --- | --- | --- |
| `Auth::login` | `checkTenant` | `x-tenant-id` |
| `Auth::info` | `checkTenant → checkLogin` | `x-tenant-id`、`admin_session` |
| `Auth::update` | `checkTenant → checkLogin → checkPermission` | `x-tenant-id`、`admin_session` |
| `OrderController::list` | `checkTenant → checkLogin → checkMerchant → checkPermission` | `x-tenant-id`、`x-admin-session` |

例如 `Auth::info` 的豁免列表改为 `['checkPermission', 'CheckPermission', 'CHECKPERMISSION']`，最终执行顺序和文档与上表相同。运行时直接使用扫描结果，无需再次匹配名称。

被豁免的方法不读取来源、不校验、不创建 DTO、不执行，也不贡献请求文档、在线调试字段或请求体来源约束。原生 `onRequest` 仍在前面各阶段放行后执行。扫描时缓存每个具体控制器、每个 action 的最终方法列表和字段定义。不同方法的同名参数独立绑定，不覆盖或互相传递。请求数据、DTO 实例和提交集合均不进入该缓存。

豁免时由业务保证剩余方法的依赖成立。上例 `login` 同时豁免登录与权限检查，因为 `checkPermission` 依赖 `checkLogin` 写入的管理员。`info` 只豁免权限检查，仍可读取已认证的管理员。框架不根据属性访问推断或补执行前置方法。

### 7.4 分发与中断

**先执行所有生效的 `#[OnRequest]`，再执行原生 `onRequest($action)`。两者全部放行后才开始绑定 action 参数。** `order` 只对注解前置方法排序。原生方法的位置固定，不参与排序或接口豁免。

分发入口先确认目标已注册为 action。未注册的目标按第 2.2 节处理。已注册接口按以下顺序执行。

1. 执行类级 `PreCall`。
2. 检查 HTTP 方法。
3. 注入控制器属性。
4. 按第 7.2、7.3 节确定的顺序逐个执行 `#[OnRequest]`。每次只绑定、校验当前方法的参数，按需构造 DTO，然后立即调用。只有返回 `true` 才进入下一步。
5. 调用一次原生 `onRequest($action)`。即使没有生效的注解前置方法也执行此步。只传 action 名，返回 `true` 或 `null` 均放行。
6. 绑定和校验 action 参数，按需构造业务 DTO。
7. 执行方法级 `PreCall`。
8. 调用 action，暂存其返回的转发路径。
9. 在 `finally` 中调用一次 `afterAction($action)`。

#### 中断与异常

| 中断位置 | 已完成的处理 | 后续行为 |
| --- | --- | --- |
| 类级 `PreCall` 返回 `false` | 已确认 action 注册 | 跳过 HTTP 方法检查、属性注入和后续业务阶段 |
| 某个 `#[OnRequest]` 返回 `false` | 当前方法已完成绑定和调用 | 不绑定剩余前置方法，不调用原生 `onRequest`，不绑定 action |
| 原生 `onRequest` 返回 `false` | 所有生效的注解前置方法均已通过 | 不绑定 action，不执行方法级 `PreCall` |
| 方法级 `PreCall` 返回 `false` | action 参数已校验，所需 DTO 已构造 | 不调用 action |
| 前置方法或 action 参数绑定失败 | 仅完成此前的阶段 | 当前待绑定的方法不执行，异常交给 `onException` |
| HTTP 方法检查、属性注入或业务调用抛出异常 | 保留此前已完成的处理 | 异常交给 `onException`，停止后续业务阶段 |

返回 `false` 是正常业务中断。框架不因此调用 `onException`，也不代写响应。调用方可先写入响应再返回 `false`。若抛出异常，即使 `onException` 正常返回也不恢复原流程。

已注册接口在正常返回、提前中断、异常或返回转发路径时均执行第 9 步，包含 `onException` 再次抛出异常的情况。`afterAction` 自身抛出的异常交给 `onException`，不重复执行 `afterAction`。

**只有 action 和 `afterAction` 均正常完成，才把 action 返回的转发路径交给分发器。** 任一阶段中断或抛出异常均取消本次转发。即使 `onException` 处理异常后正常返回，也不恢复暂存的路径。

**JSON 按需解析。** 扫描只检查来源配置。请求处理中，若前置方法只读 Cookie 并返回 `false`，即使 action 声明了 JSON 来源且请求体格式错误，也按前置方法的结果中断。若前置方法自身需要读取 JSON，格式错误会在调用该方法前进入 `onException`。同一请求内可复用已解码的 JSON，保留原始报文。每个方法仍独立绑定，不能提前校验后续方法的字段。

`AnnotationController::__hook()` 统一编排上述阶段，避免与 HTTP 父类重复调用原生 `onRequest`、action 或 `afterAction`。未注册路径的清理细节留给 RFC-0003。

#### 外部回调 PreCall

需要在不同控制器间共用外部回调时可使用 `#[PreCall]`。回调签名固定，仅返回 `false` 时中断，异常处理遵循本节约定。

| 位置 | 回调实参 | 调用时机 |
| --- | --- | --- |
| 控制器类 | `($actionName, $request, $response)` | 第 1 步，检查 HTTP 方法之前 |
| action 方法 | `($request, $response)` | 第 7 步，action 参数绑定成功之后、调用之前 |

```php
#[PreCall([Hooks::class, 'checkMaintenance'])]
class ReportController extends AnnotationController
{
    #[Api]
    #[PreCall([Hooks::class, 'checkQuota'])]
    public function export(#[Param(validate: [new Min(1)])] int $id): void
    {
    }
}
```

示例中的 `Hooks` 提供两个公开静态方法。`checkMaintenance` 返回 `false` 时不会读取 `id`。若 `id` 校验失败，`checkQuota` 不执行。两个回调接收 HTTP 请求和响应对象，均不接收已绑定的业务参数或 DTO。`PreCall` 不参与 `OnRequest` 排序、豁免及控制器属性共享。需要声明字段或访问控制器实例的公共检查使用 `#[OnRequest]`。

### 7.5 控制器属性共享与作用域

同一次分发的前置方法、原生 `onRequest`、action、`onException` 和 `afterAction` 使用同一个控制器实例。业务需要复用数据时，在检查成功后显式赋给 `protected` 实例属性，子类直接读取。前置方法的 `bool` 返回值只决定是否继续。

| 第 7.1 节的数据 | 写入时机 | 使用位置 |
| --- | --- | --- |
| `$tenantRequest`，已校验的请求 DTO | `checkTenant` 确认租户可用后保存收到的实例 | `checkLogin` 和子类 `Auth::login`、`Auth::info` 直接读取 `tenantId` |
| `$who`，认证后的业务对象 | `checkLogin` 确认会话有效后保存管理员 | `checkPermission`、原生 `onRequest` 和子类 `Auth::info` 使用同一对象 |
| `$session`，普通形参 | 仅供 `checkLogin` 查询会话，本例不保存 | 不追加到 action 参数，也不进入 action 的请求 DTO |

建议将可能因豁免或中断而没有赋值的共享属性初始化为 `null`。后续方法读取的是当前实例上的实际值。若租户检查通过但登录失败，`afterAction` 可以记录租户 ID，管理员 ID 仍为 `null`。若类级 `PreCall` 已中断，两个值都可能为空。重写前置方法时，子类负责维持后续方法所依赖的属性赋值约定。

框架不自动保存前置参数、DTO 或业务结果，不将其写入 Context，也不增加控制器取值方法。共享值不放入静态属性或扫描缓存。内部转发先完成当前控制器的 `afterAction`，目标控制器使用新实例，独立执行其生效的前置方法，不继承上一次分发的实例属性。

#### Context 的读取时机

`ParamFrom::CONTEXT` 仍是独立的显式参数来源。只有业务主动写入 Context 时，后续读取才可能看到该值。

| 读取方式 | 时机 |
| --- | --- |
| 控制器属性 `#[Context]` | 第 7.4 节第 3 步注入一次。前置方法随后写入同名键不会自动刷新该属性 |
| 前置方法参数或其根 DTO 字段的 `ParamFrom::CONTEXT` | 绑定当前前置方法时读取，可见此前方法显式写入的值 |
| action 参数或其根 DTO 字段的 `ParamFrom::CONTEXT` | 原生 `onRequest` 放行后在第 6 步读取 |

例如业务在 `checkTenant` 中主动写入整数键值 `'tenantId' => 7`，后续方法可用 `#[Param(from: ParamFrom::CONTEXT, key: 'tenantId')] int $tenantId` 接收。豁免 `checkTenant` 只取消该方法的执行，不会清除已有的 Context 键。内部转发可能仍处于同一协程，显式写入的 Context 数据由业务管理其共享范围和清理时机。

## 8. 响应与完整示例

首阶段保留 `responseParam` 作为响应文档声明。响应文档类可以使用普通 PHP 类，不强制继承 `AbstractDto`。实际 HTTP 状态码、序列化及响应写入继续由业务控制。分发器按第 7.4 节的完成条件处理转发，自动响应留给 RFC-0004。

下面是一组独立的 5.x 示例，展示查询参数、请求头、JSON、嵌套 DTO 和对象列表。代码省略命名空间和导入，不依赖上文同名示例。

```php
#[ApiGroup('订单管理')]
class OrderController extends AnnotationController
{
    #[Api(
        description: '订单列表',
        responseParam: OrderListResponse::class,
    )]
    public function list(OrderListRequest $request): void
    {
        // 使用 $request->page、$request->pageSize 和 $request->orderNo 查询订单。
    }

    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::JSON,
        description: '创建订单',
        responseParam: CreateOrderResponse::class,
    )]
    public function create(CreateOrderRequest $request): void
    {
        // 校验通过后可读取 $request->address->city 和 $request->items[0]->productId。
        // 实际响应由业务代码写入。
    }
}

abstract class PageRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    #[Param(validate: [new Min(1), new Max(100)])]
    public int $pageSize = 20;
}

class OrderListRequest extends PageRequest
{
    #[Param]
    public ?string $orderNo = null;

    #[Param]
    public ?int $status = null;
}

class CreateOrderRequest extends AbstractDto
{
    #[Param(from: ParamFrom::HEADER, key: 'x-user-id')]
    public int $userId;

    #[Param(validate: [new Required()])]
    public AddressDto $address;

    /** @var OrderItemDto[] */
    #[ListParam(
        itemClass: OrderItemDto::class,
        validate: [new NotEmpty()],
    )]
    public array $items;

    #[Param]
    public ?string $remark = null;
}

class AddressDto extends AbstractDto
{
    #[Param(validate: [new NotEmpty()])]
    public string $province;

    #[Param(validate: [new NotEmpty()])]
    public string $city;

    #[Param(validate: [new NotEmpty()])]
    public string $address;
}

class OrderItemDto extends AbstractDto
{
    #[Param]
    public int $productId;

    #[Param(validate: [new Min(1)])]
    public int $quantity = 1;
}

class OrderListResponse
{
    #[ResParam(description: '订单总数', exampleValue: 12)]
    public int $total;

    #[ResParam(itemClass: CreateOrderResponse::class, description: '订单列表')]
    public array $items;
}

class CreateOrderResponse
{
    #[ResParam(description: '订单 ID', exampleValue: 1001)]
    public int $id;

    #[ResParam(description: '订单编号', exampleValue: 'ORDER20260001')]
    public string $orderNo;
}
```

创建订单时，请求头提供 `x-user-id: 1001`，JSON 请求体如下。

```json
{
    "address": {
        "province": "广东省",
        "city": "深圳市",
        "address": "南山区"
    },
    "items": [
        {"productId": 101},
        {"productId": 102, "quantity": 2}
    ]
}
```

预期交付的 `userId` 为整数 `1001`，第一个明细的 `quantity` 为默认值 `1`，第二个为 `2`，`remark` 为 `null`。

## 9. 从真实业务提取的验收用例

样本取自 `pay-api` 的 `App/HttpController`（`904012c`）。254 个直接声明 `#[Api]` 的方法包含 243 个 POST 接口和 11 个 GET 接口，共声明 823 个业务字段。243 个 POST 接口中，190 个至少有一个字段按 GET、POST 顺序读取，涉及 721 个字段。其中 187 个接口的全部业务字段都使用这一顺序。样本中有 51 个字段使用 `NULL_WHILE_EMPTY`，其中 50 个同时声明 `ignorePassArgWhenNotSet: true`。这些数据用于选择高频场景。

业务字段数量不决定绑定方式。样本中有 20 个方法没有业务字段，170 个方法只声明了 1～3 个业务字段。需区分缺键与显式清空时，即使只更新一个字段也适合用 DTO。

以下用例以给出的声明为准，可以用独立控制器和 DTO 验证，无需连接业务数据库。验收关注读取哪个值、是否通过校验、交付和导出哪些字段、调用了哪些方法。示例中的空值策略由具体接口选择。项目当前的取值方式、数据表约束和路由配置不能推导出框架默认行为。

### 9.1 入口、来源与查询

订单查询允许 POST 请求同时携带查询参数和表单字段。分页直接使用 DTO 属性，查询条件只导出允许筛选且实际提交的字段。

```php
class OrderQuery extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    #[Param(validate: [new Between(1, 50)])]
    public int $pageSize = 10;

    #[Param(treatAsMissing: [null])]
    public ?int $agentId = null;

    #[Param(treatAsMissing: [null])]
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
    public function orderList(OrderQuery $request): void
    {
        $where = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED,
            only: ['agentId', 'orderNum'],
        );
        // 业务查询另取 $request->page、$request->pageSize 和 $request->channel。
    }
}
```

| 请求输入 | 校验、交付与导出 |
| --- | --- |
| POST，未提交字段 | 通过，分页为 `1`、`10`，`$where` 为 `[]` |
| 查询串 `agentId=7`，表单 `agentId=8&page=2` | 通过，`page` 为整数 `2`，`$where` 为 `['agentId' => 7]` |
| 查询串分别给出 `pageSize=1`、`pageSize=50`、`pageSize=0`、`pageSize=-1` | 前两项通过，后两项违反下界 |
| 查询串 `pageSize=51`，表单 `pageSize=10` | 校验失败，不使用表单值重试 |
| 查询串和表单都有 `x-channel`，请求头未提供该键 | `channel` 为 `null`。补上请求头 `x-channel: web` 后只交付 `'web'` |
| GET 请求，即使查询字段全部合法 | HTTP 方法检查失败，不调用 action |

补充用例覆盖独立形参和来源冲突。

| 声明与输入 | 预期结果 |
| --- | --- |
| `#[Param] ?string $targetUrl = null` 继承上例来源，查询串与表单给出不同值 | 形参接收查询串的值，文档按 GET、POST 排列。业务可使用该形参重定向 |
| `?string $id = null` 的 `#[Param]` 声明 `from: [ParamFrom::GET, ParamFrom::COOKIE], treatAsMissing: ['']`，Cookie 含 `id=7` | 查询串缺键时交付 `'7'`，查询串为 `id=` 时交付 `null` |
| `paramFrom` 为空数组、含 `HEADER` 或含非枚举元素 | 扫描时报 `Annotation`。仅在字段上指定 `HEADER` 合法 |
| 字段来源为 `[GET, CONTEXT]`、`[DI, HEADER]`、`[RAW_POST, GET]` 或 `[FILE, POST]` | 均在扫描时拒绝。不同字段分别使用 `POST` 和 `FILE` 时允许上传 |
| 分别使用 `DI`、`CONTEXT`，返回值类型与字段声明一致 | 返回 `null` 时按缺失处理。返回 `0`、`false` 或 `''` 时保留键和值，除非命中显式输入处理规则 |
| 同一 DTO 分别用于默认来源为 `JSON` 和 `[GET, POST]` 的两个 POST 接口 | 两个接口各自继承来源。交换扫描及调用顺序，文档和交付结果保持不变 |
| 第 3.1 节的 `MerchantController::search` 收到查询串 `page=2`、表单 `page=3&keyword=book` 和请求头 `x-channel: web` | `self::FORM_SOURCES` 与内联数组等价。交付 `2`、`'book'`、`'web'`。同名表单字段不能覆盖请求头 |

#### 表单内的 JSON 字符串

`Administrator::updateAccessModule` 使用表单传递权限配置。可将形参声明为 `#[Param] string $permissions`，接口使用 `allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST`。以表单解码后的字段值为准。

| `permissions` 表单值 | 框架交付 | 业务处理 |
| --- | --- | --- |
| `{"view":1}` | 原样交付字符串 | 解码并检查权限键和值 |
| `{` | 仍交付字符串，不触发 JSON 请求体解析 | 业务可拒绝格式错误的配置 |

该场景只需普通字符串字段，无需二次解码注解。

### 9.2 更新、清空与条件校验

#### 可选的整数开关

本例约定未传、原始 `null` 和空串表示不修改，整数 `0` 表示关闭，`1` 表示开启。接口从 JSON 读取字段。

```php
class UpdateAccessRule extends AbstractDto
{
    #[Param(
        treatAsMissing: [null, ''],
        validate: [new Optional(), new InArray([0, 1], strict: true)],
    )]
    public ?int $forbidForeign = null;
}
```

| JSON 输入 | 校验与属性值 | `FILTER_PROVIDED` |
| --- | --- | --- |
| `{}`、`{"forbidForeign":null}` 或 `{"forbidForeign":""}` | 通过，`null` | `[]` |
| `{"forbidForeign":"0"}` 或 `{"forbidForeign":0}` | 通过，整数 `0` | `['forbidForeign' => 0]` |
| `{"forbidForeign":1}` | 通过，整数 `1` | `['forbidForeign' => 1]` |
| `{"forbidForeign":2}` 或 `{"forbidForeign":"abc"}` | 失败 | 不交付 DTO |

若接口希望拒绝空串，将上例改为 `treatAsMissing: [null]`，其余声明不变。此时 `""` 无法转换为整数，也无法通过严格的 `InArray`。若业务允许清空，可声明 `treatAsMissing: [null], treatAsNull: ['']`，同一输入通过校验并导出 `['forbidForeign' => null]`。业务层须自行确认目标属性允许清空。

#### 非客户端来源与写入范围

假设更新 DTO 映射了表单字段 `name`、`CONTEXT` 字段 `tenantId` 和 `DI` 字段 `service`。客户端只提交 `name=demo`，上下文提供整数 `7`，容器提供符合声明的服务实例。

| 调用 | 预期结果 |
| --- | --- |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED)` | 包含 `name`、`tenantId` 和 `service` 三个键，值沿用第 4.2 节的导出规则 |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED, only: ['name'])` | 仅得到 `['name' => 'demo']`，可作为业务允许写入的字段集合 |
| `$dto->hasProvided('tenantId')`、`$dto->hasProvided('service')` | 均为 `true`，只检查提交记录，不导出服务对象 |

本例的请求文档和在线调试只列出 `name`。若服务端缺少无默认值的非可空 `tenantId` 或 `service`，绑定失败，客户端不能通过表单同名字段补值。

#### 其他更新与查询用例

下表各行独立验证。更新用例只检查相关字段的 `FILTER_PROVIDED` 结果。未特别指定时，使用 POST 接口和 JSON 来源。

| 业务意图与声明 | 输入与验收结果 |
| --- | --- |
| 密码留空、备注清空与显式清空昵称，按第 4.3 节声明 | 携带有效 `id`，密码和备注传空串、昵称传 `null`，排除 `id` 后只导出 `['remark' => null, 'nickname' => null]`。密码改为 `'abc'` 时整次校验失败 |
| 解除关联，`?int $configId = null` 声明 `treatAsNull: [0, '0']` | 缺键导出 `[]`，原始 `0` 和 `'0'` 导出带键的 `null`，`'+0'` 转换为整数 `0` 后不再匹配。字符串标记可单独声明 `treatAsNull: ['none']` |
| 关闭频率限制，按第 6.1 节 `LimitRequest` 声明 | `queryLimit='0'` 导出整数 `0`，`5` 失败。只提交限制值不会自动增加周期字段 |
| 金额上下限，按第 6.5 节 `OrderLimits` 声明 | 两端均缺失或均为空串时导出 `[]`。仅提交一端有效值、`0/100`、`10/10`、`20/10` 均失败。`0/0`、`10/20` 导出两个整数。分别用表单字符串和 JSON 整数验证 |
| 新增时按模式要求凭据，`int $mode` 限制在 0、1，两个可空字符串分别声明 `RequiredIf('mode', 0)` 和 `RequiredIf('mode', 1)` | 仅传 `mode=0` 时缺公钥失败，补上非空公钥通过。仅传 `mode=1` 时缺证书失败，补上非空证书通过 |
| 更新时只校验提交的凭据，两个字段均声明 `treatAsMissing: [null]` 和 `[new Optional(), new MinLength(1)]` | 只修改名称时无需凭据。显式提交空串时长度校验失败。已有凭据能否满足切换模式的要求由业务层判断 |
| 可选耗时，`?float $pageLoadTime = null` 声明 `treatAsMissing: [null]` | 原始 `null` 不导出，`"0"` 导出浮点数 `0.0`，空串无法交付。若接口还需忽略空串，可将其加入 `treatAsMissing` |
| 数值查询，`int $checkCount = 15` 限制为 1～1000，`float $checkAmount = 1.0` 限制为 0～99999999.99 | 缺键交付默认值，金额两端均通过，`'0'` 交付 `0.0`。次数为 `0` 或金额越界时失败 |

### 9.3 前置方法、请求体与回调

#### 公共登录字段与业务请求体

以 `Admin/Base` 和 `Agent/Base` 的会话来源为例。假设 `checkLogin` 对会话字段声明 `from: [ParamFrom::COOKIE, ParamFrom::POST, ParamFrom::GET]`。先应用接口豁免，再检查所有生效字段的来源。扫描结果与某次请求是否携带 Cookie 无关。

| 业务接口 | 扫描与绑定结果 |
| --- | --- |
| POST 表单 | 允许。会话按 Cookie、表单、查询串顺序取值 |
| POST，action 有字段读取 JSON | 抛出 `Annotation`，前置方法的表单来源与 JSON 冲突 |
| POST，分别组合 XML 与表单字段、XML 与上传文件、XML 与 JSON | 三种组合均抛出 `Annotation`，跨方法声明时结果相同 |
| POST，前置方法读 `RAW_POST`，action 读 XML | 允许。前置方法先读取原始字节，放行后才按 XML 解析 |
| GET，action 只读查询串 | 抛出 `Annotation`，生效的前置方法仍声明了请求体来源 |
| 上述两个冲突场景中，子类显式覆写 `#[OnRequest]`，会话只读请求头和 Cookie | 两种接口均可通过来源检查，按覆写后的顺序读取会话 |
| 登录接口显式豁免 `checkLogin` | 该方法的来源不参与检查，其他生效方法仍照常检查 |

框架不根据 HTTP 方法或请求头自动删减候选来源。若多个接口共用登录检查，业务可选用它们都支持的来源。

#### 运行时调用顺序

以下用例假设来源检查已通过、请求方法合法且其他检查放行。测试时记录每个方法的绑定与调用，分别统计原生 `onRequest`、`onException` 和 `afterAction` 的次数。已注册接口的每次分发都应恰好执行一次 `afterAction`。

| 第 7 节场景 | 验收结果 |
| --- | --- |
| `Auth::update` 正常请求，配置两级 `PreCall` | 类级 `PreCall` → HTTP 方法检查 → 属性注入 → `checkTenant` → `checkLogin` → `checkPermission` → 原生 `onRequest` → 绑定 `UpdateProfileRequest` → 方法级 `PreCall` → `update` → `afterAction`。各前置方法均在自身调用前绑定 |
| 第 7.1 节的 `ProfileController::info` 分别缺少 Cookie、收到空串、长度错误或会话失效 | 四种情况均由 `checkLogin` 响应 401 并返回 `false`。不调用 `onException`、原生 `onRequest` 或 `info` |
| `Auth::login` 只提交合法租户头和登录表单 | 仅执行 `checkTenant` 和原生 `onRequest` 两项前置检查。不读取会话，`$who` 为 `null`，子类可读取父类保存的同一个 `TenantRequest` |
| `Auth::info` 会话有效 | `checkLogin` 读取租户 ID，写入认证后的 `$who`。原生 `onRequest` 和 `info` 读到同一管理员对象，`info` 无需声明参数，Context 中没有框架自动写入的值 |
| `OrderController::list` 的 `checkMerchant` 返回 `false` | 已完成顺序 10、20、25 的检查，顺序 30 的 `checkPermission`、原生 `onRequest` 和 action 均不执行。`afterAction` 能读到已保存的租户和管理员 |
| 所有注解前置方法均被豁免，原生 `onRequest` 返回 `null` | 原生方法仍执行一次，随后绑定 action 参数并调用 action |
| `checkTenant` 返回 `false` 且缺少登录 Cookie | 不读取 Cookie，不触发登录参数错误。`afterAction` 中两个共享属性均为 `null` |
| `checkLogin` 收到长度合法但已失效的会话，写入 401 并返回 `false` | 响应保持不变，不进入 `onException`。不执行权限检查、原生 `onRequest` 和 action 绑定。`afterAction` 只能读到已保存的租户 |
| `checkLogin` 的会话长度校验失败 | 不调用 `checkLogin`，`ParamValidateFail` 进入 `onException`。租户已保存，管理员为空，后续业务阶段不执行 |
| 原生 `onRequest` 返回 `false`，此前仅从请求头和 Cookie 取值，action 的 JSON 请求体为 `{` | 不解析 JSON、不构造 action DTO、不执行方法级 `PreCall`，也不调用 `onException` |
| 原生 `onRequest` 抛出异常，`onException` 正常返回或再次抛出 | 两种情况下均不绑定 action，`afterAction` 各执行一次 |
| 类级或方法级 `PreCall` 分别返回 `false` | 前者在属性注入前中断，后者在 action 绑定后中断。两者均不调用 action，不因返回 `false` 触发 `onException` |
| `afterAction` 自身抛出异常 | 该异常进入 `onException`，不再次调用 `afterAction` |
| 第 7.4 节的 `ReportController::export` 收到 `id=0`，类级回调放行 | 类级回调收到 `'export'`、请求和响应。`Min(1)` 失败后不调用方法级回调。改为 `id=1`，方法级回调只收到请求和响应 |

#### 属性、Context 与转发

| 场景 | 验收结果 |
| --- | --- |
| 同一控制器类的两个请求分别认证不同管理员 | 各自的 action 和 `afterAction` 只看到本次分发保存的管理员。另一次豁免登录的请求中 `$who` 从 `null` 开始 |
| 属性注入时 Context 的 `tenantId` 为 `3`，第一项前置检查显式写入 `7` | 已注入的控制器属性仍为 `3`。后续前置方法和 action 通过 `ParamFrom::CONTEXT` 均读到 `7`。若豁免写入方法，两者仍读到 `3` |
| action 返回另一已注册接口的转发路径 | 原控制器先执行 `afterAction`。目标控制器从自己的属性初始值开始，独立执行前置检查及原生 `onRequest`，最后执行自己的 `afterAction`。同一协程中业务显式写入且未清理的 Context 值仍可读取 |
| action 返回 `'/target'`，随后 `afterAction` 抛出异常 | `onException` 正常返回或再次抛出时均不分发 `/target`。本次 `afterAction` 只执行一次 |

#### 请求体按需解析与回调

| 声明与输入 | 验收结果 |
| --- | --- |
| 管理员、代理各自用 `#[OnRequest]` 检查会话，各自的登录 action 豁免该方法 | 登录时不读取对应会话，文档也不展示该字段。访问资料接口时只检查本组会话，失败则不调用 action |
| 前置方法只读 Cookie 并返回 `false`，action 读取 JSON，请求体为 `{` | 按前置方法结果中断，不触发 JSON 解析异常，不构造 action DTO |
| 同一请求改为注解前置方法返回 `true`，原生 `onRequest` 放行，action 的 JSON 字段声明 `Optional` | 绑定 action 时抛出 `ParamValidateFail` 并进入 `onException`，不调用 action |
| 前置方法本身读取 JSON，请求体为 `{` | 绑定前置字段时抛出 `ParamValidateFail`，前置方法和 action 均未被调用 |
| POST 接口只有一个字段，来源为 `[ParamFrom::GET, ParamFrom::JSON]`，请求体为 `{` | 查询串已命中合法值时正常交付。删除该键后才读取 JSON 并报错 |
| 前置方法从 JSON 读取账户、签名和时间戳，action 从同一请求读取订单字段，请求体含额外键 | 前置方法可访问完整原始报文，额外键不丢失。通过后 action 只接收自己的字段，拒绝时不绑定订单 DTO。文档展示两组生效字段 |
| 第 3.3 节的 `PaymentCallback::notify` 收到带空白和额外字段的 JSON，签名有效 | 允许 `RAW_POST` 与 `JSON` 分别用于两个方法。验签收到逐字节一致的原文，放行后 DTO 只映射 `orderNo` |
| 同一回调的签名覆盖 `{"orderNo":"A"}`，查询串为 `?orderNo=B` | 验签通过后 action 交付 `'A'`。在线调试只提供签名头和一份 JSON 请求体，不额外要求 `body` |
| 同一回调收到格式错误的 JSON，签名头已提供 | 验签返回 `false` 时停在 401，不解析 JSON。验签放行后才在绑定 action 时抛出 `ParamValidateFail` |
| 无业务形参的回调自行读取请求头、原始报文并写入响应 | 不要求空 DTO，不提前消耗报文，不覆盖业务已写入的响应。另测 PNG 输出和重定向 |

### 9.4 框架验收与项目集成的边界

#### 接口权限与字段权限

接口权限只依赖当前身份和目标 action，可以在 `#[OnRequest]` 中检查。字段权限依赖本次实际修改的内容，在 action 绑定后检查。以商户配置更新为例，`AdminBase` 已完成租户、会话和接口权限检查，子类再按提交的字段决定能否写入。

```php
class UpdateMerchantRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $id;

    #[Param(validate: [new Optional(), new MinLength(1)])]
    public ?string $merchantName = null;

    #[Param]
    public ?string $apiKey = null;
}

class MerchantSettings extends AdminBase
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(UpdateMerchantRequest $request): void
    {
        $changes = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED,
            only: ['merchantName', 'apiKey'],
        );

        if (array_key_exists('apiKey', $changes)
            && !$this->canEditCredentials($this->who)) {
            $this->writeJson(403, null, '无权修改凭据');
            return;
        }

        if ($changes !== []) {
            $this->updateMerchant($this->who, $request->id, $changes);
        }
        $this->writeJson(200);
    }
}
```

本例允许清空凭据。`id` 只用作更新条件，字段授权和写入共用同一个 `$changes`。`canEditCredentials` 和 `updateMerchant` 由业务实现，后者还应按当前身份限定可更新的商户范围。

| 输入 | 验收结果 |
| --- | --- |
| `{"id":7,"merchantName":"新名称"}` | 只更新名称，无需凭据修改权限 |
| `{"id":7,"apiKey":null}` | 显式清空也要求凭据修改权限。无权限时响应 403，有权限时写入 `['apiKey' => null]` |
| `{"id":7,"merchantName":"新名称","apiKey":"new"}` 且无凭据修改权限 | 整次拒绝，名称也不写入 |
| `{"id":7}` | 没有待写字段，不发起更新 |

#### 项目集成边界

- **取值一致性。** `Common::alipayUuidAuth` 的注解声明 GET 优先，方法内再次调用 `getRequestParam()` 会按表单优先读取。项目应统一校验和使用的值。框架按声明顺序交付，不能从业务代码的第二次读取推断优先级。
- **写入与授权。** `Alipay::updateMerchantIpAccessRule` 将数据赋给非可空整数属性。输入允许清空而目标不接受 `null` 时，需要项目协调声明与赋值。对敏感字段，业务可在 action 内用 `array_key_exists` 检查导出结果，覆盖显式清空。权限不足时不得写入。授权、关闭限制时同步清零周期等联动和实际写库由业务层测试。
- **路由注册。** `Router::initialize` 中的微信回调用同一路径处理 GET 地址校验和 POST 事件通知。可按 HTTP 方法分别路由到两个已注册的 `#[Api]` action，各自执行第 7.4 节的流程。也可像现有项目一样由路由直接调用业务方法，此时不经过注解分发，路由和业务自行处理方法、参数和响应。两种方式均无需扩展 `allowMethod`。对 `ThirdPayWayNotify` 等控制器，判断是否遗漏对外入口还需核对路由及业务要求。

#### 框架验收检查

- 按第 2.2 节覆盖 action 直接继承、重写后重新标注、重写后省略 `#[Api]` 三种情况。检查文档与真实入口一致，继承接口使用具体子类的前置列表和有效来源。
- 逐行验证第 3.4 节的同层重复映射。继承 `paramFrom` 后来源重叠、嵌套对象内重复映射同一个键均扫描失败。分别让 `GET.id`、`HEADER.id` 失败，确认错误来源可辨。前置方法和 action 同读 `JSON.id` 时，确认调试只提交一次，校验失败能定位到对应方法。
- 验证第 5.2 节四种合法 `itemType` 及不支持的类型。对照有无 `itemType` 时 `itemValidate` 读到的值和类型。`itemClass` 与非空 `itemValidate` 同时声明时扫描失败，列表级 `validate` 与 `itemClass` 仍可共用。
- 默认值包含数组内对象或引用时扫描失败。对合法嵌套数组，在一次请求中修改元素后，第二次缺键绑定仍取得原始默认值。
- 验证只读及框架不可写的映射属性在扫描时被拒绝。验证 `initialize()` 只调用一次，派生字段不进入 `FILTER_PROVIDED`。
- 在业务方法中核对 `hasProvided()` 与本层 `FILTER_PROVIDED` 的键一致。覆盖外部别名、显式清空、自动创建、未映射属性和未知属性。修改已提交属性后，提交状态不变，导出值随属性更新。单独查询提交状态时不调用子对象的 `jsonSerialize()`。
- 同一组扁平字段分别声明为形参和 DTO 属性，比较缺键、显式 `null`、默认值、类型错误、前后字段互引、外部键和文档。顺序改变不能影响跨字段校验。
- 分别验证第 5.1 节的直接循环、经列表间接循环和同级复用。交换自动创建字段与引用字段的声明顺序，验证解析值、交付对象和导出集合不变。
- 用第 5.2 节的混合输入验证列表规则和同级条件都读取转换后的标量列表。验证 `treatAsMissing` 仍按转换前的原始列表匹配。对 DTO 列表，即使外层规则跳过，元素缺少必填字段也须报告如 `users[0].id` 的路径。
- 对字符串形参、DTO 字段和字符串列表元素分别传入 `true` 和 `false`，未命中原始输入处理时均拒绝交付。第 6.6 节的 `AmountRequest` 收到 `{"amount":true}` 时失败。`tags` 声明为字符串列表时，`["ok", false]` 定位到 `tags[1]`。
- 向浮点字段和列表元素传入 JSON 数字 `1e999`，即使 `Min(0)` 通过或本组跳过也不得交付，错误路径须定位到字段或元素。
- 同组重复 `Min`、`WhenIn` 或 `WhenFieldIn`，同组同时声明 `Optional` 与 `RequiredIf`，以及分支两组均为空时，扫描失败。只写 `else` 合法。未命中的分支若引用不存在的字段，扫描仍失败。
- 逐行验证第 6.5 节的规则组和频率限制示例。交换两条跳过规则的顺序，跳过结果不变。验证两种分支可同组，各分支可分别声明同名规则，分支内跳过不影响后续外层规则或结构绑定。
- 第 6.5、6.6 节各表的正反例作为内置规则的验收输入。区分跳过、选择分支、普通规则失败和最终交付失败。
- 分别运行第 6.5 节的 `RequiredWith`、`RequiredWithout` 组合表，检查必填未触发时空串仍会进入长度校验，`null` 则跳过长度校验。
- `IsBool()` 与 `bool` 转换独立实现，共用第 5.4 节的正反输入。用不带 `itemType` 的列表单独验证 `IsBool()`，确认 `["FALSE", 1, true]` 校验后各元素的值和类型均保留。
- `WhenFieldIn` 自引用、标量列表元素跨字段引用均在扫描时拒绝。DTO 列表元素仍可引用本元素的同级属性。核对 `CredentialRequest` 的文档与实际请求，只有 `mode=1` 时要求提交凭据。
- 按第 6.6 节验证 `Equal`、`Different` 对布尔值和 `null` 的严格比较，`Decimal` 的小数位上限，日期的有效性与格式，以及时间戳的整数秒要求。
- 逐项验证第 6.6 节容器表，核对 `Func` 收到的数组及长度。JSON `{}` 和 `[]` 都能命中解析值条件 `WhenIn` 的 `[[]]`，仅 `[]` 命中原始配置 `treatAsMissing: [[]]`。结构规则与嵌套 DTO、列表的形态判断须一致。另测 `treatAsMissing: [['a']]` 将 JSON `["a"]` 替换为默认值 `['id' => 1]` 后，`IsObject()` 通过，`IsList()` 失败。
- 对照第 6.5 节分别提交缺键、显式 `null`、整数 `0` 和字符串 `'0'`，验证默认值能参与分支选择，但不能代替实际提交。
- 覆盖第 4.3 节更新示例和第 6.1 节严格匹配，确认空串转成的 `null` 不会再次被忽略。重复导出、并发请求及同类 DTO 实例之间互不污染。按第 4.4 节逐行验证父子提交集合，确认仅修改语言时不会导出通知默认值作为更新字段。
- 验证多层继承、遗漏注解、显式 `order: 0`、同序冲突、大小写不同的重复豁免、无效豁免以及第 7.3 节各 action 的执行列表和文档。前置方法失败时，后续字段即使非法也不能抢先报错。
- 验证未注册接口、各阶段中断、异常、正常返回与转发路径。已注册请求的 `afterAction` 必须恰好执行一次。

### 9.5 暂缓项

本轮暂缓以下能力。

- 额外的 DTO 标记注解、形参来源注解及空标记接口。
- 依据实际请求头猜测来源、解析 PHPDoc 泛型、自动构造日期和枚举。
- 顶层数组专用注解、公共鉴权 DTO 注解、自动响应 DTO。
- 4.x 参数模式兼容开关和 DTO 对象池。

## 10. RFC 分工与后续工作

| 编号 | 主题 | 范围与待细化内容 |
| --- | --- | --- |
| RFC-0001 | 控制器、请求参数与前置处理 | 本稿汇总双模式、DTO、字段语义、公共检查和导出契约 |
| RFC-0002 | 来源、输入与校验 | 第 3、5、6 节已明确来源继承、按需解析、原始输入匹配、验证器清单与规则组执行顺序。继续细化根请求体状态、容器识别、类型边界与错误映射，核实表单和上传时原始字节的可用性 |
| RFC-0003 | 前置方法与控制器生命周期 | 第 7 节已明确继承、排序、豁免、中断、属性共享与转发边界。继续细化 HTTP 父类衔接、异常传播及未注册路径清理 |
| RFC-0004 | 响应 DTO 与文档生成 | 响应声明、自动响应可行性、必填与条件约束展示、在线调试 |
| RFC-0005 | 内部架构、缓存与场景验证 | 字段定义复用、`SplBean` 绑定、提交集合隔离及第 9 节验收用例 |

每个验证器独立实现判断逻辑，规则组负责调度。实现时复用 `DtoReflection::isDataValue()` 检查默认值中的对象和引用，另检查浮点数是否有限。按第 6.1 节计算 `hasSet = !fieldMissing && parsedValue !== null`，避免同时维护两个可变标记。提交集合只记录本层属性名，不从补齐默认值后的构造数据反推，也不缓存请求值。

## 11. 核心决策与待讨论项

下表保留影响接口设计的选择，具体运行行为与验收条件见对应章节。

| 主题 | Revision 14 决策 | 章节 |
| --- | --- | --- |
| 控制器入口 | 按最终生效方法的 `#[Api]` 注册，允许无参数、形参或单一 DTO，禁止混用 | 2 |
| 请求来源 | `Api::paramFrom` 设置默认来源，字段 `from` 完整覆盖。同层按来源和外部键查重。每个请求最多一种结构化请求体解析方式，`RAW_POST` 可独立读原文 | 3 |
| 请求 DTO | 继承 `AbstractDto`，沿用 `SplBean` 构造器。构造完成后，`hasProvided()` 和 `FILTER_PROVIDED` 共用本层提交集合 | 4 |
| 请求结构 | 按类型推断嵌套 DTO，`ListParam::itemType` 限四种标量，字符串拒绝布尔值。暂缓顶层 JSON 列表 | 5 |
| 客户端输入 | 文档按来源和外部路径展示，内部注入值不要求客户端提交，同一份报文只填写一次 | 3.4、6.4 |
| 条件校验 | `WhenIn` 看当前值，`WhenFieldIn` 看同级值。同组规则名唯一，先按 OR 判断跳过，再依次校验普通规则 | 6 |
| 验证器 | 66 条内置规则。`IsBool` 与 `bool` 接受范围一致。普通规则使用解析值，结构检查保留有效值的容器形态 | 5.4、6.5、6.6 |
| 公共检查 | `#[OnRequest]` 显式覆写，接口豁免按方法名忽略大小写并去重。先逐个绑定并执行注解前置方法，再执行原生 `onRequest`，全部放行后才绑定 action | 7.1～7.4 |
| 中断与共享 | 前置检查返回 `false` 中断后续业务，异常进入 `onException`。每次已注册分发执行一次 `afterAction`，正常完成后才转发。共享数据由业务显式写入控制器实例属性 | 7.4、7.5、9.3 |

### 11.1 待讨论的三项选择

以下三项尚未定案。正文示例和验收结果暂按“当前约定”执行，备选方案仅供后续讨论。

| 议题 | 当前约定 | 备选方案与影响 |
| --- | --- | --- |
| `strict` 是否默认开启 | 支持 `strict` 的验证器默认 `false`，可以逐条覆盖 | 倾向改为 `true`。5.x 先按声明类型转换，`int` 字段收到 `"0"` 后仍可匹配整数 `0`，同时避免 `null`、`false` 意外匹配 `0`。保留字符串的字段会受到影响 |
| `SkipIfEmpty` 是否只看解析值 | 当前字段未设置，或解析值为 `null`、`''`、`[]` 时跳过 | 倾向只检查这三个空值。缺键补入的非空默认值将参与业务校验 |
| 非可空嵌套 DTO 能否在最外层声明跳过规则 | 按第 5.1 节，框架构造的非可空嵌套 DTO 在最外层声明跳过规则时扫描失败 | 若放开，只允许跳过当前字段的业务规则。缺键仍按空对象绑定并校验子字段，显式 `null` 仍不能交付 |

讨论时可用以下输入区分方案。

- **集合匹配**　`?int $status = null` 仅声明 `InArray([0, 1])`，显式提交 `null` 在宽松模式下通过，严格模式下失败。相同的比较差异也会改变 `SkipIfIn([0])` 的跳过结果及 `WhenIn`、`WhenFieldIn` 的分支选择。第 6.1 节原始输入匹配始终严格，不受此项影响。
- **非空默认值**　`int $amount = 5` 声明 `[new SkipIfEmpty(), new Min(10)]`。缺键时按当前约定跳过并交付 `5`，按备选方案会在 `Min(10)` 失败。显式提交 `5` 时两种方案均失败。
- **嵌套对象**　`#[Param(validate: [new Optional()])] public SettingsDto $settings;` 按当前约定扫描失败。若放开，缺键时即使 `Optional` 命中，也必须完成 `SettingsDto` 的子字段校验。两种方案均不改变可空对象、列表和分支内跳过规则的行为。
