# 控制器与鉴权

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

从一个方法能否对外调用开始，依次检查签名、鉴权继承、接口豁免和中断行为。示例中的前置方法与 action 独立声明参数。

[接口准入与重写](#api) · [普通形参与根 DTO](#signature) · [形参顺序与默认值](#defaults) · [公开注解与枚举](#attributes) · [声明前置方法](#hooks) · [继承与排序](#inheritance) · [接口豁免](#exemptions) · [分发与中断](#dispatch) · [属性注入与共享](#sharing) · [验收 · 鉴权与回调](#cases) · [验收 · HTTP 分发](#integration)

<a id="api"></a>
## 接口准入与重写

仅注册最终生效且标注 `#[Api]` 的公开、非静态业务方法。`#[Api]` 和 `#[OnRequest]` 共用保留方法检查。以 `__` 开头的方法，以及 HTTP `Controller`、`AnnotationController` 声明的方法（含生命周期钩子和辅助方法）均禁止标注这两种注解。保留名按 PHP 方法名忽略大小写，子类重写或改变可见性也不能解除限制。对最终生效方法上不合规的 `#[Api]`，扫描时抛出 `Annotation`。前置方法的逐层检查见[前置方法继承](#inheritance)。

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

未注册的方法直接进入 `actionNotFound($action)`，默认设置 404。跳过两级 `PreCall`、属性注入、参数绑定及两级前置检查，仍由 HTTP 执行一次 `afterAction`。不提供 `allowUnannotatedAction` 开关。未命中控制器时没有控制器钩子，见[执行顺序](#dispatch)。

**接口查找。** 扫描时复用 HTTP 的 `ReflectionCache::getClassReflection($class)`，按具体控制器建立一份以方法声明原名为键的接口表，供分发、绑定和文档共用。外部 action 名区分大小写，`null` 或未命中均按未注册处理。HTTP 默认 `ActionCache` 会排除带必填参数的方法，不能用它预筛选注解接口。只缓存已扫描的定义，不缓存请求路径或未命中的方法名。

### action 的继承与重写

以具体控制器上最终生效的 PHP 方法为准。只读取该方法的 `#[Api]` 和形参声明，父子声明不合并。[响应文档](document.md#description)的响应与示例也只读取最终生效的方法。

| 父类方法 | 子类行为 | 子类接口 |
| --- | --- | --- |
| 已声明 `#[Api]` | 直接继承 | 注册，沿用父类的方法和注解 |
| 已声明 `#[Api]` | 重写并声明 `#[Api]` | 注册，使用子类的完整声明 |
| 已声明 `#[Api]` | 重写但未声明 `#[Api]` | 不注册，访问时进入 `actionNotFound` |
| 普通方法 | 重写并声明 `#[Api]` | 签名符合[方法签名](#signature)时注册 |

重写仍须满足 PHP 签名兼容性及 `final` 限制。直接继承 action 时保留原 `ignoreOnRequest`。重写并重新声明 `#[Api]` 时使用子类的完整配置，省略豁免列表即为空。两种情况都按具体控制器的前置方法表应用豁免并检查有效来源。运行时与文档使用同一份结果。[前置方法继承](#inheritance)对 `#[OnRequest]` 有单独的重写约束，遗漏前置注解时扫描失败。

<a id="signature"></a>
## 普通形参与根 DTO

`#[Api]` 和 `#[OnRequest]` 共用以下签名规则。每个方法独立判定。无参直接调用。有参时，所有形参均标注 `#[Param]` 就按形参模式绑定。DTO 模式仅接受一个未标注 `#[Param]` 的根 DTO。

| 形式 | 声明示例 | 交付 |
| --- | --- | --- |
| 无参数 | `version()` | 空参数列表 |
| 形参模式 | `detail(#[Param] int $id)` | 按声明顺序传递每个字段的最终值 |
| DTO 模式 | `create(CreateUserRequest $request)` | 一个已完成校验和初始化的根 DTO |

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

- **形参模式**要求每个形参显式声明一个 `#[Param]`。支持 `string`、`int`、`float`、`bool`、`array`、具体 `BackedEnum`、具体请求 DTO 及其可空形式。单个 DTO 读取一个嵌套对象，可与其他字段或同类型的 DTO 并列。数组附加 `#[ListItems]` 可限制列表结构、转换或校验元素，也可逐项构造 DTO。默认值遵循[形参顺序与默认值](#defaults)。
- **直接交付的对象**可与上述形参按任意顺序组合。显式使用 `from: ParamFrom::FILE` 接收单个 `UploadFile`，使用 `DI` 或 `CONTEXT` 接收符合类或接口声明的实例，均可声明为可空。按来源读取、检查类型并执行显式规则，框架不递归构造这些对象。
- **DTO 模式**要求唯一形参为具体、非可空的 `AbstractDto` 子类，不标注 `#[Param]`、`#[ListItems]` 或 XML 字段标记，不提供默认值。形参名不影响读取，根字段由 DTO 属性声明。根 DTO 不能与任何其他形参混用，`ROUTE`、`FILE`、`DI` 和 `CONTEXT` 也不例外。需要同时读取这些来源时可将它们声明为根 DTO 属性，见[订单更新 DTO](examples.md#dto)的订单更新。
- 两种模式均禁止引用传递、可变参数、联合类型和交叉类型。`?T` 按可空的单一类型处理。

**同一个 DTO 的两种用法。** 以下为同一 POST JSON 接口的两种独立签名，`SettingsDto` 见[嵌套对象](binding.md#objects)。

| 方法签名 | 关闭通知的请求正文 | 字段路径 |
| --- | --- | --- |
| `save(SettingsDto $settings)` | `{"notification":false}` | `notification` |
| `save(#[Param] SettingsDto $settings)` | `{"settings":{"notification":false}}` | `settings.notification` |

增删 `#[Param]` 会改变请求结构。两种签名都合法，扫描器无法判断开发者是否漏写。运行时只按签名取值，不在根和子对象之间回退。形参模式可用 `key` 修改外层键名，子字段仍按各自声明读取。

| 拒绝的声明 | 原因 |
| --- | --- |
| `detail(int $id)`、`update(array $data)`、`search(#[Param] $q)` | 缺少字段注解或明确的类型 |
| `import(#[ListItems] array $rows)`、`save(#[Param] SettingsDto $settings, int $id)` | 前者缺少 `#[Param]`，后者只标注了部分形参 |
| `create(CreateUserRequest $dto, #[Param] int $id)`、`create(CreateUserRequest $dto, #[Param(from: ParamFrom::FILE)] UploadFile $file)` | 混合两种模式 |
| `create(CreateUserRequest $dto, OtherRequest $other)` | 多个根 DTO |
| `create(?CreateUserRequest $dto)`、`create(?CreateUserRequest $dto = null)` | 根 DTO 必须非可空且无默认值 |
| `create(AbstractRequest $dto)`、`create(RequestInterface $dto)`、`create(PlainRequest $dto)` | 抽象类、接口或未继承 `AbstractDto` 的普通类 |

不合法的声明在扫描阶段抛出 `Annotation`，指出控制器、方法、形参和原因。禁止在某种模式解析失败后尝试另一种模式。

<a id="defaults"></a>
## 形参顺序与默认值

扫描时将每个 action 和每个生效的前置方法分别整理为一份 `MethodDefinition`。`FieldScanner::fromParameter()` 和 `FieldScanner::fromProperty()` 分别读取普通形参和 DTO 属性，共用单字段检查逻辑，记录 PHP 字段名、字段顺序（形参按签名，DTO 按[DTO 继承](dto.md#inheritance)的反射结果）、是否有默认值及默认值本身。两种方法共用来源解析逻辑，解析结果只属于当前方法。同一份方法或字段定义会复用其中的规则和回调对象，每次绑定单独准备字段值。扫描与复用见[声明检查](scanning.md#discovery)，运行时只按[字段绑定](binding.md#order)处理当前方法的字段。

**形参顺序。** `#[Api]` 和 `#[OnRequest]` 都应将无默认值的形参放在前面，带默认值的放在后面。这里按 PHP 签名区分，与业务上的 `Required` 无关。以 `ReflectionParameter::isDefaultValueAvailable()` 为准，只有返回 `true` 时才读取 `getDefaultValue()`。例如 `search(#[Param] string $account, #[Param] int $page = 1)` 可以省略页码。若把 `$page = 1` 放在必需的 `$account` 之前，PHP 会将它视为必需参数，框架不解析源码恢复默认值。

**默认值隔离。** 属性先用 `ReflectionProperty::hasDefaultValue()` 判断，仅在返回 `true` 时读取 `getDefaultValue()`。未声明默认值和显式声明 `= null` 保留各自的存在标记。形参和映射属性接受 `null`、标量及递归满足此条件的数组，浮点值须有限。仅在声明为具体 `BackedEnum` 的字段或列表元素位置，另允许目标枚举的成员作为默认值。成员不可变，缓存后无需克隆。扫描发现非法默认值时抛出 `Annotation`，指出方法或 DTO 及字段。缓存的默认值不得包含跨请求共享的可变对象或 PHP 引用。例如 `#[Param] array $options = [new stdClass()]` 含可变对象，扫描失败。合法数组沿用 PHP 的写时复制，无需额外扫描引用或逐次深拷贝。

**扫描时准备默认值。** 扫描器按声明类型检查默认值。列表还须满足[列表与普通数组](binding.md#lists)的结构与元素类型要求。复用[类型转换](binding.md#conversion)的转换逻辑，将转换后的值存入 `FieldDefinition::$defaultValue`，并保留 `hasDefault`。失败时抛 `Annotation`，指出字段，元素错误还要标明下标。只处理静态类型和结构，不读取来源、不构造子 DTO、不执行预处理器或校验规则。

例如 `int $amount = 0` 声明 `Min(1)`，默认值类型合法，扫描通过。HTTP 绑定缺键或调用 `SomeDto::validate([])` 时仍执行 `Min(1)` 并失败。直接构造 DTO 时得到 `0` 且该字段未提交。

形参模式为每个位置提供一个值，包括补入的默认值或 `null`。例如[方法签名](#signature)的 `search` 只传 `q=book`，调用参数为 `[1, 20, 'book']`。DTO 模式按 PHP 属性名组装数据并构造单个对象。没有参数时直接使用 `[]`。三个结果均可按位置展开调用，不按字段名猜测参数位置，也不向 action 追加前置参数。

形参模式在校验时仍区分缺键和显式 `null`，业务方法只接收最终值，没有方法级提交集合。`#[Param] ?SettingsDto $settings = null` 无额外规则时，两种输入都交付 `null`。若交付了 DTO，该实例仍记录自己的子字段。需要区分外层 `settings` 是否提交时，用根 DTO 的 `hasProvided('settings')`，见[嵌套对象局部更新](dto.md#partial)。

<a id="attributes"></a>
## 公开注解与枚举

下列短名以 `EasySwoole\HttpAnnotation` 为根，示例省略命名空间和导入。控制器与方法注解位于 `Attributes`，属性注入位于 `Attributes\Property`，枚举位于 `Enum`。`Param`、`ListItems`、`ParamDoc` 见[字段声明](binding.md#attributes)，XML 映射见[XML 字段映射](sources.md#xml)，`OnRequest` 见[前置方法示例](#hooks)。[响应文档](document.md#description)的 `ApiResponse` 和 `ApiExample` 允许在同一方法重复声明，其余注解在同一位置各限一次。

[Api](../../src/Attributes/Api.php) · [OnRequest](../../src/Attributes/OnRequest.php) · [PreCall](../../src/Attributes/PreCall.php) · [HttpMethod](../../src/Enum/HttpMethod.php) · [ParamFrom](../../src/Enum/ParamFrom.php) · [ParamType](../../src/Enum/ParamType.php)

`Api` 的 `allowMethod` 默认是 GET。`HttpMethod` 按枚举名匹配，`ParamFrom` 的使用范围见[方法默认来源](sources.md#defaults)。`ParamType` 用于声明列表元素的转换类型，`ResponseType` 用于描述输出结构。两者的布尔成员均为 `BOOL`。`PreCall` 缓存可调用对象，分发时按[执行顺序](#dispatch)传参。绑定到实例的回调会保留该实例，见[声明检查](scanning.md#discovery)。框架配置注解声明为 `readonly`，继承 `Param`、`OnRequest` 的子类也须遵循 PHP 的只读类约束。回调、处理器及验证器对象的内部状态仍由开发者管理。

<a id="hooks"></a>
## 声明前置方法

### 一个登录检查

管理后台通常只需一个 `checkLogin`。以下示例把缺少 Cookie、长度不符和会话失效都处理为 401。`findActiveAdmin` 由业务实现，仅在会话有效且管理员可用时返回该管理员。`ProfileController` 只继承一个检查，单独使用时可省略 `order`。这里写出 `10`，便于[接口豁免](#exemptions)的其他子类继续增加检查。

<details>
<summary>查看代码 · 会话检查与个人资料</summary>

```php
abstract class SessionBase extends AnnotationController
{
    protected ?AdminUser $who = null;

    #[OnRequest(order: 10)]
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

</details>

若希望缺键或格式不符走统一参数异常，可像下文 `AdminBase` 那样使用 `string $session` 和 `Length(32)`。此时参数校验失败会进入 `onException`，不会调用 `checkLogin`。格式正确但会话失效时才由方法写入 401。两种方式都无需额外的验证失败回调。

### 只用普通形参的后台表单接口

下面保留后台表单常用的会话读取顺序。基类用一个 `#[Param]` 接收会话，子类分别声明登录、个人信息、订单详情和分页查询。四个接口都使用 POST，只有登录豁免 `checkLogin`。`findAdminBySession`、登录和订单查询由业务实现。

<details>
<summary>查看代码 · 后台表单如何复用登录检查</summary>

```php
abstract class FormAdminBase extends AnnotationController
{
    protected ?AdminUser $who = null;

    #[OnRequest]
    protected function checkLogin(
        #[Param(
            from: [ParamFrom::COOKIE, ParamFrom::POST, ParamFrom::GET],
            key: 'admin_session',
            validate: [new Required(), new Length(32)],
        )]
        #[ParamDoc('后台登录会话')]
        string $session,
    ): bool {
        $admin = $this->findAdminBySession($session);
        if ($admin === null) {
            $this->writeJson(401, null, '登录已失效');
            return false;
        }
        if ($admin->isForbid == 1) {
            $this->writeJson(403, null, '已被禁止登录');
            return false;
        }
        $this->who = $admin;
        return true;
    }
}

#[ApiGroup('后台订单')]
class FormOrders extends FormAdminBase
{
    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::POST,
        ignoreOnRequest: ['checkLogin'],
    )]
    public function login(
        #[Param(validate: [new NotEmpty()])] string $account,
        #[Param(validate: [new NotEmpty()])] string $password,
    ): void {
        $this->loginWithPassword($account, $password);
    }

    #[Api(allowMethod: HttpMethod::POST)]
    public function profile(): void
    {
        $this->writeJson(200, ['adminId' => $this->who->adminId]);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function info(
        #[Param(validate: [new NotEmpty()])] string $orderNum,
    ): void {
        $this->showOrder($this->who, $orderNum);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: [ParamFrom::GET, ParamFrom::POST])]
    public function list(
        #[Param(validate: [new Min(1)])] int $page = 1,
        #[Param(key: 'q', validate: [new Optional(), new MinLength(2)])]
        ?string $keyword = null,
    ): void {
        $this->listOrders($this->who, $page, $keyword);
    }
}
```

</details>

例如访问 `list?q=book`，表单只提交有效的 `admin_session`。框架先用 `[$session]` 调用 `checkLogin`，放行后调用原生 `onRequest('list')`，再用 `[1, 'book']` 调用 `list`。三个方法不拼接参数。`profile` 自身没有形参，仍须鉴权。若还要支持 GET 或 JSON 接口，可把公共会话来源改为请求头或 Cookie，见[鉴权验收](#cases)。

### 多个普通形参共用一份 JSON 报文

代理接口从同一份 JSON 中读取公共鉴权字段和订单查询条件。`checkSign` 的三个形参共用 `#[OnRequest(paramFrom: ParamFrom::JSON)]`，子类的 `orderList` 只声明自己的两个字段。两个方法独立校验，共用本次分发的 JSON 解析结果。

<details>
<summary>查看代码 · 鉴权与下单如何共用一份 JSON</summary>

```php
abstract class AgentApiBase extends AnnotationController
{
    protected ?AgentUser $who = null;

    #[OnRequest(paramFrom: ParamFrom::JSON)]
    protected function checkSign(
        #[Param(validate: [new NotEmpty()])]
        string $agentAccount,
        #[Param(validate: [new NotEmpty()])]
        string $sign,
        #[Param(validate: [new TimestampBefore('now +30 seconds')])]
        int $timestamp,
    ): bool {
        $body = (string) $this->request()->getBody();
        $agent = $this->authenticateAgent($agentAccount, $sign, $timestamp, $body);
        if ($agent === null) {
            $this->writeJson(401, null, '认证失败');
            return false;
        }
        if ($agent->isForbid == 1) {
            $this->writeJson(403, null, '账户已被禁用');
            return false;
        }

        $this->who = $agent;
        return true;
    }
}

#[ApiGroup('代理订单')]
class AgentOrder extends AgentApiBase
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function orderList(
        #[Param(validate: [new Min(1)])] int $page = 1,
        #[Param(validate: [new Optional(), new InArray([1000, 2000, 3000], strict: true)])]
        ?int $orderStatus = null,
    ): void {
        $this->listOrders($this->who, $page, $orderStatus);
    }

    #[Api(allowMethod: HttpMethod::POST)]
    public function profile(): void
    {
        $this->writeJson(200, ['agentId' => $this->who->agentId]);
    }
}
```

</details>

`authenticateAgent` 由业务实现，负责查询账号、按协议确定签名覆盖范围并验签，失败返回 `null`。传入完整原文可保留未映射字段。示例中的时间规则只限制上界，见[规则对照表](validation.md#rules)。`listOrders` 由业务按已认证的代理查询订单。

以下输入假设验证时刻为 `1700000000`，测试替身接受示例签名。

```json
{"agentAccount":"A1","sign":"demo","timestamp":"1700000000","orderStatus":"2000","extra":"keep"}
```

`checkSign` 收到 `['A1', 'demo', 1700000000]`，验签原文仍含 `extra`。放行后先执行原生 `onRequest('orderList')`，再用 `[1, 2000]` 调用 `orderList`。`profile` 没有业务参数，仍执行同一鉴权。

本例的签名字段位于 JSON 内，绑定 `checkSign` 时就要解析正文。[多来源示例](sources.md#mixed)的回调从请求头取签名，可在解析 JSON 之前拒绝请求。若协议按完整字段集合验签，由业务依照协议处理原文。HTTP 的 `$this->json()` 会独立解码，且不使用[JSON 容器形态](binding.md#json)的 `JSON_BIGINT_AS_STRING`。例如在 64 位 PHP 上，数字 `9223372036854775809` 经注解解码保留为字符串，原生方法会得到浮点数。

### 鉴权信息放在单个 JSON 字段中

当协议约定 `{"auth":{"token":"demo"},"orderId":7}` 时，可以把鉴权字段组合成一个 DTO。以下是独立的 POST JSON 接口示例。`acceptToken` 由业务实现，拒绝时负责写入响应并返回 `false`。

```php
class AuthDto extends AbstractDto
{
    #[Param(validate: [new NotEmpty()])]
    public string $token;
}

class OrderLookup extends AnnotationController
{
    #[OnRequest]
    protected function checkLogin(
        #[Param(from: ParamFrom::JSON, validate: [new Required()])]
        AuthDto $auth,
    ): bool {
        return $this->acceptToken($auth->token);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function detail(#[Param] int $orderId): void
    {
        // 鉴权放行后，$orderId 为 7。
    }
}
```

`checkLogin` 从 `auth` 读取一个对象，`token` 只从该对象取值。改成 `checkLogin(AuthDto $auth)` 时，`AuthDto` 是根 DTO。写 `#[OnRequest(paramFrom: ParamFrom::JSON)]` 时直接读顶层 `token`。只写 `#[OnRequest]` 时，`token` 自身也未声明来源，扫描失败。

### 多个前置方法与三种签名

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
readonly class OnRequest
{
    public function __construct(
        public ?int $order = null,
        public ParamFrom|array|null $paramFrom = null,
    ) {}
}
```

前置方法必须为 `protected`、非静态，显式返回 `bool`。每个方法只注册一次，遵循[接口准入与重写](#api)的保留方法限制，不能同时标注 `#[Api]` 或 `#[PreCall]`。按照[方法签名](#signature)检查签名，按[来源优先级](sources.md#priority)独立解析来源。`order` 保留为第一个参数，`#[OnRequest(10)]` 仍指定顺序。不合规的声明在扫描阶段抛出 `Annotation`。

同一个控制器可以同时使用三种前置方法。每个方法的签名独立。形参模式下，一个嵌套 DTO 和一个 DTO 列表各占一个参数位置。

| 声明方式 | 示例 | 方法收到的数据 |
| --- | --- | --- |
| 单一非可空根 DTO | `checkTenant(TenantRequest $request)` | 已完成校验和初始化的 `TenantRequest` |
| 所有形参均标注 `#[Param]` | `FormAdminBase::checkLogin`、`OrderLookup::checkLogin` | 分别收到会话字符串、`AuthDto` 实例 |
| 无参数 | `checkPermission()` | 空参数列表，可读取当前控制器的属性 |

<details>
<summary>查看代码 · 租户、登录和权限三步鉴权</summary>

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
        if (!$this->canAccess($this->who, static::class, $this->getActionName())) {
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

</details>

上例的租户选择、管理员查询、权限判断、放行策略和日志记录由业务实现。`findActiveAdmin` 只返回指定租户下通过会话检查的有效管理员，失败时返回 `null`。`canAccess` 同时接收具体控制器类名和 action 名，可区分订单和商户各自的 `info`。`allowAction` 接受可空的管理员，拒绝时由业务决定响应。依赖 action 字段和目标记录的检查见[字段权限验收](dto.md#permissions)。

<a id="inheritance"></a>
## 继承与排序

扫描时从业务基类向最终控制器逐层检查每一层自己声明的方法。方法名按 PHP 的大小写不敏感规则识别。同名替换，不同名追加。

| 子类行为 | 生效实现 | 生效顺序 |
| --- | --- | --- |
| 不重写 | 继承父类实现 | 保持原顺序 |
| 新增 `#[OnRequest]` | 新方法 | 未指定时保留 `null`，不自动分配顺序 |
| 重写并声明 `#[OnRequest]` | 子类实现 | `order` 为 `null` 时继承最近一次生效的顺序 |
| 重写并指定 `order` | 子类实现 | 使用新值，显式 `0` 同样有效 |
| 重写但遗漏 `#[OnRequest]` | 扫描失败 | 即使更下层重新标注也不能掩盖中间层错误 |

重写遵循 PHP 签名兼容规则。直接继承方法时保留原 `paramFrom`。重写时只有 `order` 可沿用，省略 `paramFrom` 表示子类方法没有默认来源。形参模式必须完整重写字段注解，`Param`、`ListItems` 和 `ParamDoc` 均只读最终声明。框架只调用最终生效的方法。是否调用 `parent::方法名(...)` 由子类决定。`final` 禁止重写，仍允许接口显式豁免。

**先确定控制器顺序，再按接口豁免。** 以具体控制器完成同名覆盖后的方法表为准，包含父类和子类的全部生效前置方法。

- 没有前置方法时使用空列表。只有一个时可省略 `order`，无需建立顺序索引或排序。
- 有两个及以上时，每个方法都必须有明确且唯一的整数顺序。重写时继承到的整数也有效。`null` 表示尚未确定顺序，`0` 和负数均是有效顺序。
- 多个方法中有顺序未指定或重复时，扫描抛出 `Annotation`，指出具体控制器、未指定顺序的方法或冲突的顺序和方法名。即使各接口豁免后都只剩一个方法，扫描仍失败。
- 多个方法通过检查后按整数升序排列一次，保留完整整数精度。父子关系只决定继承和覆盖，不作为排序条件。禁止依赖方法声明位置或反射返回顺序。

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
        string $token,
    ): bool {
        return parent::checkLogin($token);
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

子类的 `checkLogin` 沿用父类的 `20`，将形参改名为 `$token`，外部键改为 `x-admin-session`。框架按位置传入字符串，不使用父类的 `session` 作命名参数。新增的 `checkMerchant` 用 `25` 插入两个继承方法之间。

上例的前置顺序为 `10 checkTenant → 20 checkLogin → 25 checkMerchant → 30 checkPermission`。登录字段只从请求头读取一次，父类接收子类显式传入的值，不重复绑定。若租户检查返回 `false`，连登录字段都不会读取。

<a id="exemptions"></a>
## 接口豁免

`Api` 增加 `public array $ignoreOnRequest = []`，扫描时按[前置方法继承](#inheritance)的大小写不敏感规则逐项匹配生效方法名。指向同一方法的项自动去重，只豁免一次。指定未知方法、普通方法、原生 `onRequest` 或通配符时扫描失败。不支持用布尔值关闭全部检查。豁免不连带跳过其他方法。

<details>
<summary>查看代码 · 登录接口如何只豁免指定检查</summary>

```php
#[ApiGroup('管理员鉴权')]
class Auth extends AdminBase
{
    protected const SKIP_ACCOUNT_CHECKS = ['checkLogin', 'checkPermission'];

    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::POST,
        ignoreOnRequest: self::SKIP_ACCOUNT_CHECKS,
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
        $this->writeJson(200, ['id' => $request->id]);
    }
}
```

</details>

| Action | 依次执行的前置方法 | 文档中的公共字段 |
| --- | --- | --- |
| `Auth::login` | `checkTenant` | `x-tenant-id` |
| `Auth::info` | `checkTenant → checkLogin` | `x-tenant-id`、`admin_session` |
| `Auth::update` | `checkTenant → checkLogin → checkPermission` | `x-tenant-id`、`admin_session` |
| `OrderController::list` | `checkTenant → checkLogin → checkMerchant → checkPermission` | `x-tenant-id`、`x-admin-session` |

例如 `Auth::info` 的豁免列表改为 `['checkPermission', 'CheckPermission', 'CHECKPERMISSION']`，最终执行顺序和文档与上表相同。运行时直接使用扫描结果，无需再次匹配名称。

被豁免的方法不读取来源、不校验、不创建 DTO、不执行，也不贡献请求文档、在线调试字段或请求体来源约束。原生 `onRequest` 仍在前面各阶段放行后执行。扫描时缓存每个具体控制器、每个 action 的最终方法列表和字段定义。不同方法的同名参数独立绑定，不覆盖或互相传递。请求数据、DTO 实例和提交集合均不进入该缓存。

豁免时由业务保证剩余方法的依赖成立。上例 `login` 同时豁免登录与权限检查，因为 `checkPermission` 依赖 `checkLogin` 写入的管理员。`info` 只豁免权限检查，仍可读取已认证的管理员。框架不根据属性访问推断或补执行前置方法。

### 继承后的豁免范围

豁免按方法名作用于具体控制器的最终实现。子类重写 `checkLogin` 后，继承来的 `login` 仍豁免它。子类新增的其他检查默认执行。被豁免的方法仍须满足声明和排序约束，只在生成各 action 的执行列表时被移除。保留方法的相对顺序不变。

多个接口可复用上例的 `self::SKIP_ACCOUNT_CHECKS`。`self::` 指向声明该 action 的类。子类仅重定义同名常量不会改变继承来的注解。需要调整某个接口时，重写该 action 并按[接口准入与重写](#api)完整声明 `#[Api]`。

例如新增 `checkMerchant` 依赖管理员身份，宜将它声明在商户控制器或商户专用基类中。若加到 `AdminBase`，`Auth::login` 也会执行这项检查，即使它已经豁免 `checkLogin` 和 `checkPermission`。不要依赖框架自动跳过关联方法。

### 只在特定控制器检查超级管理员权限

沿用[前置方法示例](#hooks)的 `SessionBase`。只有 `Administrator` 新增 `checkSuper`，其他继承同一基类的控制器不受影响。`listAdmins()` 由业务实现。

```php
class Administrator extends SessionBase
{
    #[OnRequest(order: 20)]
    protected function checkSuper(): bool
    {
        if ($this->who->isSuper !== 1) {
            $this->writeJson(403, null, '仅超级管理员可操作');
            return false;
        }
        return true;
    }

    #[Api]
    public function list(): void
    {
        $this->writeJson(200, $this->listAdmins());
    }

    #[Api(ignoreOnRequest: ['checkSuper'])]
    public function me(): void
    {
        $this->writeJson(200, ['adminId' => $this->who->adminId]);
    }
}
```

### 同时支持游客和登录用户

仅当同一接口需要根据登录状态返回不同内容时，才需要把“解析身份”和“要求登录”拆开。本例缺少 Cookie 时允许游客浏览，携带无效会话时返回 401。完全公开的接口连会话也不读取。

<details>
<summary>查看代码 · 商品目录如何同时支持游客和登录用户</summary>

```php
#[ApiGroup('商品目录')]
class Catalog extends AnnotationController
{
    protected ?User $who = null;

    #[OnRequest(order: 10)]
    protected function resolveUser(
        #[Param(from: ParamFrom::COOKIE, key: 'user_session')]
        ?string $session = null,
    ): bool {
        if ($session === null) {
            return true;
        }

        $this->who = $this->findActiveUser($session);
        if ($this->who === null) {
            $this->writeJson(401, null, '会话无效');
            return false;
        }
        return true;
    }

    #[OnRequest(order: 20)]
    protected function requireLogin(): bool
    {
        if ($this->who === null) {
            $this->writeJson(401, null, '请先登录');
            return false;
        }
        return true;
    }

    #[Api(ignoreOnRequest: ['requireLogin'])]
    public function detail(#[Param] int $id): void
    {
        $this->writeJson(200, $this->productDetail($id, $this->who));
    }

    #[Api]
    public function favorites(): void
    {
        $this->writeJson(200, $this->favoriteProducts($this->who));
    }

    #[Api(ignoreOnRequest: ['resolveUser', 'requireLogin'])]
    public function publicConfig(): void
    {
        $this->writeJson(200, ['currency' => 'CNY']);
    }
}
```

</details>

`findActiveUser`、`productDetail` 和 `favoriteProducts` 由业务实现。`?string $session = null` 允许缺键时传入 `null`，`resolveUser` 仍被调用。`ignoreOnRequest` 才会移除整个前置方法。[鉴权验收](#cases)列出三种接口的调用和文档结果。

<a id="dispatch"></a>
## 分发与中断

HTTP 4.x 的 `final public function __hook(): void` 是唯一生命周期入口。注解控制器只重写 `protected function __executeAction(?string $action): void`，不调用父类默认执行策略。这样带必填参数的 action 也能被调用，且原生 `onRequest` 只调用一次。

先按[接口准入与重写](#api)确认 action 已注册。未注册时调用 `actionNotFound` 后立即返回。已注册接口在 `__executeAction` 内依次执行以下步骤。

1. 执行类级 `PreCall`。
2. 将请求实际方法与 `allowMethod` 精确比较。不匹配时抛出 `RequestMethodNotAllow`。
3. 按[控制器属性](#sharing)向当前实例注入控制器属性一次。
4. 按[前置方法继承](#inheritance)、[接口豁免](#exemptions)确定的顺序逐个执行 `#[OnRequest]`。每次只绑定、校验当前方法的参数，按需构造 DTO，然后立即调用。只有返回 `true` 才进入下一步。
5. 调用一次原生 `onRequest($action)`。即使没有生效的注解前置方法也执行此步。只传 action 名，返回 `true` 或 `null` 均放行。
6. 绑定和校验 action 参数，按需构造业务 DTO。
7. 执行方法级 `PreCall`。
8. 按位置展开参数并调用 action，忽略返回值。业务方法建议声明 `void`，不强制。

原生 `onRequest` 遵循 PHP 的方法分派规则。到达第 5 步时，框架仅调用最终生效的实现一次。子类重写后如需执行父类逻辑，须自行调用 `parent::onRequest($action)` 并处理返回值。即使所有 `#[OnRequest]` 均已豁免，第 5 步仍然保留。

### 中断与异常

| 中断位置 | 已完成的处理 | 后续行为 |
| --- | --- | --- |
| 类级 `PreCall` 返回 `false` | 已确认 action 注册 | 跳过 HTTP 方法检查、属性注入和后续业务阶段 |
| 某个 `#[OnRequest]` 返回 `false` | 当前方法已完成绑定和调用 | 不绑定剩余前置方法，不调用原生 `onRequest`，不绑定 action |
| 原生 `onRequest` 返回 `false` | 所有生效的注解前置方法均已通过 | 不绑定 action，不执行方法级 `PreCall` |
| 方法级 `PreCall` 返回 `false` | action 参数已校验，所需 DTO 已构造 | 不调用 action |
| 前置方法或 action 参数绑定失败 | 仅完成此前的阶段 | 当前待绑定的方法不执行，异常交给 `onException` |
| HTTP 方法检查、属性注入或业务调用抛出异常 | 保留此前已完成的处理 | 异常交给 `onException`，停止后续业务阶段 |

前置阶段返回 `false` 是正常中断。框架不因此调用 `onException`，也不代写响应。业务可先写入响应再返回 `false`。action 自己返回 `false`、字符串或对象均无分发含义。

**异常与收尾。** 注解层不包裹第二套生命周期。`__executeAction` 抛出的异常由 HTTP 的 `__hook` 交给 `onException`。处理器正常返回时不恢复中断的业务步骤，重新抛出时由外层分发器接收。无论是否命中接口，凡已进入 `__hook` 均在其 `finally` 中执行一次 `afterAction`。收尾异常独立交给 `onException`，不再次收尾。

| 请求到达的位置 | 预期行为 | `afterAction` 次数 |
| --- | --- | --- |
| 未找到控制器，或路由回调自行完成响应 | 没有进入控制器生命周期 | 0 |
| FastRoute 判定方法不允许，未配置自定义回调 | HTTP 默认返回 405 和 `Allow`，不调用注解方法检查 | 0 |
| 控制器存在，方法不存在、名称大小写不符或没有 `#[Api]` | `actionNotFound`，跳过步骤 1～8 | 1 |
| 已注册 action，步骤 2 拒绝实际方法 | `RequestMethodNotAllow` 交给 `onException`，由异常处理策略决定响应 | 1 |
| 正常完成、任一前置阶段中断、绑定失败或业务抛错 | 只执行已到达的步骤，保留业务已写入的响应 | 1 |
| action 抛出 A，收尾另抛出 B | `onException` 依次收到 A、B。两个异常均重抛时由 HTTP 的异常链向外传递 | 1 |

**按需绑定。** 类级回调、属性注入和每个前置方法只能触发当前阶段需要的工作。若前置方法只读取 Cookie 并返回 `false`，即使 action 需要 JSON 且报文格式错误，也不解析 JSON。若前置方法自身需要 JSON，则在调用它之前报告解析失败。解析状态的生命周期见[来源优先级](sources.md#priority)。

### 外部回调 PreCall

需要在不同控制器间共用外部回调时可使用 `#[PreCall]`。回调签名固定，仅返回 `false` 时中断，异常处理遵循本节约定。允许 `#[PreCall(new CheckQuota())]` 和 `#[PreCall([new Quota(), 'check'])]` 等实例回调。缓存的闭包会持有对应实例，状态管理见[声明检查](scanning.md#discovery)。

每个具体控制器和每个 action 各允许一个 `#[PreCall]`。使用 `#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]`，不启用重复声明。同一位置重复声明，或在 `#[OnRequest]` 方法上标注 `#[PreCall]` 时扫描抛出 `Annotation`。类级与方法级可以同时存在，各自按下表执行，无需 `order`。

- 类级只读取具体控制器自身的声明。父类声明的类级回调不会自动执行。
- 方法级只读取最终生效的 action。直接继承时保留该方法的回调，重写并重新声明 `#[Api]` 时只使用子类方法上的回调，省略 `#[PreCall]` 即无方法级回调。
- 需要继承的公共检查、排序或逐接口豁免时使用 `#[OnRequest]`。类级 `PreCall` 可与这些前置方法共存。

| 位置 | 回调实参 | 调用时机 |
| --- | --- | --- |
| 控制器类 | `($actionName, $request, $response)` | 第 1 步，检查 HTTP 方法之前 |
| action 方法 | `($request, $response)` | 第 7 步，action 参数绑定成功之后、调用之前 |

<details>
<summary>查看代码 · 维护状态和请求配额的 PreCall 示例</summary>

```php
final class Hooks
{
    public static function checkMaintenance(string $actionName, Request $request, Response $response): bool
    {
        if ($request->getHeaderLine('X-Demo-Maintenance') !== '1') {
            return true;
        }
        $response->withStatus(503);
        return false;
    }

    public static function checkQuota(Request $request, Response $response): bool
    {
        if ($request->getHeaderLine('X-Demo-Quota') !== '0') {
            return true;
        }
        $response->withStatus(429);
        return false;
    }
}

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

</details>

两个 `X-Demo-*` 请求头仅用于模拟维护和配额结果。`Request`、`Response` 来自 `EasySwoole\Http`。`checkMaintenance` 返回 `false` 时不会读取 `id`。若 `id` 校验失败，`checkQuota` 不执行。两个回调接收 HTTP 请求和响应对象，均不接收已绑定的业务参数或 DTO。`PreCall` 不参与 `OnRequest` 排序、豁免及控制器属性共享。需要声明字段或访问控制器实例的公共检查使用 `#[OnRequest]`。

<a id="sharing"></a>
## 属性注入与共享

同一次分发的前置方法、原生 `onRequest`、action、`onException` 和 `afterAction` 使用同一个控制器实例。业务需要复用数据时，在检查成功后显式赋给 `protected` 实例属性，子类直接读取。前置方法的 `bool` 返回值只决定是否继续。

| [前置方法示例](#hooks)的数据 | 写入时机 | 使用位置 |
| --- | --- | --- |
| `$tenantRequest`，已校验的请求 DTO | `checkTenant` 确认租户可用后保存收到的实例 | `checkLogin` 和子类 `Auth::login`、`Auth::info` 直接读取 `tenantId` |
| `$who`，认证后的业务对象 | `checkLogin` 确认会话有效后保存管理员 | `checkPermission`、原生 `onRequest` 和子类 `Auth::info` 使用同一对象 |
| `$session`，普通形参 | 仅供 `checkLogin` 查询会话，本例不保存 | 不追加到 action 参数，也不进入 action 的请求 DTO |

建议将可能因豁免或中断而没有赋值的共享属性初始化为 `null`。后续方法读取的是当前实例上的实际值。若租户检查通过但登录失败，`afterAction` 可以记录租户 ID，管理员 ID 仍为 `null`。若类级 `PreCall` 已中断，两个值都可能为空。重写前置方法时，子类负责维持后续方法所依赖的属性赋值约定。

框架不自动保存前置参数、DTO 或业务结果，不将其写入 Context，也不增加控制器取值方法。共享值不放入静态属性或扫描缓存。即使多次分发命中同一控制器类，也各自创建实例。未注册 action 或属性注入前中断时，收尾逻辑只能依赖已初始化的属性。

### 控制器的 Di 和 Context 属性

```php
abstract class TenantOrders extends AnnotationController
{
    #[Di('orderService')]
    protected OrderService $orders;

    #[Context('tenantId')]
    protected ?int $tenantId = null;
}
```

`ControllerSchema` 按具体控制器的最终属性扫描。子类未重写时继承声明，重新声明同名属性时只取新声明，省略注解即取消注入。同一属性只可标注一个 `#[Di]` 或 `#[Context]`。同时标注、静态、只读、私有或从 `AnnotationController` 无法写入的属性均在扫描时抛出 `Annotation`。PHP 8.4 起，只有 getter 的虚拟属性不可注入。具有可访问 setter 的虚拟属性允许注入，赋值时由 PHP 调用 setter。请求 DTO 的映射属性仍按[DTO](dto.md#fields)禁止属性钩子。

[执行顺序](#dispatch)第 3 步才按注解键向 `Di` 或 `ContextManager` 取值。启用 `strict_types=1`，按普通 PHP 属性赋值，返回 `null` 时也直接赋值。控制器属性不参与参数绑定，不补默认值或执行验证规则。容器抛出的异常和 PHP 赋值错误按原样交给 `onException`，后续业务中断，收尾仍执行。`#[Param(from: ParamFrom::DI)]` 与 `ParamFrom::CONTEXT` 的参数绑定继续遵循[失败边界](../../RFC.md#boundary)、[来源优先级](sources.md#priority)。

### Context 的读取时机

`ParamFrom::CONTEXT` 仍是独立的显式参数来源。只有业务主动写入 Context 时，后续读取才可能看到该值。

| 读取方式 | 时机 |
| --- | --- |
| 控制器属性 `#[Context('tenantId')]` | [执行顺序](#dispatch)第 3 步注入一次。前置方法随后写入同名键不会自动刷新该属性 |
| 前置方法参数或其根 DTO 字段的 `ParamFrom::CONTEXT` | 绑定当前前置方法时读取，可见此前方法显式写入的值 |
| action 参数或其根 DTO 字段的 `ParamFrom::CONTEXT` | 原生 `onRequest` 放行后在第 6 步读取 |

例如业务在 `checkTenant` 中主动写入 `'tenantId' => 7`，后续方法可用 `#[Param(from: ParamFrom::CONTEXT, key: 'tenantId')] int $tenantId` 接收。豁免 `checkTenant` 不清除已有的 Context 键。显式写入的值由业务管理共享范围和清理时机。

<a id="cases"></a>
## 验收 · 鉴权与回调

### 普通形参鉴权与 action 独立绑定

使用[前置方法示例](#hooks)的 `FormOrders`，全部发起 POST 请求。除特别说明外，会话为有效的 32 字节字符串，原生 `onRequest` 放行。参数失败沿用[绑定错误](binding.md#errors)，不约定统一的 HTTP 状态码。

| 请求或操作 | 应断言的行为 |
| --- | --- |
| `login` 提交合法账号和密码，Cookie 内有错误会话 | 不读取会话，不执行 `checkLogin` 的会话查询。原生 `onRequest` 后按位置交付账号和密码。文档只展示登录字段 |
| `profile` 的 Cookie、表单、查询串各有不同会话 | 只用 Cookie 查询一次，`profile()` 收到 `[]`，从 `$this->who` 读取管理员 |
| `info` 无 Cookie，表单和查询串都有会话，表单另有 `orderNum=A1` | 用表单会话，`info` 仅收到 `['A1']`。会话仅在查询串时同样可以通过鉴权 |
| 三处都缺会话，或 Cookie 为空串但表单会话有效 | 分别在 `Required`、`Length` 失败。`getMethodName()` 均为 `checkLogin`，路径均为 `admin_session`，`getSource()` 分别为 `null`、`COOKIE`。不调用 `checkLogin`，也不绑定 action |
| 会话长度合法但已失效或账号被禁用，同时 `page=bad` | 分别写入 401、403 并返回 `false`。不绑定 `page`，不调用原生 `onRequest`，不触发参数异常 |
| 鉴权通过，`info` 只在查询串传 `orderNum=A1` | action 只读表单，`orderNum` 的 `NotEmpty` 失败。前置方法的来源不传给 action |
| `list?q=book`，再提交 `list?page=2` 且表单有 `page=3` | 两次分别交付 `[1, 'book']`、`[2, null]`。两次均重新鉴权，第二次 `Optional` 仅跳过 `q` 的长度检查 |
| `list?q=`，再提交 `list?page=bad&q=x` | 前者在 `q` 报 `MinLength` 失败。后者先报 `page` 转换错误。两次均已完成鉴权 |
| 文档枚举四个接口，随后调用 `profile`、`login`、`list` | 只有三个受保护接口各展示一个必填 `admin_session`，候选来源依次为 `COOKIE`、`POST`、`GET`。`list` 自身的外部键为 `page` 和 `q`。全程无需请求 DTO |

单独测试[列表与普通数组](binding.md#lists)的前置列表形参。提交 `ids[]=1&ids[]=2` 时前置方法收到 `[1, 2]`，放行后无参 action 仍收到 `[]`。传 `ids[]=bad` 在 `ids[0]` 失败，两个方法都不调用。把 `from` 移到 `#[OnRequest(paramFrom: ParamFrom::GET)]` 后结果相同。两处均省略则扫描失败，即使 action 为 GET 也一样。

以下用独立声明检查普通形参与前置方法的来源和作用域。

| 声明或输入 | 应断言的行为 |
| --- | --- |
| `#[OnRequest]` 的两个形参分别从请求头 `x-account`、`x-sign` 读取 `?string $account = null`、`?string $sign = null`。后者声明 `[new RequiredWith(['account']), new WhenIn([null], else: [new MinLength(1)], strict: true)]` | 两者都缺时方法收到 `[null, null]`。账号非空且缺签名时在 `RequiredWith` 失败，签名为空串时在 `MinLength` 失败。签名真实性由业务检查 |
| 上例改引用 `x-account`、action 形参或另一个前置方法的形参，或在未设置前置默认来源时省略任一 `from` | 扫描抛出 `Annotation`。action 配置了 `paramFrom` 也不能补足前置来源 |
| 前置方法和 action 的 `$token` 分别读 `COOKIE.token` 与 `GET.token`，值为 `a`、`b` | 两次调用分别收到 `['a']`、`['b']`，文档分来源展示 |
| 两个方法同读 `GET.id`，前置形参为 `string`，action 为 `int` 且声明 `Min(2)`，传 `id=1` | 前置方法收到 `['1']` 并放行，action 在 `Min` 失败。错误指向 action，文档只填一次 `id` 并保留两套约束 |
| [前置方法示例](#hooks) `OrderLookup` 的 `checkLogin` 使用 `#[OnRequest(paramFrom: ParamFrom::JSON)]` | 保留形参 `#[Param(validate: [new Required()])]` 时读 `auth.token`。去掉形参注解改为根 DTO 时读 `token`。两次均不在子字段上补 `from` |
| 上例改为 `#[Param] #[ListItems(AuthDto::class)] array $auth`，提交 `{"auth":[{"token":"demo"}],"orderId":7}` | 前置方法拿到一个元素，其 `token` 为 `'demo'`。给元素属性另设 `from` 时扫描失败 |
| [调用示例](examples.md#router)普通形参 `checkSession` 配合 `update(OrderChange $request)`，[接口豁免](#exemptions) `checkTenant(TenantRequest $request)` 配合 `login` | 分别覆盖形参到 DTO、DTO 到形参。只在到达对应方法时构造该 DTO，其他方法不接收它 |
| [前置方法示例](#hooks) `OrderLookup::detail` 提交示例正文，再分别去掉 `auth` 和将 `auth` 改为 `{}` | 首次只解码一次，`checkLogin` 收到包含 `demo` 的 DTO，放行后 `detail` 只收到 `[7]`。后两次分别在 `auth` 报 `Required`、在 `auth.token` 报 `NotEmpty`，不调用鉴权方法或 action |
| 让 `acceptToken` 拒绝格式合法的令牌并提交 `orderId="bad"`。另测移除 `auth` 的 `from` 或给 `token` 设置 `from` | 拒绝时不绑定 `orderId`。两种来源变体和直接改为 `checkLogin(AuthDto $auth)` 均在扫描时报错。豁免原声明的 `checkLogin` 后不读取或构造 `auth`，文档也不展示该字段 |

### JSON 鉴权与订单查询

使用[前置方法示例](#hooks)的 `AgentOrder`。以示例报文为基础，各行单独修改，原生 `onRequest` 放行。分别记录绑定次数、业务调用、异常查询结果和注解内部的解码次数。

| 输入或操作 | 应断言的行为 |
| --- | --- |
| 原样调用 `orderList` | 注解只解码一次。先鉴权，再交付 `[1, 2000]`。原文含额外键，两个方法各自只收到声明的参数。文档展示五个字段，调试时只提交一份 JSON |
| 删除 `agentAccount` | `checkSign` 的 `JSON.agentAccount` 在 `NotEmpty` 失败。未进入鉴权方法，不读取订单字段 |
| 同时将 `sign` 改为空串、`timestamp` 改为 `"bad"` | 先报告 `timestamp` 转换错误，规则名为 `null`。鉴权形参的验证器均未执行 |
| 正文改成 `{` | 绑定 `checkSign` 时解析失败。方法名为 `checkSign`，来源为 `JSON`，路径和规则名均为 `null` |
| 鉴权有效，增加 `"page":"bad"` | 已调用 `checkSign` 和原生 `onRequest`。错误属于 `orderList`，来源为 `JSON`，路径为 `page`。不查询订单 |
| 同样提交非法页码，分别让验签失败或账号被禁用 | 仅写入 401 或 403。未调用原生 `onRequest`，未绑定 `page`，不触发参数异常 |
| 调用 `profile`，额外携带非法页码 | 完成同一鉴权，`profile` 收到 `[]`。文档只列三个鉴权字段 |
| 验签实现按协议另行解码一次原文 | 注解内部仍只解码一次，业务解码另计。前置方法和 action 的规则各自执行 |

### 普通形参鉴权与更新、下单 DTO

用[前置方法示例](#hooks)的两个基类分别验收。测试控制器记录传给业务的参数，不实际写库。鉴权方法只接收各自的普通形参，两个 action 分别接收单一 DTO。

<details>
<summary>查看代码 · 管理员表单更新与代理下单</summary>

```php
class AdminChange extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $adminId;

    #[Param(validate: [new Optional(), new InArray([0, 1], strict: true)])]
    public ?int $isSuper = null;

    #[Param]
    public ?string $remark = null;

    #[Param(treatAsMissing: [null, ''], validate: [new Optional(), new Length(32)])]
    public ?string $password = null;
}

class AdminChanges extends FormAdminBase
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function update(AdminChange $request): void
    {
        $this->recordUpdate($request->adminId, $request->toArray(
            AbstractDto::FILTER_PROVIDED,
            only: ['isSuper', 'remark'],
        ));
    }
}

class WechatOrderInput extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $orderAmount;

    #[Param(validate: [new NotEmpty()])]
    public string $orderTitle;

    #[Param(validate: [new NotEmpty()])]
    public string $channelCode;
}

class AgentPayments extends AgentApiBase
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function makeWechatOrder(WechatOrderInput $request): void
    {
        $this->recordOrder($this->who, $request->toArray());
    }
}
```

</details>

`recordUpdate` 和 `recordOrder` 为测试记录方法。实际更新管理员权限前还要做字段授权。管理员示例特意保留备注空串，区别于[插入与更新](dto.md#write)声明了 `treatAsNull` 的资料更新接口。

| 同一 Dispatcher 下的请求 | 预期结果 |
| --- | --- |
| 有效会话 Cookie，表单 `adminId=7&isSuper=0&remark=` | `checkLogin` 放行后，DTO 的 `FILTER_PROVIDED` 只有 `adminId=7`、`isSuper=0`、`remark=''`。记录 `7` 和 `['isSuper' => 0, 'remark' => '']`，不含密码或会话 |
| 再携带有效会话，仅提交 `adminId=8` | 记录 `8` 和 `[]`，`hasProvided('remark')` 为 `false`。前次的空串和零值均不沿用 |
| 下单时按[前置方法示例](#hooks)的测试时钟提交下方 JSON | 注解层只解码一次。`checkSign` 收到三个鉴权值，订单记录只含 `['orderAmount' => 100, 'orderTitle' => 'demo', 'channelCode' => 'WX']`，另传认证后的代理 |
| 改为无效签名且 `orderAmount="bad"` | `checkSign` 返回 `false`，不绑定金额，不构造订单 DTO，不调用 `recordOrder` |

```json
{"agentAccount":"A1","sign":"demo","timestamp":"1700000000","orderAmount":"100","orderTitle":"demo","channelCode":"WX"}
```

### 公共登录字段与业务请求体

会话示例沿用 `Admin/Base` 和 `Agent/Base` 的组合来源，假设 `checkLogin` 声明 `from: [ParamFrom::COOKIE, ParamFrom::POST, ParamFrom::GET]`。先应用豁免，再检查所有生效字段的候选来源，结果与请求是否携带 Cookie 无关。标为独立示例的各行只使用该行列出的来源。

| 业务接口 | 扫描与绑定结果 |
| --- | --- |
| POST 表单 | 允许。会话按 Cookie、表单、查询串顺序取值 |
| POST，action 有字段读取 JSON | 抛出 `Annotation`，前置方法的表单来源与 JSON 冲突 |
| 独立示例，POST，分别组合 XML 与表单字段、XML 与上传文件、XML 与 JSON | 三种组合均抛出 `Annotation`，跨方法声明时结果相同 |
| POST，独立示例的前置方法读 `RAW_POST`，action 读 XML | 允许。前置方法先读取原始字节，放行后才按 XML 解析 |
| `#[OnRequest]` 显式从 XML 读取 `orderNo`，仅在前置形参使用 `trim`。action 以[XML 字段映射](sources.md#xml)的 DTO 读取同一字段 | 输入 `<orderNo> A </orderNo>` 时前置方法得到 `'A'`，action 得到 `' A '`，XML 解析一次。改成前置方法仅读 Cookie 并拒绝时，非法 XML 也不触发解析 |
| POST 候选来源 `[XML, GET]`，查询串 `id=2` | 合法空根时读取 GET。`<root><id/></root>` 命中 XML，即使 `treatAsMissing` 命中也不回退。非法 XML 直接报 `parse.xml`。顺序改为 `[GET, XML]` 且所有字段在 GET 命中时不解析正文 |
| 独立示例，POST，前置方法读 `RAW_POST`，action 读 `FILE` | 扫描失败。若该接口豁免了唯一读取 `RAW_POST` 的前置方法，上传声明合法 |
| 独立示例，POST，普通表单 `a=1&b=2`，前置读 `RAW_POST`，action 读 `POST.a` | 若 HTTP 提供该原文，分别得到 `'a=1&b=2'` 和 `'1'`。不重新编码表单 |
| 独立示例，POST，仅声明表单和文件，文件为零字节且成功上传 | 返回文件对象，不读取原始正文。改成部分上传则在文件绑定时报错，`Optional` 也不能跳过 |
| GET，action 只读查询串 | 抛出 `Annotation`，生效的前置方法仍声明了请求体来源 |
| 上述 GET 查询与 POST JSON 会话冲突场景中，子类显式覆写 `#[OnRequest]`，会话只读请求头和 Cookie | 两种接口均可通过来源检查，按覆写后的顺序读取会话 |
| 登录接口显式豁免 `checkLogin` | 该方法的来源不参与检查，其他生效方法仍照常检查 |
| 独立示例，POST action 读取 JSON，前置方法的 `paramFrom` 为 `[GET, POST]` | 有字段继承时即使 GET 能命中也报正文冲突。改为所有字段显式只读 HEADER，或仅该接口豁免此前置方法，均通过。豁免不能消除前置方法自身的声明错误 |

框架不根据 HTTP 方法或请求头自动删减候选来源。需要同时服务 GET、表单、JSON 和上传接口的公共鉴权，推荐使用不占请求体的来源。例如 `#[Param(from: [ParamFrom::HEADER, ParamFrom::COOKIE], key: 'admin_session')]` 先查请求头，再查 Cookie。二者使用同一个外部键，请求头命中空串时也不回退。只有部分控制器需要表单会话时，可在对应基类或子类上单独声明。

### 控制器排序与继承验收

下表每行独立扫描具体控制器。括号内为 `order`，`—` 表示省略。未特别说明时其他声明均合法。

| 声明或操作 | 预期结果 |
| --- | --- |
| 只有一个 `checkLogin(—)` | 允许，保留未指定的顺序，不使用 `null` 作数组键 |
| 父类 `checkLogin(—)`，子类新增 `checkSuper(20)` | 子类扫描失败。可在父类指定 `10`，或在子类完整重写 `checkLogin` 并指定 `10` |
| 先声明 `last(PHP_INT_MAX)`，再声明 `first(PHP_INT_MAX - 1)` | 按 `first → last` 执行 |
| 父类 `checkLogin(10)`，子类新增 `checkSuper(—)` | 子类扫描失败，指出 `checkSuper` 未指定顺序 |
| 两个方法都省略顺序，两个接口各豁免其中一个 | 仍扫描失败，豁免不改变控制器的排序要求 |
| 父子不同名方法都指定 `10`，其中一个被所有接口豁免 | 仍扫描失败，错误包含两个方法名和 `10` |
| 三个方法分别指定 `10`、`-5`、`0` | 依次执行 `-5 → 0 → 10`。豁免中间项后为 `-5 → 10` |
| 父类顺序 `10`，中间层重写改为 `0`，子类再次重写省略顺序 | 仅子类实现生效，顺序为 `0`。中间层若漏写 `#[OnRequest]` 则扫描失败 |
| `OrderController::list` 沿用[前置方法继承](#inheritance)的重写 | 只读取 `x-admin-session`，显式调用父类不会再读 Cookie。若 `checkTenant` 中断，两个会话来源都不读取 |
| 父类 `#[OnRequest(10, ParamFrom::GET)]` 的形参只有 `#[Param]`，子类分别直接继承、重写并重标 `#[OnRequest]`、重写并重标 `#[OnRequest(paramFrom: ParamFrom::COOKIE)]` | 保留相同的形参声明。直接继承读 GET。第一次重写因缺来源扫描失败，第二次重写只读 COOKIE，顺序仍为 10 |
| 将 `#[Api]` 或 `#[OnRequest]` 标到保留方法，例如重写的 `actionNotFound`，或标到 `__` 开头的方法 | 对 PHP 允许的声明，扫描抛出 `Annotation`。改用不同大小写或提升可见性仍拒绝 |
| 同一方法标注 `#[OnRequest]` 和 `#[PreCall]`，即使所有接口都豁免它 | 扫描失败。将 `PreCall` 移至具体控制器类上则允许，执行顺序见[执行顺序](#dispatch) |

### 部分豁免与文档验收

下表重点检查注解前置方法。各 action 接收合法的业务参数，未列出的检查均放行。同步检查执行列表、绑定次数及文档中的公共字段。

| 场景 | 行为与可观察结果 |
| --- | --- |
| 子类继承 `Auth::login`，重写 `checkLogin` 并保留注解，另加 `checkRegion(15)` | 执行 `checkTenant → checkRegion`。新的 `checkLogin` 仍被豁免，文档中没有会话字段。仅在子类改写 `SKIP_ACCOUNT_CHECKS` 不改变该结果 |
| 子类重写 `Auth::info`，只标 `#[Api]`，未新增前置方法 | 父类的豁免不再生效，执行 `checkTenant → checkLogin → checkPermission`。连 `#[Api]` 也省略时不注册 |
| 接口豁免 `final` 的 `checkTenant`，该方法有必填 DTO，其他方法不依赖它 | 允许。缺少租户头也不绑定该 DTO，文档无租户字段。`final` 只限制 PHP 重写 |
| 只豁免 `checkLogin`，保留 `checkPermission` | 权限检查仍执行，不自动补登录或跳过权限。业务负责保证剩余检查可独立运行 |
| 仅大小写不同的重复豁免，或填写未知方法、普通方法、原生 `onRequest`、`*` | 同名项只移除一次。后四种声明分别扫描失败 |
| 普通管理员访问 `Administrator::me` 和 `Administrator::list` | 都先认证。前者返回自己的资料，后者在 `checkSuper` 返回 403，不执行 `listAdmins`。未登录时两者均在 `checkLogin` 返回 401 |
| 超级管理员访问 `Administrator::list` | 先执行 `checkLogin`，再执行 `checkSuper`，`listAdmins` 只调用一次，返回 200 |
| `Catalog::detail` 收到 `id=7`，分别缺少、携带有效或携带失效的 `user_session` | 仅执行 `resolveUser`。分别返回游客详情、会员详情、401。文档展示可空会话字段 |
| `Catalog::favorites` 缺少会话，或带有效会话 | 执行 `resolveUser → requireLogin`，前者返回 401，后者进入 action。会话参数只绑定一次 |
| `Catalog::publicConfig` 携带失效会话 | 两个方法均豁免，读取会话和查询用户各 0 次。文档无会话字段，原生 `onRequest` 放行后返回 200 |

### 运行时调用顺序

以下用例假设来源检查已通过、请求方法合法且其他检查放行。测试记录每个方法的绑定与调用，分别统计原生 `onRequest`、`onException` 和 `afterAction`。凡进入 HTTP `__hook` 都应恰好执行一次 `afterAction`。

| [前置处理](#hooks)场景 | 验收结果 |
| --- | --- |
| `Auth::update` 正常请求，配置两级 `PreCall` | 类级 `PreCall` → HTTP 方法检查 → 属性注入 → `checkTenant` → `checkLogin` → `checkPermission` → 原生 `onRequest` → 绑定 `UpdateProfileRequest` → 方法级 `PreCall` → `update` → `afterAction`。各前置方法均在自身调用前绑定 |
| [前置方法示例](#hooks)的 `ProfileController::info` 分别缺少 Cookie、收到空串、长度错误或会话失效 | 四种情况均由 `checkLogin` 响应 401 并返回 `false`。不调用 `onException`、原生 `onRequest` 或 `info` |
| `Auth::login` 只提交合法租户头和登录表单 | 仅执行 `checkTenant` 和原生 `onRequest` 两项前置检查。不读取会话，`$who` 为 `null`，子类可读取父类保存的同一个 `TenantRequest` |
| `Auth::info` 会话有效 | `checkLogin` 读取租户 ID，写入认证后的 `$who`。原生 `onRequest` 和 `info` 读到同一管理员对象，`info` 无需声明参数，Context 中没有框架自动写入的值 |
| `OrderController::list` 的 `checkMerchant` 返回 `false` | 已完成顺序 10、20、25 的检查，顺序 30 的 `checkPermission`、原生 `onRequest` 和 action 均不执行。`afterAction` 能读到已保存的租户和管理员 |
| 所有注解前置方法均被豁免，原生 `onRequest` 返回 `null` | 原生方法仍执行一次，随后绑定 action 参数并调用 action |
| 子类重写原生 `onRequest`，分别省略或显式调用一次 `parent::onRequest($action)` | 两次分发均由框架调用子类实现一次。父类实现分别执行 0 次、1 次。子类返回父类的 `false` 时不绑定 action |
| `checkTenant` 返回 `false` 且缺少登录 Cookie | 不读取 Cookie，不触发登录参数错误。`afterAction` 中两个共享属性均为 `null` |
| `checkLogin` 收到长度合法但已失效的会话，写入 401 并返回 `false` | 响应保持不变，不进入 `onException`。不执行权限检查、原生 `onRequest` 和 action 绑定。`afterAction` 只能读到已保存的租户 |
| `checkLogin` 的会话长度校验失败 | 不调用 `checkLogin`，`ParamValidateFail` 进入 `onException`。租户已保存，管理员为空，后续业务阶段不执行 |
| 原生 `onRequest` 返回 `false`，此前仅从请求头和 Cookie 取值，action 的 JSON 请求体为 `{` | 不解析 JSON、不构造 action DTO、不执行方法级 `PreCall`，也不调用 `onException` |
| 原生 `onRequest` 抛出异常，`onException` 正常返回或再次抛出 | 两种情况下均不绑定 action，`afterAction` 各执行一次 |
| 类级或方法级 `PreCall` 分别返回 `false` | 前者在属性注入前中断，后者在 action 绑定后中断。两者均不调用 action，不因返回 `false` 触发 `onException` |
| `afterAction` 自身抛出异常 | 该异常进入 `onException`，不再次调用 `afterAction` |
| [执行顺序](#dispatch)的 `ReportController::export` 收到 `id=0`，类级回调放行 | 类级回调收到 `'export'`、请求和响应。`Min(1)` 失败后不调用方法级回调。改为 `id=1`，方法级回调只收到请求和响应 |
| 子类未声明类级回调，直接继承 `ReportController::export`，传入 `id=1` | 不执行父类的 `checkMaintenance`，仍执行继承方法上的 `checkQuota` |
| 子类重新声明类级回调，重写 `export` 并保留 `#[Api]`、省略方法级 `#[PreCall]` | 两级回调中只执行子类的类级回调，不再执行父类方法的 `checkQuota` |
| [执行顺序](#dispatch)同时传 `X-Demo-Maintenance: 1` 和 `X-Demo-Quota: 0` | 类级回调写入 503，方法级回调不执行。去掉维护头并传 `id=1` 后，方法级回调写入 429，两次均不调用 `export` |

### 属性、Context 与分发隔离

| 场景 | 验收结果 |
| --- | --- |
| 同一控制器类的两个请求分别认证不同管理员 | 各自的 action 和 `afterAction` 只看到本次分发保存的管理员。另一次豁免登录的请求中 `$who` 从 `null` 开始 |
| 继承 `TenantOrders`，再分别测试同名属性移除注解、改用新键 | 继承时按原键注入一次，移除后不读取该键，改键后只取新键。未注册、类级回调中断或 HTTP 方法不匹配时均无注入 |
| 控制器属性同时有两种注解，或注入属性为 `static`、`readonly`、`private` | 扫描抛出 `Annotation`，不访问容器，不发布控制器定义 |
| `TenantOrders` 的 Context 返回 `null`、`0`、字符串 `'7'` | 前两次分别写入 `null`、整数 `0`。最后一次赋值抛出 `TypeError`。另测服务工厂抛出异常，异常实例不变。两种失败均不执行 `#[OnRequest]`、原生 `onRequest` 和 action，收尾一次 |
| 属性注入时 Context 的 `tenantId` 为 `3`，第一项前置检查显式写入 `7` | 已注入的控制器属性仍为 `3`。后续前置方法和 action 通过 `ParamFrom::CONTEXT` 均读到 `7`。若豁免写入方法，两者仍读到 `3` |
| action 返回 `'/target'`，另一个 action 恰好也叫 `target` | 只执行当前 action 和本次收尾，不创建第二个控制器，不写入路径字符串 |
| 共享一个 Dispatcher，交替请求同一接口，第一次请求有 `ROUTE.id` 和 JSON，第二次直接按控制器路径访问，未提供路由参数 | 第二次没有上次的路由参数、解析结果、提交集合或控制器属性。缺少必填路由参数时按本次输入报错 |

### 请求体按需解析与回调

| 声明与输入 | 验收结果 |
| --- | --- |
| 管理员、代理各自用 `#[OnRequest]` 检查会话，各自的登录 action 豁免该方法 | 登录时不读取对应会话，文档也不展示该字段。访问资料接口时只检查本组会话，失败则不调用 action |
| 前置方法只读 Cookie 并返回 `false`，action 读取 JSON，请求体为 `{` | 按前置方法结果中断，不触发 JSON 解析异常，不构造 action DTO |
| 同一请求改为注解前置方法返回 `true`，原生 `onRequest` 放行，action 的 JSON 字段声明 `Optional` | 绑定 action 时抛出 `ParamValidateFail` 并进入 `onException`，不调用 action |
| 前置方法本身读取 JSON，请求体为 `{` | 绑定前置字段时抛出 `ParamValidateFail`，前置方法和 action 均未被调用 |
| POST 接口只有一个字段，来源为 `[ParamFrom::GET, ParamFrom::JSON]`，请求体为 `{` | 查询串已命中合法值时正常交付。删除该键后才读取 JSON 并报错 |
| [前置方法示例](#hooks)的 `AgentOrder` 和[多来源示例](sources.md#mixed)的 `PaymentCallback` 分别收到损坏的 JSON，后者签名头有效且验签放行 | 前者在绑定 `checkSign` 时失败，后者在绑定 `notify` 时失败。来源都是 `JSON`，路径均为 `null` |
| [多来源示例](sources.md#mixed)的 `PaymentCallback::notify` 收到带空白和额外字段的 JSON，签名有效 | 允许 `RAW_POST` 与 `JSON` 分别用于两个方法。验签收到逐字节一致的原文，放行后 DTO 只映射 `orderNo` |
| 同一回调的签名覆盖 `{"orderNo":"A"}`，查询串为 `?orderNo=B` | 验签通过后 action 交付 `'A'`。在线调试只提供签名头和一份 JSON 请求体，不额外要求 `body` |
| 同一回调收到格式错误的 JSON，签名头已提供 | 验签返回 `false` 时停在 401，不解析 JSON。验签放行后才在绑定 action 时抛出 `ParamValidateFail` |
| 无业务形参的回调自行读取请求头、原始报文并写入响应 | 不要求空 DTO，不提前消耗报文，不覆盖业务已写入的响应。另测 PNG 输出和重定向 |

<a id="integration"></a>
## 验收 · HTTP 分发

使用实际的 `Dispatcher`、`Request`、`Response` 和测试控制器。注册[多来源示例](sources.md#mixed)的路由，默认允许未命中时按控制器路径查找，不设置 404、405 路由回调。控制器记录回调顺序，异常处理器分别测试正常返回和重抛。表中状态码只在 HTTP 有默认行为或示例明确写入时断言。

| 场景 | 输入 | 预期结果 |
| --- | --- | --- |
| 参数独立 | `GET /users/7?id=8` | 选择 `User::detail`，分别收到整数 7 和 8。URI 路径仍为 `/users/7`，只调用一次 action |
| 路径解码 | 单独注册 `/users/{id}` 并用 `string $id` 接收 `ROUTE.id`，访问 `/users/A%2BB`、`/users/A%252FB`、`/users/A%2FB` | 前两次分别收到 `A+B`、`A%2FB`，最后一次不匹配单段 `/users/{id}`。注解不二次解码 |
| 直接寻址 | `GET /user/detail?id=8` | 命中控制器，`ROUTE.id` 缺失，进入 `onException`，不调用 action |
| HEAD 回退 | `HEAD /users/7`，没有显式 HEAD 路由 | FastRoute 命中 GET 路由，控制器看到 HEAD。步骤 2 拒绝，跳过属性注入和绑定，收尾一次 |
| 显式 HEAD | 另注册同路径 HEAD 路由到 `#[Api(allowMethod: HttpMethod::HEAD)]` 方法 | 执行 HEAD 方法，未指定来源的字段从查询串读取。业务只写元数据 |
| 方法不匹配 | `POST /users/7` | 路由层直接返回 405 和 `Allow: GET`，控制器各阶段均为 0 次 |
| 未注册 action | `GET /user/Detail` 或访问未标注的公开方法 | 默认 404，两级回调、两级前置检查、属性注入和绑定均为 0 次，收尾一次 |
| 未命中控制器 | 不存在的控制器路径且无兜底控制器，或全局路由模式下路径未匹配 | 默认 404，收尾 0 次 |
| 回调完成响应 | 路由回调写入 204 并返回 `null` | HTTP 停止分发，收尾 0 次 |
| 回调选择控制器 | 路由回调返回 `'/user/detail'`，本次匹配捕获 `id=9` | 新建一个控制器，`ROUTE.id` 为 `'9'`，绑定后交付整数 9 |
| 业务和收尾分别失败 | action 和 `afterAction` 分别抛出异常 | 验证[执行顺序](#dispatch)中两次异常处理与一次收尾，组件不补发响应 |
