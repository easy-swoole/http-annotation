# RFC-0001 控制器、请求参数与前置处理

| 项目 | 内容 |
| --- | --- |
| 目标版本 | 5.x |
| 修订 | Revision 58（XML 字段键、扫描异常定位、默认值复用与绑定隔离） |
| 状态 | Draft，待讨论 |
| 变更类型 | 不兼容变更（Breaking Change） |
| 注解组件对照版本 | `easyswoole/http-annotation` 4.x，`ddf8b94` |
| HTTP 对照版本 | `easyswoole/http` 4.0.1，`c622d59` |
| 实施状态 | 5.x 首版已实现，尚未发布 |

5.x 以方法签名作为请求参数的唯一声明入口。简单接口直接在形参上标注 `#[Param]`，每个形参对应一个字段，可组合标量、枚举、数组、嵌套 DTO、列表、单文件及注入对象。需要复用整组字段或判断顶层字段是否提交时，用一个根 DTO 接收。无参数方法无需创建空 DTO。

第 2～7 节定义请求契约和验证规则，第 8 节定义响应结构与报文示例，第 9 节汇总验收场景。第 10、11 节记录首阶段范围、核心决策和边界示例。第 12 节定义代码结构、调用关系、声明检查与文档生成入口，第 13 节提供可串联的路由、控制器、DTO、服务入口及队列消息示例。第 14 节可按功能查找对应的声明、调用和验收场景。

## 1. 动机与范围

**5.x 的设计目标是覆盖真实业务行为。** 以 `pay-api` 中的登录、查询、配置更新、订单和回调为样本。判断一项设计是否够用，要看能否声明所需的输入规则、按约定顺序执行检查，并向业务代码交付正确的字段和值。允许改变声明方式，不要求保留 4.x 的每个开关。

5.x 采用以下契约。

- **业务接口**由 `#[Api]` 标识。按序执行生效的 `#[OnRequest]`，再调用原生 `onRequest`。全部放行后才绑定 action 参数。各方法独立声明、独立绑定。
- **方法签名**确定绑定模式、字段类型和交付顺序。
- **字段定义**从 PHP 形参或属性读取名称、类型、默认值。注解补充来源、外部读取键、预处理、空值策略和验证规则。
- **交付保证**由字段类型和列表元素声明决定。跳过规则只影响本组业务校验，结构绑定、子字段校验与类型检查仍须完成。
- **执行与文档**共用接口表和请求定义，文档生成时另读分组、字段文档、响应和报文示例。每个方法执行前才解析自己的字段，全部字段可交付后才调用该方法。
- **非 HTTP 输入**使用 `SomeDto::validate($data)` 校验业务数组并返回 DTO。可信数据可直接 `new SomeDto($data)` 恢复。两者各层都按 PHP 属性名取值。
- **业务更新**用 `hasProvided()` 判断单个属性是否有效提交，用 `AbstractDto::FILTER_PROVIDED` 导出本层已提交字段。两者均能区分未提交与显式清空。

具体验证规则及输入示例见第 6.5、6.6 节。鉴权策略、数据库写入和响应内容由业务代码决定。

**请求参数的声明范围**　形参和 DTO 均区分缺键与显式 `null`。5.x 不提供 `Api::requestParam`、整包数组收集或公共参数合并，首阶段暂缓顶层 JSON 列表。

### 1.1 运行环境与职责

运行基线为 PHP 8.2+、Swoole 6.2.0+ 和 `easyswoole/http` 4.x。Composer 显式声明提供 `Di` 和 `ContextManager` 的 `easyswoole/component`，以及控制器扫描使用的 `ext-tokenizer`（`"ext-tokenizer": "*"`）。PHP [默认启用 tokenizer](https://www.php.net/manual/zh/tokenizer.installation.php)，编译时可以关闭。声明依赖后，缺少扩展的环境可在安装阶段发现问题。请求 DTO 独立实现，组件自身未直接使用 SPL 时，由 HTTP 管理其 `easyswoole/spl` 依赖。开发依赖应允许在 PHP 8.2 上安装和运行测试，最低版本与当前开发版本均纳入测试，不能只允许依赖更高 PHP 版本的 PHPUnit。

| 层级 | 职责 |
| --- | --- |
| HTTP 服务入口 | 创建请求、响应，调用 Dispatcher，负责最终响应提交 |
| HTTP Dispatcher 与 Controller | 匹配路由、保存路由参数、创建控制器，通过 `__hook()` 处理异常与收尾 |
| HTTP-Annotation | 扫描接口与字段，按 `#[Api]` 准入，执行方法检查、前置处理、参数绑定和 action 调用，生成文档 |
| 业务代码 | 决定鉴权、共享状态、响应内容和异常映射 |

### 1.2 责任边界与失败处理

框架只执行显式声明的来源、默认值、输入处理、类型转换和规则。**运行时声明错误在扫描时报告，仅用于文档的结构和资源在生成文档时检查。参数绑定失败统一抛出 `ParamValidateFail`，来源自身抛出的异常原样传播。** 调用方负责 PHP 调用、回调签名、服务配置和资源状态。

| 场景 | 输入或调用 | 组件行为 | 调用方责任 |
| --- | --- | --- | --- |
| 错误声明 | 必填形参缺少 `#[Param]`、互斥来源、未知同级引用 | 可由扫描识别的契约错误抛 `Annotation`，指出声明位置，失败的定义不进入缓存 | 修正声明。PHP 本身拒绝的语法、签名、属性实参由 PHP 报错 |
| 外部参数 | `int $page = 1` 缺键、传 `"abc"`、传 `null` | 缺键补 1，后两者在没有额外输入处理时抛 `ParamValidateFail`。不转成 0、不采用默认值 | 选择是否声明 `treatAsMissing`、`treatAsNull` 和业务规则 |
| 注入参数 | `DI` 或 `CONTEXT` 正常返回，但缺失后无法交付、类型不符或未通过显式校验 | 与其他来源一样抛出 `ParamValidateFail`，保留所属方法、来源、字段路径和原因 | 业务通过 `onException` 决定响应内容和状态码 |
| 额外输入 | 请求多传 `isAdmin` 或客户端伪造同名 DI 字段 | 只绑定声明的来源和字段，未映射键不进入 DTO 或形参。原始请求保持可读 | 鉴权、字段写入白名单及原文签名范围 |
| 解析失败 | JSON 或 XML 损坏、单文件收到数组、上传中断 | 读取到该来源时按参数错误拒绝，不尝试其他格式，不跳过失败节点 | 决定面向客户端的错误内容和状态码 |
| 字段预处理失败 | `preHandler` 参数类型不匹配、内部抛错或违反返回类型 | 在当前字段抛 `ParamValidateFail`，保留异常链。协程取消、超时及退出等控制流程按第 6.1 节原样传播 | 选择能处理预期输入的函数，保证不修改共享输入，按需记录原始异常 |
| 依赖或业务失败 | Context 读取、服务工厂、`initialize()`、前置回调或自定义规则抛出异常 | 保留异常，按调用位置传播，不当作缺键或校验通过，不重试。`Func` 返回 `false` 才表示该规则校验失败 | 保证服务存在、类型正确、回调可调用并处理业务异常 |
| 有状态扩展 | 验证器、跳过条件、`Func`、`PreCall` 或 `preHandler` 持有可变状态 | 同一缓存定义复用其中的对象，框架不按请求克隆、重置或加锁 | 开发者负责隔离请求数据、处理并发访问和释放引用，见第 12.2 节 |
| 非 HTTP 校验 | `SomeDto::validate($data)` | 按属性名执行第 6 节的输入处理和校验，失败抛 `ParamValidateFail`，不执行控制器流程 | 解码报文、映射字段、提供可信的身份和服务对象，执行授权 |
| 直接调用 | 绕过 Dispatcher 调用控制器方法，或用 `new SomeDto($data)` 恢复业务数据 | 不触发 HTTP 绑定和校验。构造 DTO 时仍按第 4.1 节转换类型、恢复嵌套结构并初始化 | 传入按 PHP 属性名组织的业务数据。不同入口都须满足的业务约束和授权由业务层检查 |
| 响应与资源 | 回调已写响应仍放行、流已关闭、文件已保存、跨协程共享对象 | 不探测业务意图，不回滚、重建、重复提交或自动关闭调用方资源 | 选择单一输出方，写入后按需中断，管理对象生命周期 |

注解层不使用 `@` 抑制错误，不修改错误报告级别，不接管应用错误处理器。除已定义的参数解析、预处理、校验和声明错误外，不把 PHP、HTTP、容器或业务异常统一包装成客户端参数错误。在 `__hook` 内发生的错误遵循第 7.4 节。在命令行生成文档或手动预扫描时，错误直接抛给调用方。

**文档生成与在线调试的边界**

- 文档组件只检查读取声明、展开结构、编码数据和生成展示内容所必需的条件。响应字段重名、说明文件不可读或数据无法编码时，直接报告出错位置和原因，不丢弃内容或改用其他格式。
- 示例可以展示缺少必填字段的请求、格式错误的报文，或与声明的响应结构不同的失败结果。组件不校验示例的 HTTP 协议搭配、报文合法性或业务含义，不执行绑定和验证规则，也不根据接口声明补全或改写示例。以原文提供的报文保留原文。
- 在线调试受客户端实际发送能力限制。页面可以展示 Cookie 说明，实际发送哪些 Cookie 由浏览器决定。调试限制不影响文档展示，示例也不改变真实请求的准入、解析与校验规则。

## 2. 控制器与 action

### 2.1 接口声明

```php
#[ApiGroup('用户管理')]
class UserController extends AnnotationController
{
    #[Api(description: '用户列表')]
    #[ApiResponse(UserListResponse::class)]
    public function list(UserListRequest $request): void
    {
    }

    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::JSON,
        description: '创建用户',
    )]
    #[ApiResponse(CreateUserResponse::class, statusCode: 201)]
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

仅注册最终生效且标注 `#[Api]` 的公开、非静态业务方法。`#[Api]` 和 `#[OnRequest]` 共用保留方法检查。以 `__` 开头的方法，以及 HTTP `Controller`、`AnnotationController` 声明的方法（含生命周期钩子和辅助方法）均禁止标注这两种注解。保留名按 PHP 方法名忽略大小写，子类重写或改变可见性也不能解除限制。对最终生效方法上不合规的 `#[Api]`，扫描时抛出 `Annotation`。前置方法的逐层检查见第 7.2 节。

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

未注册的方法直接进入 `actionNotFound($action)`，默认设置 404。跳过两级 `PreCall`、属性注入、参数绑定及两级前置检查，仍由 HTTP 执行一次 `afterAction`。不提供 `allowUnannotatedAction` 开关。未命中控制器时没有控制器钩子，见第 7.4 节。

**接口查找。** 扫描时复用 HTTP 的 `ReflectionCache::getClassReflection($class)`，按具体控制器建立一份以方法声明原名为键的接口表，供分发、绑定和文档共用。外部 action 名区分大小写，`null` 或未命中均按未注册处理。HTTP 默认 `ActionCache` 会排除带必填参数的方法，不能用它预筛选注解接口。只缓存已扫描的定义，不缓存请求路径或未命中的方法名。

#### action 的继承与重写

以具体控制器上最终生效的 PHP 方法为准。只读取该方法的 `#[Api]` 和形参声明，父子声明不合并。第 8 节的响应与示例也只读取最终生效的方法。

| 父类方法 | 子类行为 | 子类接口 |
| --- | --- | --- |
| 已声明 `#[Api]` | 直接继承 | 注册，沿用父类的方法和注解 |
| 已声明 `#[Api]` | 重写并声明 `#[Api]` | 注册，使用子类的完整声明 |
| 已声明 `#[Api]` | 重写但未声明 `#[Api]` | 不注册，访问时进入 `actionNotFound` |
| 普通方法 | 重写并声明 `#[Api]` | 签名符合第 2.3 节时注册 |

重写仍须满足 PHP 签名兼容性及 `final` 限制。直接继承 action 时保留原 `ignoreOnRequest`。重写并重新声明 `#[Api]` 时使用子类的完整配置，省略豁免列表即为空。两种情况都按具体控制器的前置方法表应用豁免并检查有效来源。运行时与文档使用同一份结果。第 7.2 节对 `#[OnRequest]` 有单独的重写约束，遗漏前置注解时扫描失败。

### 2.3 双模式与方法签名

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

- **形参模式**要求每个形参显式声明一个 `#[Param]`。支持 `string`、`int`、`float`、`bool`、`array`、具体 `BackedEnum`、具体请求 DTO 及其可空形式。单个 DTO 读取一个嵌套对象，可与其他字段或同类型的 DTO 并列。数组附加 `#[ListItems]` 可限制列表结构、转换或校验元素，也可逐项构造 DTO。默认值遵循第 2.4 节。
- **直接交付的对象**可与上述形参按任意顺序组合。显式使用 `from: ParamFrom::FILE` 接收单个 `UploadFile`，使用 `DI` 或 `CONTEXT` 接收符合类或接口声明的实例，均可声明为可空。按来源读取、检查类型并执行显式规则，框架不递归构造这些对象。
- **DTO 模式**要求唯一形参为具体、非可空的 `AbstractDto` 子类，不标注 `#[Param]`、`#[ListItems]` 或 XML 字段标记，不提供默认值。形参名不影响读取，根字段由 DTO 属性声明。根 DTO 不能与任何其他形参混用，`ROUTE`、`FILE`、`DI` 和 `CONTEXT` 也不例外。需要同时读取这些来源时可将它们声明为根 DTO 属性，见第 13.2 节的订单更新。
- 两种模式均禁止引用传递、可变参数、联合类型和交叉类型。`?T` 按可空的单一类型处理。

**同一个 DTO 的两种用法。** 以下为同一 POST JSON 接口的两种独立签名，`SettingsDto` 见第 5.1 节。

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

### 2.4 共用一套绑定流程

扫描时将每个 action 和每个生效的前置方法分别整理为一份 `MethodDefinition`。`FieldScanner::fromParameter()` 和 `FieldScanner::fromProperty()` 分别读取普通形参和 DTO 属性，共用单字段检查逻辑，记录 PHP 字段名、字段顺序（形参按签名，DTO 按第 4.5 节的反射结果）、是否有默认值及默认值本身。两种方法共用来源解析逻辑，解析结果只属于当前方法。同一份方法或字段定义会复用其中的规则和回调对象，每次绑定单独准备字段值。扫描与复用见第 12.2 节，运行时只按第 6 节处理当前方法的字段。

**形参顺序。** `#[Api]` 和 `#[OnRequest]` 都应将无默认值的形参放在前面，带默认值的放在后面。这里按 PHP 签名区分，与业务上的 `Required` 无关。以 `ReflectionParameter::isDefaultValueAvailable()` 为准，只有返回 `true` 时才读取 `getDefaultValue()`。例如 `search(#[Param] string $account, #[Param] int $page = 1)` 可以省略页码。若把 `$page = 1` 放在必需的 `$account` 之前，PHP 会将它视为必需参数，框架不解析源码恢复默认值。

**默认值隔离。** 属性先用 `ReflectionProperty::hasDefaultValue()` 判断，仅在返回 `true` 时读取 `getDefaultValue()`。未声明默认值和显式声明 `= null` 保留各自的存在标记。形参和映射属性接受 `null`、标量及递归满足此条件的数组，浮点值须有限。仅在声明为具体 `BackedEnum` 的字段或列表元素位置，另允许目标枚举的成员作为默认值。成员不可变，缓存后无需克隆。扫描发现非法默认值时抛出 `Annotation`，指出方法或 DTO 及字段。缓存的默认值不得包含跨请求共享的可变对象或 PHP 引用。例如 `#[Param] array $options = [new stdClass()]` 含可变对象，扫描失败。合法数组沿用 PHP 的写时复制，无需额外扫描引用或逐次深拷贝。

**扫描时准备默认值。** 扫描器按声明类型检查默认值。列表还须满足第 5.2 节的结构与元素类型要求。复用第 5.4 节的转换逻辑，将转换后的值存入 `FieldDefinition::$defaultValue`，并保留 `hasDefault`。失败时抛 `Annotation`，指出字段，元素错误还要标明下标。只处理静态类型和结构，不读取来源、不构造子 DTO、不执行预处理器或校验规则。

例如 `int $amount = 0` 声明 `Min(1)`，默认值类型合法，扫描通过。HTTP 绑定缺键或调用 `SomeDto::validate([])` 时仍执行 `Min(1)` 并失败。直接构造 DTO 时得到 `0` 且该字段未提交。

形参模式为每个位置提供一个值，包括补入的默认值或 `null`。例如第 2.3 节的 `search` 只传 `q=book`，调用参数为 `[1, 20, 'book']`。DTO 模式按 PHP 属性名组装数据并构造单个对象。没有参数时直接使用 `[]`。三个结果均可按位置展开调用，不按字段名猜测参数位置，也不向 action 追加前置参数。

形参模式在校验时仍区分缺键和显式 `null`，业务方法只接收最终值，没有方法级提交集合。`#[Param] ?SettingsDto $settings = null` 无额外规则时，两种输入都交付 `null`。若交付了 DTO，该实例仍记录自己的子字段。需要区分外层 `settings` 是否提交时，用根 DTO 的 `hasProvided('settings')`，见第 4.4 节。

### 2.5 公开注解与枚举

下列短名以 `EasySwoole\HttpAnnotation` 为根，示例省略命名空间和导入。控制器与方法注解位于 `Attributes`，属性注入位于 `Attributes\Property`，枚举位于 `Enum`。`Param`、`ListItems`、`ParamDoc` 见第 5 节，XML 映射见第 3.5 节，`OnRequest` 见第 7.1 节。第 8 节的 `ApiResponse` 和 `ApiExample` 允许在同一方法重复声明，其余注解在同一位置各限一次。

```php
enum HttpMethod
{
    case GET; case POST; case PUT; case DELETE;
    case HEAD; case PATCH; case OPTIONS;
}

enum ParamFrom
{
    case GET; case POST; case JSON; case XML; case COOKIE; case HEADER;
    case ROUTE; case RAW_POST; case FILE; case DI; case CONTEXT;

    public function allowsMethodDefault(): bool
    {
        return match ($this) {
            self::GET, self::POST, self::COOKIE, self::JSON, self::XML => true,
            default => false,
        };
    }

    public function isExclusive(): bool
    {
        return match ($this) {
            self::ROUTE, self::RAW_POST, self::FILE, self::DI, self::CONTEXT => true,
            default => false,
        };
    }

    public function isInjected(): bool
    {
        return $this === self::DI || $this === self::CONTEXT;
    }

    public function isBodySource(): bool
    {
        return match ($this) {
            self::POST, self::FILE, self::JSON, self::XML, self::RAW_POST => true,
            default => false,
        };
    }

    /** @return list<self> */
    public static function normalize(self|array $input, string $location): array
    {
        $sources = is_array($input) ? array_values($input) : [$input];
        if ($sources === []) {
            throw new Annotation("Empty sources at $location");
        }
        $seen = [];
        foreach ($sources as $source) {
            if (!$source instanceof self) {
                throw new Annotation("Invalid source at $location");
            }
            if (isset($seen[$source->name])) {
                throw new Annotation("Duplicate $source->name at $location");
            }
            $seen[$source->name] = true;
        }
        return $sources;
    }
}

enum ParamType
{
    case STRING; case INT; case FLOAT; case BOOL;
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ApiGroup
{
    public function __construct(
        public string $groupName,
        public string|Text|Markdown|null $description = null,
    ) {}
}

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Api
{
    public function __construct(
        public HttpMethod $allowMethod = HttpMethod::GET,
        public ParamFrom|array|null $paramFrom = null,
        public array $ignoreOnRequest = [],
        public string|Text|Markdown|null $description = null,
        public bool $deprecated = false,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class PreCall
{
    public Closure $call;

    public function __construct(callable $func)
    {
        $this->call = Closure::fromCallable($func);
    }
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Di
{
    public function __construct(public string $key) {}
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Context
{
    public function __construct(public string $key) {}
}
```

`HttpMethod` 按枚举名匹配，`ParamFrom` 的使用范围见第 3.1 节。`ParamType` 用于声明列表元素的转换类型，`ResponseType` 用于描述输出结构。两者的布尔成员均为 `BOOL`。`PreCall` 缓存可调用对象，分发时按第 7.4 节传参。绑定到实例的回调会保留该实例，见第 12.2 节。框架配置注解声明为 `readonly`，继承 `Param`、`OnRequest` 的子类也须遵循 PHP 的只读类约束。回调、处理器及验证器对象的内部状态仍由开发者管理。

#### 业务说明与文档文件

`#[ApiGroup]` 标记具体控制器参与文档生成，并指定分组。`Admin.PayChannel.Wechat` 这样的名称在 HTML 中按 `.` 分层，结构化结果保留原名。未声明分组的控制器仍按 `#[Api]` 正常分发。文档只收录该控制器最终生效的 `#[Api]` 方法，扫描和路径规则见第 12.5 节。

`ApiGroup`、`Api`、`ApiResponse`、`ApiExample` 及其请求和响应示例的 `description` 接受字符串、`Bean\Description\Text` 或 `Bean\Description\Markdown`。`ParamDoc` 与 `ResponseField` 的说明只接受字符串或 `Text`。说明均可省略。`description` 说明用途、单位和业务约定，`deprecated` 标记弃用，均只用于文档。

字符串和 `new Text('说明')` 按纯文本展示。`new Text(__DIR__ . '/intro.txt', isFile: true)` 读取文本文件，`new Markdown(__DIR__ . '/intro.md')` 读取 Markdown 文件，适合放签名说明、完整请求及成功和失败报文。示例见第 8 节。生成文档时才读取文件，文件内容不写回运行时定义。文件不可读时向文档调用方报告路径及声明位置，不影响正常 HTTP 扫描和分发。

## 3. 请求来源

### 3.1 方法默认来源

`Api::paramFrom` 和 `OnRequest::paramFrom` 分别指定当前 action 和前置方法的默认参数来源，均声明为 `ParamFrom|array|null $paramFrom = null`。`null` 表示未指定，可传单个来源或按优先顺序排列的非空来源数组。`Param::from` 可为单个字段完整覆盖默认来源。`Api::allowMethod` 独立限制 HTTP 方法，默认仍为 `HttpMethod::GET`。例如允许 POST 请求读取查询参数，不会同时开放 GET 请求。

`allowMethod` 与 `Request::getMethod()` 精确匹配。HTTP 路由可以把 HEAD 匹配到 GET 路由，但请求方法仍是 HEAD，`#[Api]` 默认的 GET 不接受它。需要处理 HEAD 时显式注册 HEAD 路由和 `allowMethod: HttpMethod::HEAD` 的 action。两者默认读取查询串的规则相同。路由层与注解层拒绝请求的区别见第 7.4 节。

扫描时，`Api`、`OnRequest` 的 `paramFrom` 和 `Param::from` 都在有声明时调用 `ParamFrom::normalize()`。单个来源转为单元素列表，数组按 PHP 遍历顺序取值并从 0 重新编号，键不表示优先级。`null` 表示未声明。空数组、重复来源和非 `ParamFrom` 元素均报 `Annotation`。PHP 自身拒绝的参数类型仍按 PHP 的规则处理。

`ControllerSchema` 按下表检查方法默认来源，即使所有字段都另有来源也检查该声明。`FieldScanner` 把规范化后的显式来源传给 `FieldDefinition`。字段定义按同一约定检查显式来源或继承值。候选来源不合法或混用独占来源时抛出 `Annotation`，指出声明位置及冲突来源。具体分工见第 12.2 节。

| 来源 | 方法默认来源 | 仅 `Param` | `Param` 加 `ListItems` |
| --- | --- | --- | --- |
| `GET`、`POST`、`JSON`、`XML` | 允许 | 可组合 | 可组合 |
| `COOKIE` | 允许 | 可组合 | 禁止 |
| `HEADER` | 禁止 | 可组合 | 禁止 |
| `ROUTE`、`RAW_POST`、`DI`、`CONTEXT` | 禁止 | 独占 | 禁止 |
| `FILE` | 禁止 | 独占，普通形参或根 DTO 的单文件属性 | 禁止 |

独占限制仅针对同一字段。上传接口可以分别声明表单字段和文件字段。禁止同一字段在请求数据与注入值之间回退，例如 `from: [ParamFrom::GET, ParamFrom::CONTEXT]`。

例如方法默认来源为 `[GET, COOKIE]` 时，根 DTO 的 `#[Param] #[ListItems] public array $ids;` 因继承 `COOKIE` 在扫描时失败。改用 `#[Param(from: ParamFrom::GET)] #[ListItems]` 即可。嵌套字段只从当前对象取值，见第 3.3 节。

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

两个接口可以复用同一个 DTO，分别读取 JSON 和表单。默认来源只作用于当前方法，不回写共享的 DTO 字段定义。

#### 使用 PHP 常量复用来源

多个方法采用相同的读取顺序时，可以在业务基类中定义常量，由每个 action 或前置方法显式选用。`ApiGroup` 不提供默认参数来源。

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

下表适用于 action 和前置方法的 `#[Param]` 形参及根 DTO 顶层字段。各方法独立解析，前置方法不能借用 action 或其他前置方法的默认来源，也不根据请求的 HTTP 方法推断来源。

| 条件 | 行为 |
| --- | --- |
| 字段显式声明 `from` | 只使用字段声明的来源，完整替换方法默认列表 |
| 字段未声明 `from`，当前方法指定 `paramFrom` | 继承当前方法的默认列表 |
| 两处均未指定，当前为 GET 或 HEAD action | 默认读取 `ParamFrom::GET` |
| 两处均未指定，当前为其他 action 或任意前置方法 | 扫描时报告该字段缺少来源 |
| 方法无参数或所有字段均显式指定来源 | 可以省略 `paramFrom` |

按上表为每个字段确定最终来源。每个字段独立按声明顺序查找可组合来源，**首个存在对应读取位置的来源即命中**。仅当对应键或 XML 位置不存在时才尝试下一来源。显式 `null` 也算命中。选定来源后才执行第 6.1 节的字段预处理。即使预处理失败、命中 `treatAsMissing`、`treatAsNull` 或转换失败，也不回退。

例如 POST 表单中 `password=`，查询参数中 `password=abc`。若字段配置 `treatAsMissing: ['']`，空串按缺失处理，不读取查询参数中的 `abc`。数组来源用 `array_key_exists()` 区分缺键和显式 `null`。

**原始值**指选中来源经 HTTP 或对应正文解析器解码后实际取得的字段值。框架无法还原客户端序列化前的类型或意图。表单的 `proxyId=` 是空字符串，JSON 的 `{"proxyId":null}` 是显式 `null`。字符串 `"null"` 不自动转换为空值。未配置 `preHandler` 时直接用原始值匹配空值策略，配置后按第 6.1 节使用处理结果。第 9.2 节给出解除代理关联的例子。

#### 各来源的读取方式

| 来源 | 读取方式与命中条件 |
| --- | --- |
| `GET`、`POST`、`COOKIE` | 分别从 `getQueryParams()`、`getParsedBody()`、`getCookieParams()` 按键查找。不要用 `getRequestParam()` 合并来源，它固定优先读取表单 |
| `HEADER` | 调用 `getHeader($key)`，名称忽略大小写。空列表表示缺失，否则取第一个值，首值为空串也命中。不调用 `getHeaderLine()` 拼接多值 |
| `ROUTE` | 只从 `getRouteParams()` 按键查找，保留路由捕获值，按普通字段转换与校验。缺键不查查询串、表单或 Context |
| `JSON` | 首次实际读取时解析正文，按键取值，保留第 5.3 节要求的容器形态 |
| `XML` | 首次实际读取时解析正文，按第 3.5 节从根元素读取。节点或属性存在即命中，空值不回退 |
| `FILE` | 通过 `getUploadedFile($key)` 取得上传值，区分未上传与上传失败，见第 3.3 节 |
| `RAW_POST` | 用 `(string) $request->getBody()` 读取 HTTP 提供的完整正文，不按键查找。空正文命中 `''`，读取异常向上传播 |
| `DI`、`CONTEXT` | 绑定当前方法时分别读取 `Di`、`ContextManager`。仅 `null` 表示缺失，`false`、`0` 和 `''` 均命中 |

`DI`、`CONTEXT` 返回 `null` 时仍按第 6 节处理缺键、默认值和校验。若读取过程本身抛出异常，立即停止绑定，不补默认值，也不改写异常。这里约定的是方法参数和 DTO 字段，控制器属性注入的时机见第 7.5 节。

#### 同一请求的请求体来源

扫描时先应用接口豁免，再汇总 action 和生效前置方法中各字段的有效候选来源。被字段完整覆盖的默认值不参与汇总，尚未命中的备选来源仍参与。GET、HEAD 禁止使用任何请求体来源。其他 HTTP 方法在同一次请求中最多使用一种结构化解析方式，冲突时扫描抛出 `Annotation`。框架不根据 `Content-Type` 猜测来源。

| 解析方式 | 来源 | 约束 |
| --- | --- | --- |
| 表单 | `POST`、`FILE` | 可以分别读取同一多段表单的普通字段和文件 |
| JSON | `JSON` | 不与表单或 XML 共用 |
| XML | `XML` | 不与表单或 JSON 共用 |

查询串、路由参数、请求头和 Cookie 不占用请求体解析方式。例如 POST 接口允许按 `[GET, JSON]` 取值。即使某次请求已从查询串命中，扫描时仍要计入候选的 JSON 来源。

`RAW_POST` 独占当前字段，不触发结构化解析。它可与其他字段的 JSON、XML 或普通 POST 表单共用一份正文，仍受上表限制。**同一接口的有效来源同时含 `RAW_POST` 和 `FILE` 时扫描失败**，包括前置方法和 action 分别声明两者的情况。

Swoole 可能将 multipart 附件提前落盘并改写正文。即使接口只声明 `POST` 与 `RAW_POST`，收到 multipart 时也只能取得 HTTP 提供的正文，不能保证与客户端发送的字节一致。框架不读取临时文件或重组字段还原报文。依赖逐字节验签的接口应限定可保证原文的请求格式。

#### 解析结果的作用域

HTTP 的默认正文流按需创建。`RAW_POST` 使用流的完整字符串，`getContents()` 只读取当前位置之后的内容。注解组件不再单独缓存原始正文。业务若显式绑定自定义流，须保证能按约定读取完整内容。

在一次 `__executeAction()` 内，所有生效前置方法和 action 共用局部解析状态。注解绑定只在首次实际读取 JSON 或 XML 时解码，同一来源后续复用解析结果，不共享各方法的转换值、DTO 或校验结果。不要用 HTTP 的 `Controller::json()` 绑定字段，它会把非法 JSON、空对象和空列表都返回为 `[]`。解析状态随本次调用结束释放，不写入静态缓存、单例或协程 Context。解码次数只统计注解绑定内部。业务自行解析原文或调用 `$this->json()` 会独立解码，见第 7.1 节。

### 3.3 混合来源

#### 路由参数与查询参数

HTTP 路由负责选择控制器和写入捕获值。注解只读取捕获结果。下面的路由和控制器处于同一个 Dispatcher 命名空间。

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

`GET /users/100?id=200` 交付整数 `100` 和 `200`。两个字段的外部键都为 `id`，来源不同，可同时声明。若允许直接按控制器路径访问，`GET /user/detail?id=200` 缺少必填的 `ROUTE.id`，绑定失败。DTO 顶层属性和前置方法同样可显式使用 `ROUTE`，遵循第 6 节的提交状态、原始输入处理和同级引用规则。

`ROUTE` 直接使用路由交付的捕获值，不再执行 URL 解码。若把上例的数字路由改为 `/users/{id}` 并用 `string` 接收，按当前 HTTP 组件的路径处理，`A%2BB` 交付 `A+B`，`A%252FB` 交付字面量 `A%2FB`。`A%2FB` 中的编码斜杠在匹配前已成为路径分隔符，不能作为普通 `{id}` 的一部分。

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

HTTP 绑定时，action 和前置方法各自的默认来源只传给普通形参或根 DTO 的顶层字段。根 DTO 从父类或 Trait 取得的属性仍在顶层。`#[Param]` 形参和 DTO 属性上的嵌套对象都只从该字段命中的对象读取子字段，列表元素只读本项。若子字段显式声明 `from`，扫描该嵌套用法时抛出 `Annotation` 并指出字段路径。同一个类用作顶层请求 DTO 时仍可显式指定来源。扫描每个 HTTP 入口时均须检查 DTO 的当前用途，即使命中了类声明缓存。复用示例见第 4.5 节，检查职责见第 12.2 节。

嵌套层保留父级来源用于错误定位、XML 映射和文档展示，不再对每个子字段应用顶层读取限制。例如 `#[Param(from: ParamFrom::HEADER, key: 'X-Filter', preHandler: 'json_decode')] FilterDto $filter` 只读取一个请求头。解码后按原键区分 `token` 和 `Token`，子字段 `ids` 可使用 `#[ListItems(ParamType::INT)]`。直接从 HEADER 读取列表仍是非法声明。

#### 表单与文件上传

单文件可以直接标注在形参上。以下方法放在 `AnnotationController` 子类中，`Upload` 是 `EasySwoole\Http\Message\UploadFile` 的 PHP 导入别名，`FileService` 和 `LoginUser` 由业务提供。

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
        #[Param(from: ParamFrom::DI, key: 'fileService')] FileService $service,
        #[Param(from: ParamFrom::CONTEXT, key: 'loginUser')] LoginUser $user,
        #[Param(from: ParamFrom::FILE, key: 'cover')] ?Upload $file = null,
    ): void {
        $service->update($user, $title, $file);
    }
}
```

`create` 读取上传键 `file`。`update` 只从表单读取 `title`，服务和用户由各自来源提供。未选择 `cover` 时交付 `null`，部分上传仍失败。两个方法都不需要请求 DTO。文档展示上传控件和表单字段，隐藏 DI 与 Context 形参。

若需要记录哪些字段已提交，可将文件与表单字段放入同一个根 DTO。

```php
class UploadController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
    public function upload(UploadRequest $request): void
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

`Param` 移除 `name`，增加可选的 `?string $key = null`。下文的 PHP 字段名指形参模式的形参名或 DTO 模式的属性名。仅当来源中的键与字段名不一致时才指定 `key`。

| 使用场景 | 使用的名称 |
| --- | --- |
| HTTP 按键读取来源、展示请求文档、生成请求参数错误路径 | `$key`，省略时取 PHP 字段名。XML 属性与文本按第 3.5 节定位 |
| 内部字段索引、跨字段校验 | PHP 字段名 |
| `new SomeDto($data)`、`SomeDto::validate($data)` 及其错误路径、DTO 赋值与属性访问 | 每一层只使用 PHP 属性名 |
| `toArray()` 的输出键、`only`、`except` 和 `hasProvided()` | PHP 属性名 |

**HTTP 按映射取值，业务数组按属性名取值。** HTTP 按键读取时，显式声明 `key` 就只查该外部键，省略时才使用 PHP 字段名。多来源按第 3.2 节依次查找。XML 属性按该键查属性，`XmlText` 直接读当前元素的文本。业务数组校验与直接构造只查 PHP 属性名。根 DTO、嵌套 DTO 和列表元素都遵守各自入口的约定。各入口都不回退到另一种键名，不转换命名风格，也不把点号解释成路径。

例如 `#[Param(key: 'channel_id')] public ?int $channelId = 1;` 没有额外输入处理或校验。下表用相同的键值分别表示 JSON 对象和业务数组，结果依次列出属性值与 `hasProvided('channelId')`。

| 输入 | HTTP 绑定 | 直接 `new` 或 `SomeDto::validate($data)` |
| --- | --- | --- |
| `{"channel_id":7}` | `7`，已提交 | `1`，未提交 |
| `{"channelId":8}` | `1`，未提交 | `8`，已提交 |
| `{"channel_id":7,"channelId":8}` | `7`，已提交 | `8`，已提交 |
| `{"channel_id":null,"channelId":8}` | `null`，已提交 | `8`，已提交 |
| `{"channel_id":7,"channelId":null}` | `7`，已提交 | `null`，已提交 |

例如 JSON `{"user.name":"A"}` 用 `key: 'user.name'` 按字面读取。查询串或表单 `user.name=A` 若经 HTTP 层解析为 `['user_name' => 'A']`，则读取 `user_name`。表单 `user[name]=A` 解析为嵌套数组时，用 `user` 对象下的 `name` 属性接收，见第 9.1 节。

**字段路径。** 读取和调试组装都保留逐层的键与列表下标。生成错误路径或文档展示路径时，普通键用点连接，列表下标用 `[0]`。空键或包含 `.`、`[`、`]` 的字面键用方括号包住 JSON 字符串，直接接在父路径后，字符串内的引号等按 JSON 转义。路径只用于展示和定位，不能反向解析为取值指令。

例如 `{"user.name":"A","user":{"name":"B"}}` 中，两个字段的路径分别为 `["user.name"]` 和 `user.name`。列表中某项的字面键 `product.id` 显示为 `items[0]["product.id"]`。

`HEADER`、`ROUTE`、`FILE`、`DI` 和 `CONTEXT` 也可指定读取键，例如 `#[Param(from: ParamFrom::DI, key: 'user.service')]`。`RAW_POST` 始终读取 HTTP 提供的完整正文，不按键提取内容。

#### 同层重复映射

同一方法的形参或同一 DTO 层中，两个字段的有效来源有交集且在该来源读取相同位置时，扫描抛出 `Annotation`，指出冲突字段、位置和来源。按字段覆盖后的候选来源逐个检查，嵌套对象和列表元素继承所属对象的来源。一般按外部键精确查重，HTTP 请求头忽略大小写。`RAW_POST` 不参与按键查重。XML 按第 3.5 节区分直接子元素、属性和当前节点文本。包装列表占用外层元素名。

| 两个字段的读取方式 | 结果 |
| --- | --- |
| `userId` 和 `operatorId` 都读取 JSON 的 `user_id` | 拒绝 |
| 一个读取查询串的 `id`，另一个读取请求头的 `id` | 允许，来源不同 |
| 一个继承 `[GET, POST]` 的 `id`，另一个指定 `POST` 的 `id` | 拒绝，表单来源重叠 |
| `billing.id` 与 `shipping.id` | 允许，属于不同 DTO 层级实例 |
| 前置方法和 action 分别读取 JSON 的 `id` | 允许，方法独立绑定，不跨方法查重 |

**HTTP 错误定位。** 保留按外部键构成的字段路径。同一路径在多个来源或方法中出现时，错误信息还应能区分来源和所属方法。例如查询串和请求头的 `id` 分别显示为 `GET.id`、`HEADER.id`，前置方法和 action 同读 `JSON.id` 时标明失败的方法。多来源均缺键时，默认消息按声明顺序列出候选来源。自定义消息原样使用，业务按第 6.2 节查询所属方法和来源。来源和方法只用于定位，不改变实际读取键或同级引用名。

XML 属性用 `@` 标记，当前节点文本用 `#text` 标记，例如 `merchant.@id`、`amount.#text`、`products[0].@id`。列表以字段的外部键加下标定位，包装内的元素名不再额外占一层。`@`、`#text` 是 XML 位置的显示方式，不是 `key` 表达式。只有确定来源为 XML 时才使用这两种标记。多来源全部缺键时，各层统一用普通外部键，省略 `key` 的字段用 PHP 字段名。

#### 外部键与同级引用示例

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

HTTP 退货请求未提交原因或提交 `null`，失败规则为 `Required`，提交空串时为 `NotEmpty`。两者都定位到 `return-reason`。其他订单类型不执行这两条规则。若第一项缺少商品编号，HTTP 错误路径为 `line-items[0].product-id`。文档中的条件说明使用客户提交的 `order_type`。跨字段规则只能引用同级 PHP 属性名，写成 `field: 'order_type'` 属于声明错误。引用范围见第 6.5 节。

### 3.5 XML 字段映射

`ParamFrom::XML` 用于常规业务报文。默认从根元素的**直接子元素**按外部键取值，名称区分大小写，不校验根名，不把根名计入字段路径。嵌套 DTO 在对应子元素上重复此约定，不查找任意深度的同名节点。`<order/>` 是合法的空根，未出现的子字段按缺键处理。仅含文本的根可由 `XmlText` 读取。按子元素映射时，根中只有非空白文本或存在混合内容均报 `parse.xml`。空正文同样报 `parse.xml`。

#### 三个可选的映射注解

以下注解位于 `Attributes\Xml`，仅补充 `Param` 的读取方式，不指定来源。普通子元素无需额外标注。前置方法可以用 `#[OnRequest(paramFrom: ParamFrom::XML)]` 指定顶层来源，嵌套字段仍不允许另设 `from`。

```php
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final readonly class XmlAttribute {}

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final readonly class XmlText {}

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final readonly class XmlItem
{
    public function __construct(public string $name) {}
}
```

| 声明 | 在当前元素上读取 | 例子 |
| --- | --- | --- |
| `#[Param]` | 至多一个同名直接子元素，`key` 省略时用 PHP 字段名 | `<orderNo>001</orderNo>` 读到 `'001'` |
| `#[Param(key: 'id')] #[XmlAttribute]` | 当前元素的属性，未声明属性为缺键，属性值为空时命中 `''` | `<merchant id="7"/>` 读到 `'7'` |
| `#[Param] #[XmlText]` | 当前元素自身的文本及 CDATA，按文档顺序拼接，不含后代文本 | `<amount currency="CNY">19.90</amount>` 读到 `'19.90'` |
| `#[Param(key: 'id')] #[ListItems]` | 直接子元素中全部 `id`，按出现顺序组成列表。没有匹配项为缺键，仅一项也保留列表 | `<id>7</id>` 读到 `['7']` |
| `#[Param] #[ListItems] #[XmlItem('id')] public array $ids;` | `ids` 为唯一的包装元素，只读取其直接子元素 `id` | `<ids><id>7</id></ids>` 读到 `['7']` |

字段标记只在实际使用 XML 时生效。JSON 等其他 HTTP 来源仍按第 3.4 节的外部键读取。`new` 与 `validate()` 各层都用 PHP 属性名。`XmlItem` 的名称只指定包装内的元素名，不改变字段名、元素类型或同级引用。

**扫描约束。** 违反以下约定时抛出 `Annotation`。

- 一个字段最多附加一个 XML 标记，不能单独使用。`XmlAttribute`、`XmlText` 只修饰标量 `Param`（含具体 `BackedEnum` 及可空类型）。`XmlAttribute` 沿用 `key`，`XmlText` 读取自身，不允许指定 `key`。
- `XmlItem` 可用于 action、前置方法的普通形参及 DTO 属性，须同时声明 `Param` 和 `ListItems`，名称必须是非空、无命名空间的元素名，不支持路径表达式。其余元素配置仍遵守第 5.2 节。
- 对实际使用 XML 的每一层，属性可与子元素或文本共存。同层最多一个 `XmlText`，且不能同时映射 XML 子元素。其他来源的字段不占用 XML 位置。按方法独立检查，属性与同名子元素是不同位置。

#### 普通形参与嵌套 DTO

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

订单示例同时包含嵌套金额、商品属性和包装列表。PHP 示例省略导入，命名空间见第 2.5 节。

```xml
<order>
    <orderNo><![CDATA[001]]></orderNo>
    <amount currency="CNY">19.90</amount>
    <products count="1">
        <product id="7"><quantity>2</quantity></product>
    </products>
</order>
```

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
    public function create(OrderInput $order): void
    {
        $this->writeJson(200, $order->toArray());
    }
}
```

`$order->orderNo` 保留前导零，`$order->amount->value` 为 `'19.90'`，`$order->products[0]->productId` 和 `quantity` 分别为整数 `7`、`2`。`products` 的 `count` 不进入 DTO，列表长度由实际的 `product` 节点数决定。将接口来源换成 JSON，以下报文交付相同的字段值。业务数组则用 `productId` 代替 `id`。

```json
{"orderNo":"001","amount":{"currency":"CNY","value":"19.90"},"products":[{"id":7,"quantity":2}]}
```

#### 空节点、空列表与提交状态

下面列出第 6.1 节第 1 步获得的输入。`<x/>` 与 `<x></x>` 等价，实际出现的节点先算命中。对象以 `stdClass` 保留形态，列表为连续 PHP 数组。标量先读取字符串，不自动裁剪、转换或推断 `null`。

| 字段与 XML | 交给后续输入处理的值 | 无额外输入处理时的结果 |
| --- | --- | --- |
| 标量 `<x/>`、`<x>  </x>`、`<x>0</x>` | `''`、两个空格、`'0'` | `string` 原样保留。`?int` 收到 `''` 仍报 `type.int`，若要清空可用 `treatAsNull: ['']` |
| 不含 `XmlText` 的嵌套 DTO，`<x/>` 或只有格式化空白 | 空对象 | 即使可空也创建实例，父层已提交。子字段按缺键执行默认值与规则 |
| 含 `XmlText` 的 DTO，`<x/>` | 含文本字段 `''` 的对象 | 文本字段已提交。缺少属性仍按缺键处理。纯空格文本原样保留 |
| 普通 `#[Param] array`，`<x><enabled>1</enabled></x>` | 对象结构 | 交付 `['enabled' => '1']`，不推断子字段类型。空节点交付空关联数据，`containerType()` 为 `'object'` |
| 无包装的 `#[Param(key: 'id')] #[ListItems]`，没有 `id` | 缺键 | 使用默认值或按第 6.2 节检查交付，未提交 |
| 无包装的 `<id/>` 或有包装的 `<ids><id/></ids>` | 单元素列表。普通元素为 `['']`，对象元素为 `[{}]`（有 `XmlText` 时同上） | 标量整数在第 0 项转换失败。对象元素仍执行子字段规则 |
| `XmlItem('id')` 对应的 `<ids/>` 或仅有格式化空白 | `[]` | 已提交空列表，可清空关联。缺少整个包装节点才是缺键 |

**自动创建不生成 XML 节点。** 上例缺少 `amount` 时，按第 5.1 节保留子 DTO 的完整字段定义，用空输入数组 `[]` 绑定子层，`value` 用默认值 `'0.00'`。父层 `amount` 与子层 `value` 均未提交。提交 `<amount/>` 时，`value` 的输入为 `''`，在 `amount.#text` 报 `Decimal` 失败。若移除该规则，父层 `amount` 与子层 `value` 均已提交。显式的 `treatAsMissing`、`treatAsNull` 和 `preHandler` 仍按第 6.1 节生效。

#### 结构错误与复杂协议

- 普通字段或包装元素出现多次时拒绝，不能只取第一项或最后一项。普通 `array` 只接收按唯一子元素名组织的关联数据，逐层保留叶子文本，不把重复键自动合并为列表。需要属性、文本与子字段约束时显式声明 DTO。
- `XmlItem` 忽略包装元素自身的普通属性，不用 `count` 等属性推断或核对数量。元素 DTO 仍可通过 `XmlAttribute` 读取每一项的属性。包装内只能出现声明的直接子元素及格式化空白。名称不符、混入其他子元素或非空文本报 `type.list`，不可当作空列表。一般 DTO 仍忽略额外的普通字段。
- 同一元素含非空白文本和子元素属于不支持的混合内容。标量不拼接后代文本。没有 `XmlText` 的对象不把纯文本当成空对象。错误定位见第 6.2 节。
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

## 4. 请求 DTO 与数组导出

**顶层请求 DTO、嵌套请求 DTO 和 `ListItems::$type` 指定的 DTO 均须直接或间接继承 `EasySwoole\HttpAnnotation\Bean\AbstractDto`。** 该基类独立实现 `JsonSerializable`，不继承 `SplBean`。扫描时拒绝不合规的声明并指出接口或字段路径。

该约束适用于框架需要构造的请求 DTO。`FILE`、`DI`、`CONTEXT` 直接提供的文件、服务等对象沿用各自类型。响应文档类的约束保持不变，见第 8 节。

- 每个需要构造的请求 DTO 都必须是 `AbstractDto` 的非抽象子类。按第 4.5 节取得最终生效的属性后，至少有一个映射字段。只继承父类字段或只使用 Trait 提供的字段也可以。
- 映射属性必须公开、非静态、具有受支持的 PHP 类型且可公开写入。扫描时拒绝 `readonly`、PHP 8.4 起的 `private(set)`、`protected(set)` 及任何带属性钩子（Property Hooks）的映射属性，避免读写时改变已校验的值。
- 只按 `#[Param]` 识别映射字段，`#[ListItems]` 只补充元素声明。HTTP 绑定、业务数组校验和直接构造共用字段定义与类型转换，不解析 SPL 的转换注解。未映射的辅助属性由业务维护。
- 支持可空字段，如 `?string`、`?OrderStatus`、`?AddressDto`、`?array`。不为 `array|int` 等联合类型或交叉类型推断转换策略。
- 字段以 PHP 属性名标识，外部读取键遵循第 3.4 节。
- 映射属性的默认值遵循第 2.4 节，仅在字段有效缺失时使用。

**循环引用。** 首次读取 DTO 定义时（包括直接构造），沿嵌套 DTO 属性和 列表元素 DTO 展开。若同一个类在当前展开路径中再次出现，抛出 `Annotation` 并指出循环路径。可空属性和列表同样适用。只检查当前路径，退出该层后可再次使用同一个类。

| 请求 DTO 的字段关系 | 扫描结果 |
| --- | --- |
| `DepartmentDto::$parent` 的类型为 `?DepartmentDto` | 拒绝直接循环 |
| `OrderDto::$items` 的元素为 `ItemDto`，其 `$order` 又指向 `OrderDto` | 拒绝间接循环，指出 `OrderDto.items[].order` |
| `OrderDto::$shippingAddress` 和 `$billingAddress` 均为 `AddressDto` | 允许，两个字段分别绑定 |

该检查仅沿框架构造的请求 DTO 展开，不遍历注入的服务对象，也不改变响应文档的处理方式。

### 4.1 构造与初始化

`AbstractDto` 统一使用构造器 `final public function __construct(array $data = [])`。根 DTO、嵌套 DTO 和列表元素都用 `new $class($data)`。子类不能重写构造器。业务调用 `new PageRequest()` 等价于 `new PageRequest([])`，所有字段按缺键处理，仍须满足下表的初始化要求。

| 入口 | 如何得到字段值 | 哪些字段算本层已提交 |
| --- | --- | --- |
| HTTP 绑定 | `ArgumentBinder` 按第 3.4 节的外部键取值，按第 6.1 节完成预处理、转换、校验和递归绑定。构造器直接使用交付值 | 采用绑定时的 `!fieldMissing`，包括显式清空。补入默认值或创建子对象不改变原状态 |
| `SomeDto::validate($data)` | `ArgumentBinder` 各层按 PHP 属性名取值，复用第 6.1 节的预处理、转换、规则和递归绑定，成功后返回已初始化的 DTO | 同 HTTP 绑定，按输入处理后的有效缺失状态登记 |
| 业务代码 `new SomeDto($data)` | 各层只按 PHP 属性名读取映射字段，忽略其他键。按下表恢复类型与结构 | 用 `array_key_exists($name, $data)` 判断。显式 `null`、`0`、`false`、空数组及与默认值相同的输入均算提供过 |

#### 非 HTTP 业务数组校验

`final public static function validate(array $data, array $messages = []): static` 接收一份已解码的字段表，成功返回调用类的实例，输入失败直接抛 `ParamValidateFail`。业务可在队列消费、RPC 或逐行导入时使用，调用见第 13.7 节。无需创建请求、控制器或容器。可按第 6.2 节为本次调用传入消息模板，省略或传 `[]` 时沿用默认行为。

- 仅按当前层 PHP 属性名读值，使用 `array_key_exists` 区分缺键和显式 `null`。忽略额外键，不读取 `from` 指定的来源或 `key` 别名，不查找 DI、Context 或上传记录。调用方负责数据来源及权限。
- 标量和有值枚举统一按第 5.4 节转换。直接交付的服务、文件等对象由调用方提供兼容实例，按声明类型和显式规则检查，不从数组构造服务。显式 `from` 仍须与字段类型和预处理器兼容。无需解析方法默认来源、查重 HTTP 外部键或检查 HTTP 嵌套位置，见第 12.2 节。
- 嵌套 DTO 和 DTO 列表元素递归校验对象数据，空数组的语义见第 6.6 节。拒绝用已有 DTO 实例替代待校验的子数据，即使类型完全相同也不复用或自动导出。缺键时自动创建的子对象同样执行子字段规则。

#### 直接构造与恢复

**业务数组恢复。** 从数据库、队列或 Service 取得可信业务数组后可直接构造 DTO。调用方无需指定来源、字段定义或提交集合。构造过程不读取请求、DI 或 Context，不解析外部别名，不执行 `preHandler`、`treatAsMissing`、`treatAsNull`、`Param::$validate` 或 `ListItems::$validate`。业务负责将数据库列名映射为 PHP 属性名，将 JSON 文本解码为数组。

| 业务数组中的字段 | 恢复行为 |
| --- | --- |
| 缺键且声明了默认值 | 直接取扫描时已准备好的默认值，不重复转换，不登记为提交 |
| 缺键且没有默认值 | 可空属性显式赋 `null`。非可空嵌套 DTO 递归用 `[]` 构造。其余非可空字段缺失则失败，包括数组和列表 |
| 显式 `null` | 可空属性赋 `null`，非可空属性失败。不补默认值，不自动创建对象 |
| 标量、具体 `BackedEnum`、普通数组 | 标量和枚举按第 5.4 节转换。普通数组只检查数组类型，保留内容 |
| 嵌套 DTO | 用关联数组递归构造，允许 `[]` 表示空对象。传入实例时仅接受与声明的具体类完全一致的对象 |
| `ListItems` | 必须是从 0 开始的连续列表。标量和枚举列表逐项转换，DTO 列表逐项按嵌套 DTO 恢复。两者均拒绝 `null` 元素。未指定元素类型时保留原值 |
| 直接交付的文件、服务等对象 | 由调用方提供符合声明的实例，不从数组创建服务或查找容器 |

这里的 `[]` 由业务属性声明区分空对象与空列表。HTTP 输入仍按第 6.6 节区分对象与列表。缺键后仍无法赋值、结构不符或转换失败时直接抛出 `InvalidArgumentException`，PHP 自身的类型错误原样传播，不包装成 `ParamValidateFail`。声明错误仍按第 1.2 节处理。

**直接恢复的错误位置。** 消息使用 `当前 DTO 完整类名.PHP 属性名 (错误键)`。当前字段的列表元素出错时，在属性名后追加原下标，含 `[0]`。列表本身结构错误时不加下标。进入子 DTO 后由该 DTO 定位自身字段，父层不追加路径。HTTP 和 `validate()` 仍按第 6.2 节报告完整路径。

**直接构造时复用已有实例。** 嵌套 DTO 属性和 DTO 列表元素共用同一条判断。传入对象时要求 `$value::class === $class`，其中 `$class` 为声明的具体类。子类可能新增或取消映射，按父类恢复时会丢失这些差异，因此传子类或其他类型实例抛 `InvalidArgumentException`。仍可继承 DTO 并直接声明使用该子类。文件和服务等直接交付的对象按 PHP 声明类型接收，允许兼容的子类或接口实现。

数组恢复和缺键自动创建各自产生独立实例。传入已有实例时保留对象身份和原提交记录，不克隆、不再次调用 `initialize()`。若两个父对象复用同一个子实例，修改该实例会对双方可见。父层只记录自己是否收到这个键。

**初始化顺序。** 每个新实例按映射定义写入所有属性，保存本层私有只读提交集合，最后调用一次 `initialize()`。此时可读取子对象、全部映射属性和本层 `hasProvided()`，用于计算派生数据。业务不得修改或 `unset` 映射属性。框架不保留快照，回调异常按第 1.2 节原样传播。实现见第 12.4 节。

`initialize()` 只表示当前实例已就绪。后续兄弟字段或列表元素仍可能失败，已执行的初始化不会回滚。建议只在此计算派生属性，写库、发消息等依赖整次请求成功的操作留给 action 或 Service。

```php
class PageRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    public int $offset;
    public bool $pageProvided;

    protected function initialize(): void
    {
        $this->offset = ($this->page - 1) * 10;
        $this->pageProvided = $this->hasProvided('page');
    }
}
```

| 查询参数 | `page` | `offset` | `pageProvided` | `toArray()` | `toArray(AbstractDto::FILTER_PROVIDED)` |
| --- | --- | --- | --- | --- | --- |
| 缺键 | 1 | 0 | false | `['page' => 1]` | `[]` |
| `page=1` | 1 | 0 | true | `['page' => 1]` | `['page' => 1]` |
| `page=3&offset=999` | 3 | 20 | true | `['page' => 3]` | `['page' => 3]` |

`offset` 和 `pageProvided` 均未映射，外部输入和业务数组都不能覆盖它们，两者也不进入 JSON。`new PageRequest(['page' => '3', 'offset' => 999])` 得到相同的页码和偏移量。`new PageRequest(['page' => '0'])` 可以恢复整数 `0`，HTTP 请求 `page=0` 则会被 `Min(1)` 拒绝。

#### 从业务数组恢复嵌套 DTO

例如读取商户配置后，将已整理的数组交给 DTO。Service 可以直接使用 `$dto->primary->enabled`，也可以只导出其中一个通道。

```php
class ChannelConfig extends AbstractDto
{
    #[Param]
    public bool $enabled = true;

    #[Param(validate: [
        new WhenFieldIn(field: 'enabled', values: [true], then: [new Min(0)]),
    ])]
    public float $weight = 1.0;
}

class MerchantConfig extends AbstractDto
{
    #[Param(key: 'merchant_id', validate: [new Min(1)])]
    public int $merchantId;

    #[Param(preHandler: 'trim', treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = '默认备注';

    #[Param]
    public ChannelConfig $primary;

    /** @var ChannelConfig[] */
    #[Param]
    #[ListItems(ChannelConfig::class)]
    public array $backups = [];

    #[Param]
    #[ListItems(type: ParamType::INT)]
    public array $roleIds = ['1', '2'];
}

$data = [
    'merchantId' => '42',
    'remark' => null,
    'primary' => ['enabled' => 'false'],
    'backups' => [['weight' => '0.25']],
];
$dto = new MerchantConfig($data);

$dto->merchantId;                           // 42
$dto->primary->enabled;                     // false
$dto->backups[0]->weight;                   // 0.25
$dto->primary->toArray();                   // ['enabled' => false, 'weight' => 1.0]
$dto->primary->hasProvided('weight');       // false
$dto->hasProvided('remark');                // true
$dto->hasProvided('roleIds');               // false
$dto->toArray();
// ['merchantId' => 42, 'remark' => null,
//  'primary' => ['enabled' => false, 'weight' => 1.0],
//  'backups' => [['enabled' => true, 'weight' => 0.25]], 'roleIds' => [1, 2]]
```

只传 `['merchantId' => '42']` 时，`primary` 自动创建，`$dto->hasProvided('primary')` 为 `false`。再传 `'primary' => []`，得到相同的子属性值，父层改为 `true`。两次 `$dto->primary->toArray(AbstractDto::FILTER_PROVIDED)` 都是 `[]`。

同一份 `$data` 也可调用 `$checked = MerchantConfig::validate($data)`。此时 `remark` 的显式 `null` 命中 `treatAsMissing`，得到 `'默认备注'` 且未提交。上面的直接构造保留 `null` 且已提交。

下例中，第一个角色编号无法转换为整数。消息使用 `MerchantConfig::class` 的完整类名，保留首项下标。

```php
try {
    new MerchantConfig(['merchantId' => 42, 'roleIds' => ['bad']]);
    throw new \LogicException('应拒绝非法角色编号');
} catch (\InvalidArgumentException $e) {
    assert($e->getMessage() === MerchantConfig::class . '.roleIds[0] (type.int)');
}
```

例如 `$other = new MerchantConfig(['merchantId' => 43, 'primary' => $dto->primary]);`，此时 `$other->primary === $dto->primary`，两个父对象都提供了 `primary`，共享的子对象仍只提供了 `enabled`。

### 4.2 提交状态与数组导出

`AbstractDto` 提供 `final public function hasProvided(string $property): bool`，直接查询当前实例的提交集合，无需导出数组或递归序列化子对象。它和 `FILTER_PROVIDED` 共用第 4.1 节的记录。记录描述本次构造时提供了哪些字段，不跟踪数据库变更。

- 使用本层 PHP 属性名。`#[Param(key: 'display_name')] public ?string $displayName;` 对应 `$dto->hasProvided('displayName')`。不解析点路径，未映射或不存在的属性返回 `false`。
- HTTP 的所有来源均参与，包括 `DI` 和 `CONTEXT`。显式清空保留提交记录。缺键、命中 `treatAsMissing`、仅靠默认值或自动创建补出的属性均无提交记录。
- 提交集合按实例隔离，从 `initialize()` 开始可查询。构造完成后业务修改属性值、重复查询或导出都不改变提交记录。

例如 `#[Param(treatAsMissing: [null], treatAsNull: [''])] public ?string $remark = '默认备注';` 的 HTTP 绑定结果如下。

| 输入 | `$dto->remark` | `$dto->hasProvided('remark')` | `isset($dto->remark)` |
| --- | --- | --- | --- |
| 缺键或原始 `null` | `'默认备注'` | false | true |
| `''` | `null` | true | false |
| `'新备注'` | `'新备注'` | true | true |

#### `AbstractDto::toArray()`

`$filter` 是整数位掩码。省略或传 `0` 表示无过滤，`FILTER_PROVIDED = 1` 按提交记录选字段，`FILTER_NOT_NULL = 2` 按当前值排除 `null`。用按位或 `|` 组合时两个条件都须满足。含未知位的值（如 `4` 或 `-1`）抛出 `ValueError`，即使 `only: []` 也一样。

```php
/**
 * @param list<string>|null $only
 * @param list<string> $except
 */
public function toArray(
    int $filter = 0,
    ?array $only = null,
    array $except = [],
): array;
```

`AbstractDto::FILTER_PROVIDED` 按以上提交集合导出属性的**当前值**。写库时用 `only` 限定可写属性。若已经生成待写入的 `$changes`，字段授权直接检查 `array_key_exists('apiKey', $changes)`，让授权和写入使用同一份数据，见第 9.4 节。

| 调用 | 结果 |
| --- | --- |
| `$dto->toArray()` | 导出本层全部映射字段的当前值，包括默认值和 `null` |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED)` | 仅导出当前层有效提交的映射字段，包括可交付的 `null` |
| `$dto->toArray(AbstractDto::FILTER_NOT_NULL)` | 按值删除 `null`，保留未提交的非空默认值 |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED \| AbstractDto::FILTER_NOT_NULL)` | 仅导出本层有效提交且当前值非 `null` 的字段 |
| `$dto->toArray(only: ['nickname', 'sort'])` | 只导出指定的映射属性，保留第 4.5 节的映射顺序 |
| `$dto->toArray(except: ['id', 'token'])` | 排除指定属性 |
| `$dto->toArray(only: ['id', 'sort'], except: ['id'])` | 只保留 `sort`，排除优先 |
| `$dto->toArray(only: [])` | 返回空数组。省略 `only` 或传 `null` 才表示不限字段 |

**先选字段，再读取值。** 从本层映射定义开始，`FILTER_PROVIDED` 先与提交集合取交集，再按 `only` 取交集、按 `except` 排除。调用方提供 PHP 属性名列表，框架忽略未知键，不解析点路径，不逐项做类型补救。例如 `#[Param(key: 'display_name')] public string $displayName;` 使用 `'displayName'`。只读取入选属性。`FILTER_NOT_NULL` 在读取后仅排除 `null`，保留 `0`、`false`、空串和空数组。

| 入选字段 | 导出行为 |
| --- | --- |
| 声明的嵌套 DTO | 调用子 DTO 的无参 `toArray()` |
| DTO 列表 | 逐项调用无参 `toArray()`，保留下标 |
| 声明的 `BackedEnum` 单值或列表 | 当前成员导出 `->value`，列表按原下标逐项导出，`null` 仍按筛选条件处理 |
| 标量、`null`、普通数组、其他列表 | 保留当前值，不遍历普通数组寻找对象 |
| `FILE`、`DI`、`CONTEXT` 直接提供的其他对象 | 保留对象本身。数组导出不主动调用它的序列化方法 |

筛选只对本次调用的当前层生效。未选中子树不读取、不递归。子层局部更新见第 4.4 节。未映射、已取消映射的属性和框架内部提交集合均不导出。

**导出后再构造。** 第 4.1 节的 `$copy = new MerchantConfig($dto->toArray())` 可以恢复相同的映射值。完整导出包含默认值，故 `$copy->hasProvided('roleIds')` 和 `$copy->primary->hasProvided('weight')` 都变为 `true`。`FILTER_PROVIDED` 只过滤当前层，不能保存整棵树的提交状态。Service 需要保留原记录时直接传递 DTO 实例。

`toArray()` 导出当前业务值。`validate()` 会重新执行预处理和输入匹配，导出结果不保证能再次通过校验。用 `new` 恢复可信数据时不会再次预处理，见第 9.4 节的 `ChannelNotice` 验收。

`jsonSerialize()` 返回无参 `toArray()` 的结果，之前的筛选不会影响 `json_encode($dto)`。PHP 编码时仍会处理结果中的对象。请求 DTO 可能包含密码、服务或文件，业务应显式选择可写入或可返回的字段。

### 4.3 插入和更新示例

```php
class UpdateProfileRequest extends AbstractDto
{
    private const IGNORE_EMPTY_INPUT = [null, ''];

    #[Param(validate: [new Min(1)])]
    public int $id;

    #[Param(treatAsMissing: self::IGNORE_EMPTY_INPUT, validate: [new Optional(), new Length(32)])]
    public ?string $password = null;

    #[Param(treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = null;

    #[Param]
    public ?string $nickname = null;

    #[Param(treatAsMissing: self::IGNORE_EMPTY_INPUT)]
    public int $sort = 100;

    #[Param(treatAsMissing: self::IGNORE_EMPTY_INPUT)]
    public bool $enabled = true;
}
```

例如 POST 接口从 JSON 绑定 `UpdateProfileRequest`。密码留空不修改，备注传 `null` 不修改、传空串清空，昵称允许直接传 `null` 清空。`IGNORE_EMPTY_INPUT` 是这个 DTO 自定义的常量，只匹配 `null` 和空串。空格、`0` 和 `false` 都会继续按字段声明处理。

下表省略每次均提交的 `"id":7`，假设其余字段未传。

| 提交的其他字段 | `FILTER_PROVIDED` 排除 `id` 后的结果 |
| --- | --- |
| `{}` | `[]`，`sort` 和 `enabled` 在 DTO 上仍为 `100` 和 `true` |
| `{"password":"","remark":null}` | `[]` |
| `{"password":null,"remark":"","nickname":null}` | `['remark' => null, 'nickname' => null]` |
| `{"sort":"","enabled":null,"remark":""}` | `['remark' => null]` |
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

更新条件 `id` 单独传递。`only` 限制可写属性，密码由业务代码另行处理。新增记录可调用创建 DTO 的 `toArray(only: [...])` 带上默认值。`FILTER_NOT_NULL` 会丢失清空意图，不适合需要清空字段的更新。数据库列名映射、嵌套数据存储及实际写入由业务层决定。同一请求内需要同时忽略、清空和写入不同字段时，见第 9.2 节的商户更新示例。

例如按第 4.3 节的 `UpdateProfileRequest` 提交 `{"id":7,"nickname":null,"enabled":false}`。限定 `only: ['nickname', 'sort', 'enabled']`，比较四种导出方式。

| `$filter` | 结果 |
| --- | --- |
| `0` | `['nickname' => null, 'sort' => 100, 'enabled' => false]` |
| `FILTER_PROVIDED` | `['nickname' => null, 'enabled' => false]` |
| `FILTER_NOT_NULL` | `['sort' => 100, 'enabled' => false]` |
| `FILTER_PROVIDED \| FILTER_NOT_NULL` | `['enabled' => false]` |

四次调用后 `hasProvided('nickname')` 仍为 `true`。组合过滤只影响本次输出，`treatAsMissing: [null]` 则在绑定阶段改变缺失状态、默认值和规则输入。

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

**只更新子字段。** 如果缺键和显式 `null` 都表示不更新，可以直接使用可空 DTO 形参。以下方法写在控制器中，`id` 来自路由，`updateSettings` 由业务实现。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function updatePreferences(
    #[Param(from: ParamFrom::ROUTE, key: 'id')] int $userId,
    #[Param] ?SettingsDto $settings = null,
): void {
    $changes = $settings?->toArray(
        AbstractDto::FILTER_PROVIDED,
        only: ['language', 'notification'],
    ) ?? [];
    if ($changes !== []) {
        $this->updateSettings($userId, $changes);
    }
}
```

若改成 `#[Param] SettingsDto $settings`，缺键时自动创建，显式 `null` 则绑定失败。自动创建和提交 `{"settings":{}}` 得到的子对象均没有提交键。两者调用 `toArray()` 都会导出默认语言和通知设置，直接写库可能覆盖原值。上例只导出实际提交的子字段，空结果不写入。

### 4.5 继承、同名属性重写、Trait 与嵌套

通道查询和更新共用 `passageId`。如果客户端直接提交 `passageId`，可通过继承或 Trait 复用这个字段。如果客户端提交 `{"passage":{"passageId":123}}`，则用对象属性表达 `passage` 这一层。

| 写法 | 字段位置 | 来源与同级引用 |
| --- | --- | --- |
| `extends PassageInfo`，未重写属性 | 父类字段与子类新增字段同层 | 保留原字段注解。根 DTO 的字段可分别读取查询串和表单，也可互相引用 |
| 子类重新声明同名属性 | 该属性在当前层最多映射一次 | 只读最终声明。省略字段注解会移除该属性的请求映射 |
| `use HasPassageId` | Trait 字段与使用它的类的字段同层 | 按所在层确定来源，与同层其他字段共享引用范围 |
| `public PassageRef $passage` 或 `#[Param] #[ListItems(PassageRef::class)] public array $passages` | 对象或每个列表元素各有独立层级 | 子字段只读所属对象，禁止显式 `from`，同级引用限于该对象内部 |

#### 查询和更新共用通道编号

```php
class PassageInfo extends AbstractDto
{
    #[Param(from: ParamFrom::GET, validate: [new Min(1)])]
    public int $passageId;
}

class PassageDetail extends PassageInfo
{
    #[Param(from: ParamFrom::POST, validate: [new NotEmpty()])]
    public string $content;
}

#[ApiGroup('通道管理')]
class Passage extends AnnotationController
{
    #[Api]
    public function passageInfo(PassageInfo $request): void
    {
        $this->showPassage($request->passageId);
    }

    #[Api(allowMethod: HttpMethod::POST)]
    public function update(PassageDetail $request): void
    {
        $changes = $request->toArray(AbstractDto::FILTER_PROVIDED, only: ['content']);
        $this->updatePassage($request->passageId, $changes);
    }
}
```

`showPassage` 和 `updatePassage` 由业务实现。`GET /passage/passageInfo?passageId=123` 向 `passageInfo` 交付一个 `PassageInfo`，其中 `passageId` 为整数 `123`。`POST /passage/update?passageId=123` 携带表单 `content=hello` 时，更新方法收到一个 `PassageDetail`。两个字段的 `hasProvided()` 均为 `true`，业务调用为 `updatePassage(123, ['content' => 'hello'])`。编号单独用于定位记录。文档分别列出查询串的 `passageId` 和表单的 `content`，无需额外的 `passage` 键。

#### 子类重新声明同名属性

```php
class FormPassageDetail extends PassageDetail
{
    #[Param(from: ParamFrom::POST, key: 'passage_id')]
    public int $passageId;
}

class ContentOnly extends PassageDetail
{
    public int $passageId = 0;
}
```

`FormPassageDetail` 只从表单读取 `passage_id`。父类的 `GET` 和 `Min(1)` 均不保留。业务仍要求正整数时须在新注解中写出 `validate: [new Min(1)]`。若重写时只写 `#[Param]`，则按第 3.2 节重新确定来源。默认值取 PHP 最终生效属性的默认值。

`ContentOnly` 只映射继承的 `content`。`passageId` 是普通属性，保持默认值 `0`，不参与请求读取、校验、请求文档或任何导出。其他规则若继续引用已取消映射的 `passageId`，按第 6.5 节报告声明错误。

#### 复用字段或增加对象层级

```php
trait HasPassageId
{
    #[Param(validate: [new Min(1)])]
    public int $passageId;
}

class CopyPassage extends AbstractDto
{
    use HasPassageId;

    #[Param(validate: [new Min(1), new DifferentFromField('passageId', strict: true)])]
    public int $targetId;
}

class PassageRef extends AbstractDto
{
    use HasPassageId;
}

class NestedPassageDetail extends AbstractDto
{
    #[Param]
    public PassageRef $passage;

    #[Param(validate: [new NotEmpty()])]
    public string $content;
}
```

以下假设 `CopyPassage` 和 `NestedPassageDetail` 各自作为根 DTO，两个入口均使用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]`。`CopyPassage` 接收 `{"passageId":123,"targetId":456}`，可直接比较两个编号。`NestedPassageDetail` 接收 `{"passage":{"passageId":123},"content":"hello"}`，通过 `$request->passage->passageId` 取值。外层记录 `passage` 的提交状态，内层记录 `passageId` 的提交状态。

`HasPassageId` 省略 `from`，可同时用于这两种结构。若将 `$passage` 的类型改成上面的 `PassageInfo`，其 `passageId` 显式读取 `GET`，用于 HTTP 嵌套时扫描失败。该检查同样适用于从父类或 Trait 引入的字段。

**扫描与顺序。** 以具体 DTO 的 `ReflectionClass::getProperties()` 返回的最终属性为准。检查映射声明后，按反射结果中映射属性的相对顺序处理字段。框架不拼接父子字段表、不合并同名注解，也不额外安排父类、子类或 Trait 的优先级。属性重写与 Trait 组合须先满足 PHP 的声明规则。第 6.1 节按这个顺序准备字段，再执行同层规则。同一阶段有多个错误时报告先遇到的错误，业务不应依赖某一类的属性固定排在前面。

## 5. 字段注解

`#[Param]` 声明一个普通形参或 DTO 映射属性，负责来源、外部键、预处理、字段校验和空值策略。`#[ListItems]` 补充列表结构与元素约束。第 3.5 节的 XML 标记只指定读取位置。`#[ParamDoc]` 只提供文档信息。附加注解均不增加字段。

```php
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
readonly class Param
{
    public function __construct(
        public ParamFrom|array|null $from = null,
        public ?string $key = null,
        public string|array|object|null $preHandler = null,
        public array $validate = [],
        public array $treatAsMissing = [],
        public array $treatAsNull = [],
    ) {}
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class ListItems
{
    public function __construct(
        public ParamType|string|null $type = null,
        public array $validate = [],
    ) {}
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class ParamDoc
{
    public function __construct(
        public string|Text|null $description = null,
        public array|string|int|float|bool|null $examples = [],
        public bool $deprecated = false,
    ) {}
}
```

运行时只从 `#[Param]` 建立字段，`#[ListItems]` 与 XML 标记缺少 `#[Param]` 时扫描报 `Annotation`。`#[ParamDoc]` 只在生成文档时读取，单独标在辅助属性上不会把它加入映射或文档，也不能补足普通形参缺少的 `#[Param]`。唯一的根 DTO 形参本身没有对应的字段，说明写在其映射属性上。5.x 移除公开的 `ObjectParam`、`Param::type`、`Param::value`、`ignoreAction` 和 `ignorePassArgWhenNotSet`。前置方法的豁免见第 7.3 节。

#### 请求与响应字段的说明和示例

`ParamDoc` 与第 8.1 节的 `ResponseField` 共用 `description`、`examples` 和 `deprecated` 的语义。请求示例写客户端提交的字段值，位于 `preHandler`、空值匹配和类型转换之前。响应示例写实际返回的字段值。弃用标记仅提示调用方，仍按原声明绑定和展示。

| `examples` 写法 | 展示结果 |
| --- | --- |
| 省略或 `[]` | 无示例 |
| `'001'`、`0`、`false`、`''` 或 `null` | 各自为一个示例，保留原类型。显式 `null` 也占一项 |
| `[0, 0.0, '0', false, null]` | 五个不同的值，按声明顺序展示 |
| `['忽略更新' => null, '清空备注' => '', '修改备注' => '测试备注']` | 三个带说明的示例，具体更新语义由该字段的输入策略决定 |
| `[[1, 2]]`、`[[]]`、`[['id' => 1]]` | 各自只有一个示例，分别为列表、空数组、对象数据 |

最外层数组始终列举示例。按 PHP 实际键类型处理，字符串键提供说明，整数键仅表示顺序。数组或对象数据作为单个值时放在其中一项，不根据字段类型猜测。展示和导出格式见第 12.5 节。整份报文及其情景使用 `#[ApiExample]`。

示例与 PHP 默认值分列。示例不参与绑定、提交记录、必填判断或默认值检查。文档生成不对示例执行预处理、转换或校验。调试时只提交用户选择提供的字段。JSON 可显式提交 `null`，表单可提交空字符串。

#### 常用字段声明

| 声明 | 语义 |
| --- | --- |
| `#[Param] int $page = 1` | 普通形参，缺失时使用默认值 |
| `#[Param] public string $name` | 按第 5.4 节转换字符串，拒绝布尔值 |
| `#[Param(preHandler: 'trim')] string $name` | 命中非 `null` 值时先去除首尾空白，处理器的调用与失败见第 5.5 节 |
| `#[Param] public array $extra` | 普通数组，允许关联数组 |
| `#[Param] AddressDto $address` 或 `#[Param] public AddressDto $address` | 从 `address` 读取一个嵌套对象 |
| `#[Param] public ?AddressDto $address` | 可空嵌套 DTO |
| `#[Param] #[ListItems] public array $items` | 连续列表 |
| `#[Param] #[ListItems(UserDto::class)] public array $users` | DTO 列表 |
| `#[Param] #[ListItems(type: ParamType::INT)] public array $ids` | 整数列表 |

### 5.1 普通字段与嵌套对象

HTTP 绑定时，普通形参和根 DTO 的 `#[Param]` 属性先按第 3 节确定来源，再判断 PHP 声明类型。两者共用以下交付规则。

1. `FILE`、`DI`、`CONTEXT` 直接交付来源提供的值，仍须满足显式校验规则和声明类型。即使 `DI` 或 `CONTEXT` 的声明类型继承 `AbstractDto`，也直接接收兼容实例，不递归校验其属性。来源缺失时不自动创建。例如 `#[Param(from: ParamFrom::DI)] public UserServiceInterface $service;` 可以接收实现该接口的实例。
2. 其他来源的标量和普通数组按声明类型处理。具体 `BackedEnum` 按第 5.4 节作为单值转换，不展开子字段，也不在缺键时自动创建。普通形参和 DTO 属性声明为具体请求 DTO 时，从字段的外部键读取对象，按第 4 节递归绑定。`ListItems::$type` 指定的元素 DTO 逐项绑定。两种情况下子字段均不得显式指定 `from`。
3. 需要框架从外部输入构造对象时，接口（包括 `BackedEnum` 本身）、抽象类、无底层值的枚举、`DateTimeInterface` 及其实现类、没有有效请求字段的普通类均在扫描时抛出 `Annotation`，指出字段路径、目标类及原因。这些场景可先接收标量，再由业务代码映射。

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

    #[Param]
    #[ParamDoc('用户设置')]
    public SettingsDto $settings;

    #[Param]
    public ?AddressDto $address = null;
}
```

#### 自动创建与同级引用

上例只提交 `{"name":"张三"}` 时，`address` 保持 `null`。`settings` 在字段规则通过后按空对象绑定，生成独立的 `SettingsDto`，`language` 为 `'zh-CN'`。如另有 `Required`、`NotEmpty` 等拒绝缺失的约束，先报字段错误。子字段缺少必填值也会导致绑定失败。

下表中的 `settings` 既可为上例的属性，也可为 `#[Param] SettingsDto $settings` 形参。两者共用准备、同级引用、校验与交付流程。最后一列只适用于有父 DTO 的情形。

| 输入 | `fieldMissing` | `hasSet` | 同级规则读取的值 | 最终交付 | `FILTER_PROVIDED` |
| --- | --- | --- | --- | --- | --- |
| 缺键或命中 `treatAsMissing` | true | false | `null` | 自动创建 `SettingsDto` | 不含该键 |
| 显式 `null` 或命中 `treatAsNull` | false | false | `null` | 非可空，绑定失败 | 不交付 |
| 提交 `{"language":"en"}` | false | true | 提交的对象数据 | `SettingsDto` 实例 | 包含该键 |

缺键时，若同级的 `remark` 也未设置，`OptionalIfFieldUnset('settings')` 会跳过 `remark` 的规则组。若另一个字段的 `WhenFieldIn` 条件为 `field: 'settings', values: [null], strict: true`，则命中 `then`。构造出来的 DTO 只用于交付，不回写解析值或提交状态。交换字段声明顺序，结果相同。

#### 自动创建、必填与非空

以下三列分别给同一个非可空 `settings` 字段配置规则，子字段沿用上例默认值。输入为 JSON 请求正文，其他字段均合法。对象结构在字段规则之前检查，自动创建发生在字段规则通过之后。

| 请求正文 | 无字段规则 | `Required()` | `NotEmpty()` |
| --- | --- | --- | --- |
| `{}` 或错误地提交 `{"notification":false}` | 缺少 `settings`，自动创建，通知仍为 `true` | 失败 | 失败 |
| `{"settings":null}` | 非可空，交付失败 | 失败 | 失败 |
| `{"settings":{}}` | 使用子字段默认值 | 通过 | 失败 |
| `{"settings":[]}` | 结构错误 | 结构错误 | 结构错误 |
| `{"settings":{"notification":false}}` | 关闭通知 | 通过 | 通过 |
| `{"settings":{"unknown":1}}` | 仅有未映射键，使用默认值 | 通过 | 通过 |

`Required` 要求实际提供非 `null` 的对象。`NotEmpty` 检查进入子层前的对象数据，未映射键也计入。若业务要求至少修改一个可写字段，由业务检查第 4.4 节筛选后的结果。即使本层通过，子字段仍须通过各自的校验。

#### 非可空对象与跳过规则

对象、列表和标量共用第 6.5 节的规则组语义。可空和非可空对象均可在最外层声明 `Optional`、`OptionalIf*`、`SkipIf*` 或自定义跳过条件。跳过只结束当前组，不能免除结构检查、自动创建、子字段校验或最终交付。与 `Required*`、`NotEmpty` 的同组互斥仍然生效。

```php
class SavePreferences extends AbstractDto
{
    #[Param(validate: [
        new SkipIfEmpty(),
        new Func([SettingsRules::class, 'check']),
    ])]
    public SettingsDto $settings;
}
```

假设业务的 `SettingsRules::check(ValidateRequest $request): bool` 对以下非空对象返回 `true`。沿用上例的 `SettingsDto`，另测将 `language` 加上 `Required`。

| `settings` 的 JSON 输入 | 父层 `Func` | 原声明的结果 | 子字段增加 `Required` 后 |
| --- | --- | --- | --- |
| 缺键 | 跳过 | 自动创建，未提交 `settings` | `settings.language` 必填失败 |
| `null` | 跳过 | `settings` 不允许 `null` | 同左，不构造子对象 |
| `{}` | 跳过 | 构造对象，已提交 `settings` | `settings.language` 必填失败 |
| `{"language":"en"}` | 执行一次 | 交付语言 `en` | 通过 |
| `[]` | 未进入规则组 | `settings` 结构错误 | 同左 |

单独使用 `Optional()` 不会使非可空字段允许交付 `null`。替换上例的 `SkipIfEmpty()` 为 `Optional()` 时，`{}` 也会执行 `Func`。若改为 `?SettingsDto $settings = null`，缺键和显式 `null` 在规则允许时均交付 `null`，仅在有父 DTO 时由它记录后者已提交。

`WhenIn` 和 `WhenFieldIn` 的分支独立成组，分支中的跳过规则不属于字段最外层。命中后只结束该分支，外层规则与子字段校验继续执行。详见第 6.5 节。

### 5.2 列表与普通数组

普通 `#[Param] array` 允许关联数组。普通形参和 DTO 属性都可在 `array` 或 `?array` 上附加一次 `#[ListItems]`，其他类型在扫描时抛 `Annotation`。即使不传配置，`#[ListItems]` 也要求非 `null` 值为从下标 0 开始的连续列表。PHP 的 `array` 类型只约束容器，框架按以下声明保证每个元素的最终类型。PHPDoc 仅用于 IDE 提示。

普通形参和根 DTO 的列表来源遵循第 3.1 节，嵌套列表沿用所属对象的数据。若 Context 已提供 `['1', '2']`，用 `#[Param(from: ParamFrom::CONTEXT)] public array $ids;` 接收，元素仍为字符串。注入数组的元素约束由提供方负责，框架只检查声明的字段类型和显式字段规则。

`Param::$validate` 校验整个列表，可以与任一合法的元素声明组合。`ListItems::$validate` 只校验当前元素。框架不从验证器或 PHPDoc 推断元素类型。下表各项均指 `ListItems` 的构造参数。

`ListItems` 的第一个参数 `type` 统一声明元素类型。可省略，或传入四种 `ParamType` 之一（`STRING`、`INT`、`FLOAT`、`BOOL`）、具体 `BackedEnum` 类名或具体请求 DTO 类名。字符串仅表示类名。`'int'`、无值枚举、接口和不符合第 4 节要求的类均在扫描时拒绝。`#[ListItems(OrderItemDto::class)]` 与 `#[ListItems(type: OrderItemDto::class)]` 等价。

| 元素声明 | 处理方式 |
| --- | --- |
| 全部省略 | 只检查列表结构及显式的列表规则 |
| 仅 `validate` | 按下标检查元素，不转换标量，输入容器按第 6.6 节提供数组值 |
| `type` 为标量类型或枚举类 | 准备阶段逐项转换非空值，交付时检查元素类型 |
| 上行同时配置 `validate` | 列表规则、同级引用和元素规则共用转换结果。枚举按底层值参与校验 |
| `type` 为请求 DTO 类 | 交付时逐项绑定，元素的字段规则由该 DTO 声明，列表整体仍可用 `Param::$validate` |
| 请求 DTO 元素同时配置非空 `ListItems::$validate` | 扫描时抛 `Annotation`，指出列表字段与冲突配置 |

例如 `#[ListItems(validate: [new Integer()])]` 收到 `["12"]` 时检查字符串格式，通过后仍交付 `["12"]`。加上 `type: ParamType::INT` 后检查并交付 `[12]`。DTO 列表若要限制每项的用户名，应在元素 DTO 的 `username` 属性上声明规则。

**列表默认值。** 可以不声明默认值。声明时按第 2.4 节在扫描阶段检查，`?array` 可使用 `null`，非 `null` 默认值必须是连续列表。

| 列表声明 | 形参或属性默认值 | 扫描结果 |
| --- | --- | --- |
| `type: ParamType::INT` | `['1', '2']` | 缓存 `[1, 2]`，缺键时直接使用 |
| `type: ParamType::INT` | `['1', 'abc']`、`[1, null]` | 抛 `Annotation`，指出下标 `1` |
| `type: OrderStatus::class`（见第 5.4 节） | `[OrderStatus::Pending, '1']` | 缓存 `[OrderStatus::Pending, OrderStatus::Paid]`，默认列表的规则仍在绑定时执行 |
| `type: OrderStatus::class` | `[0, 99]` 或 `[0, null]` | 抛 `Annotation`，指出下标 `1` |
| 任意 `ListItems` | `[1 => 10]` | 列表下标不连续或未从 0 开始，抛 `Annotation` |
| `type: ChannelConfig::class` | `[]`，或可空字段的 `null` | 合法，不创建元素 |
| `type: ChannelConfig::class` | `[['enabled' => true]]` 等非空列表 | 抛 `Annotation` |
| 未指定 `type` | `['1', '2']` | 保留元素原值，即使声明了 `validate` 也不在扫描时执行 |

指定元素 DTO 时，非空列表限制只针对形参或属性声明的默认值。需要预置一组对象时，业务可像第 4.1 节一样用 PHP 属性名向构造器传入非空列表。这样父层与元素各自记录实际提供的键。

**HTTP 运行时。** 使用默认值时仍执行适用的列表规则和元素规则。元素规则通过或跳过后仍需检查交付类型。可空的 `?array` 允许整个列表为 `null`，声明了标量类型、枚举或 DTO 类的元素仍不能为 `null`。请求输入不合法时抛出 `ParamValidateFail`，路径保留下标和子字段外部键。

```php
class BatchUpdateRequest extends AbstractDto
{
    /** @var UserDto[] */
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(UserDto::class)]
    public array $users;

    /** @var int[] */
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    public array $ids;

    /** @var UserDto[]|null */
    #[Param]
    #[ListItems(UserDto::class)]
    public ?array $reviewers = null;

    #[Param]
    public array $extra = [];
}
```

上例 `reviewers` 缺键或显式为 `null` 时交付 `null`，传入 `[]` 时交付空列表，传入非空列表时逐项校验并构造 `UserDto`。无需为接受 `null` 额外声明 `Optional`。

#### 普通形参的批量接口

下例可直接写在控制器中。`OrderItemDto` 使用第 8.3 节的声明。两个方法都按字段名读取输入，无需为一个列表另建根 DTO。

```php
#[Api]
public function batchDetail(
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    #[ParamDoc('订单编号', examples: [['1', '2']])]
    array $ids,
): void {
    // GET ?ids[]=1&ids[]=2 时，$ids 为 [1, 2]。
}

#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function quote(
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(OrderItemDto::class)]
    array $items,
): void {
    // {"items":[{"productId":7}]} 时，$items[0]->quantity 为 1。
}
```

`#[OnRequest]` 普通形参沿用同一规则，可继承本方法的 `paramFrom`，也可以直接声明来源，例如 `#[Param(from: ParamFrom::GET)] #[ListItems(type: ParamType::INT)] array $ids`。各方法独立绑定，列表元素 DTO 只从本项读取字段。方法没有根提交集合，每个元素 DTO 仍独立记录提交状态。

#### 元素转换与跳过规则

单独验证 `#[Param] #[ListItems(type: ParamType::INT)] public array $ids;`，不附加上例的 `Min(1)` 和 `NotEmpty`。

| `ids` 输入 | 交付或报错 |
| --- | --- |
| `["1", "2"]` | `[1, 2]`，每一项都是整数 |
| `[1, "abc"]` | 准备列表时在 `ids[1]` 转换失败，当前层的规则尚未执行 |
| `[1, null]` | `null` 不做标量转换，最终在 `ids[1]` 因元素不可空而失败 |
| `[1.25]` | 在 `ids[0]` 报错 |
| `[]` | 交付空列表 |

下面各行中，独立验证器放在 `Param` 的 `validate` 中，`ListItems(…)` 表示该行完整的元素声明。空值策略在字段预处理后、元素转换前匹配一次，业务规则统一读取转换后的值。

| 附加规则 | 原始 `ids` | 验收结果 |
| --- | --- | --- |
| `new DistinctInArray(strict: true)` | `[1, "1"]` | 列表规则读到 `[1, 1]`，拒绝重复值 |
| `new SkipIfIn([[0]], strict: true)` | `["0"]` | 命中并跳过列表这组规则，仍交付 `[0]` |
| 上行规则和 `ListItems(type: ParamType::INT, validate: [new Min(1)])` | `["0"]` | 仍检查元素，在 `ids[0]` 报错 |
| `ListItems(type: ParamType::INT, validate: [new Integer()])` | `["abc"]` | `ListItems::$type` 转换先失败，路径为 `ids[0]`，不执行 `Integer` |
| `ListItems(type: ParamType::INT, validate: [new Optional()])` | `[null]` | 元素规则跳过，仍不能交付 `null` 元素 |
| `ListItems(type: ParamType::INT, validate: [new Optional(), new Min(1)])` | `[null, 0]` | 先在 `ids[0]` 报 `field.null`，未执行 `ids[1]` 的 `Min` |
| 同上 | `[null, "abc"]` | 第 5 步先在 `ids[1]` 报 `type.int`，尚未执行任何元素规则 |
| 去掉 `ListItems::$type`，只保留 `ListItems(validate: [new Integer()])` | `["abc"]` | 元素不做转换，`Integer` 校验失败，路径仍为 `ids[0]` |

若改为 `ListItems(type: ParamType::STRING)`，`["001", "1"]` 在 `DistinctInArray(strict: true)` 下通过。去重规则无需自行猜测目标类型。

### 5.3 JSON 解码与顶层结构

首阶段要求按字段映射的 JSON 请求体使用对象，暂缓顶层列表、`root: true` 和 `#[Root]`。批量接口优先采用下面的结构。

```json
{
    "users": [
        {"id": 1},
        {"id": 2}
    ]
}
```

例如普通形参 `#[Param] #[ListItems(UserDto::class)] array $users` 和同名 DTO 列表属性均读取 `users`，将来新增 `batchNo` 等字段时无需改变最外层结构。

按字段读取 JSON 时保留容器类型。`{}` 和 `{"0":"a"}` 是对象，`[]` 和 `["a"]` 是列表。只有实际选择 JSON 来源时才检查根节点。依赖顶层列表的协议可自行读取原文。预处理与匹配见第 6.1 节。

`RequestInput` 首次读取 JSON 时使用 `json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)`。仅将解码操作产生的 `JsonException` 按参数解析失败处理，正文读取异常原样传播。先保留对象和列表的形态，再按第 6 节准备业务值。

超出 PHP 整数范围的 JSON 整数字面量解码为十进制字符串。未配置预处理时，第 6.1 节按解码后的类型匹配，此时同一串数字加引号和不加引号都会匹配字符串配置。浮点数和指数写法不受该标记保护。订单号等需要保留前导零或原始格式的字段应由客户端传字符串。

| 操作 | 输入正文 | 结果 |
| --- | --- | --- |
| JSON 映射 `int $page = 1` | `{}` | 合法空对象，字段缺失，交付 1 |
| 同一声明 | `{"page":null}` | 字段已提供，未声明空值处理时交付失败 |
| JSON 映射 `string $orderNo` | 分别提交 `{"orderNo":9223372036854775808}`、`{"orderNo":9223372036854775809}` | 分别交付 `'9223372036854775808'`、`'9223372036854775809'`，两者保持不同 |
| JSON 映射 `int $orderNo` | 上述两个正文 | 均超出 PHP 整数范围，抛出 `ParamValidateFail` |
| JSON 映射 `string $orderNo` | `{"orderNo":"000123"}` | 交付 `'000123'` |
| 任意 JSON 字段，包括 `Optional` 字段 | 空字节、仅空白、`{` | 无有效 JSON 文档，抛 `ParamValidateFail`，不补成 `{}` |
| 任意 JSON 字段 | `null`、`false`、`0`、`"text"`、`[]` | 根节点不是对象，抛 `ParamValidateFail`，不进入字段默认值或跳过规则 |
| 只读取 `RAW_POST` | 空字节或 `{` | 分别交付 `''` 或 `'{'`，不触发 JSON 解析 |
| 候选来源为 `[GET, JSON]`，所有字段都已在 GET 命中 | 空字节或非法 JSON | 本次未使用 JSON，不读取或检查正文 |

### 5.4 标量、BackedEnum 与交付类型

`#[Param]` 从 PHP 形参或属性类型确定转换目标。`?T` 与 `T` 对非 `null` 输入使用相同规则。HTTP 普通请求数据与 `SomeDto::validate($data)` 的标量按第 6.1 节处理原始输入后应用下表。直接从业务数组恢复按第 4.1 节处理缺键和 `null`，其余标量及有类型的列表元素沿用本节转换。枚举按下文的底层类型处理。

**直接提供的值。** HTTP 绑定 `FILE`、`DI`、`CONTEXT` 时按声明类型检查。`DI` 和 `CONTEXT` 提供整数给 `float` 或 `?float` 时，按 PHP 的类型兼容规则在第 6.1 节第 5 步转为浮点数，规则、同级引用和最终交付均使用该浮点值。其他标量不做隐式转换，尤其不解析数字字符串。浮点值须有限。控制器的属性注入单独遵循第 7.5 节。具体枚举从 HTTP 的 `DI` 或 `CONTEXT` 直接注入时只接受目标实例，不把注入的整数或字符串转换成枚举。

`SomeDto::validate($data)` 不查找这些来源。即使属性声明 `from: ParamFrom::CONTEXT`，数组中的 `'123'` 也可转换为整数 `123`。服务、文件等直接交付的对象仍须符合属性类型并通过显式规则。

| PHP 类型 | 接受的输入 | 拒绝示例 |
| --- | --- | --- |
| `string` | 字符串原样保留，整数和有限浮点数按 PHP 的字符串转换规则处理 | `true`、`false`、数组、对象、非有限浮点数 |
| `int` | 原生整数，或通过 `FILTER_VALIDATE_INT` 的十进制整数字符串 | `true`、`1.0`、`"1.5"`、超出 PHP 整数范围的字符串 |
| `float` | 有限浮点数、整数、可转换为有限浮点数的十进制字符串，允许科学计数法 | `true`、`""`、`"1,25"`、`"NaN"`、`"INF"`、`"1e999"` |
| `bool` | 原生布尔值、整数 `0` / `1`、字符串 `"0"` / `"1"` / `"true"` / `"false"`，英文大小写不敏感 | `2`、`1.0`、`"yes"`、`"off"`、`" false "`、`""` |

**整数**　普通形参、DTO 字段和整数列表元素均按上表转换。未配置输入处理时，分别用下列字符串验收，失败时消息键为 `type.int`，列表还应保留元素下标。

| 解码后的字符串 | `int` 结果 |
| --- | --- |
| `'0'`、`'+0'`、`'-0'` | 整数 `0` |
| `'1'`、`'+1'`、`' 1 '` | 整数 `1` |
| `'01'`、`'00'` | 转换失败。需要保留前导零的编号用 `string` 接收 |
| `'1.0'`、`'1e2'` | 转换失败 |

**字符串**　普通形参、DTO 字段和 `ListItems(type: ParamType::STRING)` 的列表元素遵循同一规则。JSON 布尔值不能隐式转换为 `'1'` 或 `''`。例如第 4.3 节的 `remark` 收到 `""` 时清空，收到 `false` 时校验失败。字符串 `"false"` 仍是原文。预处理和匹配顺序见第 6.1 节。有限浮点数转字符串受 PHP 的 `precision` 设置影响，字符串枚举也沿用这条规则。要求原始输入必须为字符串时，可在业务 `preHandler` 上声明 `string` 形参并原样返回。

**浮点数**　原生 `float` 通过 `is_finite()` 后保留原值，避免转成字符串再解析造成精度损失。整数转换为 `float`。字符串使用 `FILTER_VALIDATE_FLOAT`，结果必须严格不等于 `false` 且有限，确保 `"0"` 和 `"0.0"` 都交付 `0.0`。`"1.25e-3"` 交付 `0.00125`。需要十进制精确值的字段可用字符串配合业务校验，或使用最小单位的整数。

**布尔值**　对字符串做大小写归一化后按类型严格匹配。`false`、`0`、`"0"`、`"FALSE"` 交付 `false`，`true`、`1`、`"1"`、`"TRUE"` 交付 `true`。禁止直接用 `(bool)` 转换输入，也不将不认识的值当成 `false`。`false` 和 `0` 均算已传入。

`IsBool()` 对收到的解析值采用相同的接受范围，校验通过后保持原值。例如输入 `"FALSE"`，`bool` 字段交付 `false`，声明 `IsBool()` 的 `string` 字段仍交付 `'FALSE'`。仅设置 `ListItems(validate: [new IsBool()])` 的列表也保留原元素类型。

例如 `#[Param] #[ListItems(ParamType::BOOL)] array $flags` 收到 `["false", 1, "TRUE"]` 时交付 `[false, true, true]`。换成 `["false", "yes"]` 时在 `flags[1]` 报 `type.bool`。响应列表用 `#[ResponseField(items: ResponseType::BOOL)]` 描述。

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

**非 `null` 值转换失败立即停止当前操作。** 适用于标量和枚举的单值及列表元素。直接构造的错误见第 4.1 节。HTTP 绑定和业务数组校验失败时抛出带字段路径的 `ParamValidateFail`，不把失败的原值传给规则、同级引用或 `Func`。例如 JSON 数字 `1e999` 可能被解码为 `INF`，转换到 `float` 时立即失败。直接提供的浮点值也须有限。非法默认值按第 2.4 节在扫描时拒绝。

**可空类型、默认值和跳过规则各自独立。** `?string` 允许交付 `null`，`= null` 在缺键时提供默认值，`Optional()` 在解析值为 `null` 时跳过本组。框架不从类型或默认值推导 `Optional`。只有 `Optional` 而没有其他规则可跳过时，可以省略它。`?string $name = null` 仅声明 `MinLength(3)` 时，缺键仍会校验失败。加上 `Optional()` 才会跳过长度检查。两种写法都按第 6.1 节区分缺键和显式清空。

优先用 PHP 类型约束交付值。`int $page = 1` 只需 `Min(1)` 限制下界。`Integer`、`IsFloat`、`IsNumeric`、`IsBool` 和 `AllDigital` 可用于检查其他交付类型的格式，例如 `string` 配合 `AllDigital()` 保留编号 `'0012'` 的前导零。`string` 配合 `Integer()` 可验证整数字符串并保留字符串类型。框架不自动增删验证器，也不借用验证器消息报告转换错误。

#### 原生 BackedEnum

普通形参（含 `#[OnRequest]`）和 DTO 属性直接声明具体的 `int` 或 `string` 枚举。列表用 `ListItems(type: OrderStatus::class)`。下例中订单可以退款，批量筛选只允许待支付和已支付两种状态。

```php
enum OrderStatus: int
{
    case Pending = 0;
    case Paid = 1;
    case Refund = 2;
}

enum PayChannel: string
{
    case Alipay = 'alipay';
    case Wechat = 'wechat';
}

class OrderSearch extends AbstractDto
{
    /** @var OrderStatus[] */
    #[Param(validate: [new MinLength(1), new DistinctInArray()])]
    #[ListItems(OrderStatus::class, validate: [
        new InArray([OrderStatus::Pending->value, OrderStatus::Paid->value]),
    ])]
    public array $statuses = [OrderStatus::Pending];
}

$query = OrderSearch::validate(['statuses' => ['0', '1']]);
$query->statuses;  // [OrderStatus::Pending, OrderStatus::Paid]
$query->toArray(); // ['statuses' => [0, 1]]
```

以下方法放在同一个控制器中。`channelAllowed` 和 `findOrders` 由业务实现。

```php
#[OnRequest]
protected function checkChannel(
    #[Param(key: 'x-channel', from: ParamFrom::HEADER)] PayChannel $channel,
): bool {
    return $this->channelAllowed($channel);
}

#[Api(allowMethod: HttpMethod::GET)]
public function search(
    #[Param] OrderStatus $status = OrderStatus::Pending,
): void {
    $this->findOrders($status);
}
```

- 普通输入先按第 6.1 节预处理、匹配空值并选取默认值。对仍需转换的非 `null` 值，已有目标成员直接使用，其他输入按本节的 `int` 或 `string` 规则转换，再调用目标类的 `tryFrom()`。其他枚举的成员直接报 `type.enum`，不取底层值重新匹配。底层转换失败报 `type.int` 或 `type.string`，没有对应成员报 `type.enum`。两者都在当前层规则执行前终止。
- 只匹配底层值。框架不尝试成员名、大小写变体、转换接口或未知值回退。字符串枚举允许 `''` 成为合法成员，除非预处理或空值策略先改变了输入。类型转换没有单独的 `strict` 开关。
- 当前字段、同级引用、列表规则、元素规则和 `Func` 统一读取底层值或底层值列表。比较参数由声明者提供底层值，见第 6.6 节。可空性、提交状态、默认值和跳过范围遵循第 6 节。通过校验后，形参和属性得到枚举成员。
- `new OrderSearch(['statuses' => [2]])` 可恢复 `[OrderStatus::Refund]`，直接构造不执行接口的 `InArray`。同样数据交给 `validate()` 时在 `statuses[0]` 触发 `rule.InArray`。两种入口都拒绝 `statuses` 中的 `99`，具体异常见第 9.4 节。

### 5.5 字段预处理 preHandler

每个 `Param` 字段可指定一个 `preHandler`，默认 `null` 表示不处理。扫描时接受下列可调用形式，其他形式抛 `Annotation`。只检查声明形式和可调用性，不执行处理器或推断参数与返回类型。需要串联多个操作时，在一个业务函数中组合。

- 字符串须为已存在的函数名，如 `'trim'`。不接受 `'Class::method'` 字符串。
- `[类名::class, '方法名']` 须指向真实存在的公开、静态、非抽象方法。抽象类中已实现的公开静态方法可以使用。仅靠 `__callStatic` 响应的方法名无效，不能只用 `is_callable()` 判断。
- 可调用对象，例如 `new CountingTrim()`，或绑定到实例的公开方法，例如 `[new NameNormalizer(), 'normalize']`。实例由声明提供，框架不从容器解析，也不检查它是否持有状态。对象复用范围见第 12.2 节。

绑定时遵循以下约定。

- 支持 action 和 `#[OnRequest]` 的普通形参、根 DTO 和子 DTO 的映射属性，包括数组、嵌套对象和列表。`RAW_POST`、`FILE`、`DI`、`CONTEXT` 禁止配置，扫描时拒绝。
- 每次绑定一个字段时最多调用一次，唯一实参为来源命中的非 `null` 值，严格调用，不预先强转或按函数名猜测参数类型。第 3.5 节的 XML 映射和第 5.3 节的 JSON 解码均以 `stdClass` 传入对象、以连续 PHP 数组传入列表。整份列表只调用一次，`ListItems::$validate` 不触发预处理。对象列表中每个 DTO 的子字段仍按各自声明处理。
- 回调只处理本字段，以返回值提供处理结果。为保证两个方法读取同一 JSON 或 XML 字段时都从原值开始，开发者应避免原地修改共享来源对象或按引用写回。处理器不接收控制器、请求或同级字段。
- 处理器返回的 `null`、`false`、`0`、空串、空数组均为有效处理结果，随后按第 6.1 节匹配和转换。返回值本身没有“失败”或“跳过校验”的含义。业务要拒绝非法输入时可抛出异常。

`trim` 适用于字符串输入。第 5.4 节允许把 JSON 整数转换为字符串，但预处理在转换之前执行。直接把整数交给 `trim` 会在 `input.preHandler` 阶段失败，见第 6.1 节的 `EditNote`。

#### 第三方支付状态映射

支付平台提交字符串，业务使用第 5.4 节的整数枚举。处理器可直接返回目标成员。

```php
final class PaymentHandler
{
    public static function status(string $value): OrderStatus
    {
        return match ($value) {
            'SUCCESS' => OrderStatus::Paid,
            'WAITING' => OrderStatus::Pending,
        };
    }
}

class ChannelNotice extends AbstractDto
{
    #[Param(preHandler: [PaymentHandler::class, 'status'])]
    #[ParamDoc('支付状态', examples: ['已支付' => 'SUCCESS', '待支付' => 'WAITING'])]
    public OrderStatus $status;
}

$notice = ChannelNotice::validate(['status' => 'SUCCESS']);
$notice->status;    // OrderStatus::Paid
$notice->toArray(); // ['status' => 1]
```

同一字段从 JSON 读取时，`"SUCCESS"` 原样传给处理器，规则读取整数 `1`。输入整数 `1` 时，处理器的 `string` 形参在严格调用下拒绝该值。输入 `"UNKNOWN"` 时没有对应分支。两种失败均在 `status` 报 `input.preHandler`，原因为 `TypeError` 和 `UnhandledMatchError`。直接 `new ChannelNotice(['status' => 1])` 恢复成员，不执行处理器。

#### 表单查询与列表

业务可以按场景定义预处理方法。下例中，订单查询允许用户清空筛选框，批量操作则要求每个编号都有效。两者共用拆分逻辑，保留空元素和 `'0'`，让元素校验指出具体位置。

```php
final class InputHandler
{
    public static function trimIfString(mixed $value): mixed
    {
        return is_string($value) ? trim($value) : $value;
    }

    public static function ids(string|array $value): array
    {
        return is_array($value) ? $value : explode(',', $value);
    }

    public static function optionalIds(string|array $value): ?array
    {
        return $value === '' ? null : self::ids($value);
    }

    public static function permissions(string $value): \stdClass
    {
        return json_decode($value, false, flags: JSON_THROW_ON_ERROR);
    }
}

class OrderFilter extends AbstractDto
{
    #[Param(preHandler: [InputHandler::class, 'trimIfString'], treatAsMissing: [null, ''])]
    public ?string $orderNo = null;

    #[Param(preHandler: [InputHandler::class, 'optionalIds'], treatAsMissing: [null])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    public ?array $ids = null;
}

class BatchIds extends AbstractDto
{
    #[Param(preHandler: [InputHandler::class, 'ids'])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    #[ParamDoc('批量编号', examples: ['逗号分隔' => '1,2', '数组' => ['1', '2']])]
    public array $ids;
}
```

```php
$filter = OrderFilter::validate(['orderNo' => 123, 'ids' => '']);
$filter->toArray(AbstractDto::FILTER_PROVIDED); // ['orderNo' => '123']

$filter = OrderFilter::validate(['orderNo' => '  ', 'ids' => '1,2']);
$filter->toArray(AbstractDto::FILTER_PROVIDED); // ['ids' => [1, 2]]
```

查询时，`ids=` 等同于未传。显式提供空数组 `[]` 仍是已提交的空列表。`ids[]=` 表示 `['']`，第一个元素无法转成整数。批量操作使用 `BatchIds`，空串也会拆成 `['']`，详见第 9.1 节。

```php
class FileSearch extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: [ParamFrom::POST, ParamFrom::GET])]
    public function search(
        #[Param(
            preHandler: 'trim',
            treatAsMissing: [''],
            validate: [new Optional(), new MinLength(2)],
        )]
        ?string $keyword = null,
    ): void {
        $this->findFiles($keyword);
    }
}
```

`findFiles` 由业务实现。表单 `keyword=++` 解码为两个空格，裁剪后当作缺键，即使查询串含 `keyword=abc` 也交付 `null`。表单输入 `" a "` 时 `MinLength` 失败。输入数组使 `trim` 抛出 `TypeError`，本层 `Optional` 尚未执行。权限解析的验收见第 9.1 节。

## 6. 原始输入、缺失与校验

### 6.1 输入处理顺序

HTTP 绑定的普通形参、根 DTO 和各嵌套层使用同一流程。`SomeDto::validate($data)` 在第 1 步按第 4.1 节从业务数组取值，第 2～7 步共用以下顺序。直接 `new` 不进入规则流程。`treatAsMissing` 和 `treatAsNull` 默认为空数组，按 `in_array($value, $values, true)` 严格匹配。两组配置含严格相同的值时扫描抛出 `Annotation`，指出字段与冲突值。

1. **读取字段。** HTTP 按第 3.2 节确定原始输入或缺键状态。只在需要该来源时解析正文。第 5.3 节的 JSON 错误、第 3.5 节的 XML 解析或映射失败和上传错误立即抛出 `ParamValidateFail`，不能回退到其他来源，也不能用 `Optional` 跳过。
2. **预处理。** 缺键和显式 `null` 跳过处理器。其他值（含 `''`、`0`、`false`、数组和对象）若声明 `preHandler` 则调用一次，以返回值继续。未声明时原样继续。无论结果如何都不再查下一来源。
3. **只匹配一次。** 缺键不匹配。显式 `null` 和处理器返回的 `null` 在这里同样匹配。先检查 `treatAsMissing`，命中即视为缺键。否则检查 `treatAsNull`，命中则保留键并改为 `null`。这一步产生的 `null` 不再匹配 `treatAsMissing`。匹配使用处理后的实际值，按类型严格比较。目标枚举实例也先经过已声明的处理器和输入匹配，此时不自动取 `->value`。
4. **确定提交状态并补默认值。** 保留有效缺失标记 `fieldMissing`，DTO 构造时据此登记本层提交键。缺失时直接取第 2.4 节缓存的默认值，无默认值取 `null`。不对默认值执行预处理、空值匹配或重复转换。形参即使缺失也保留参数位置。
5. **准备本层的值。** 缺键后仍无值或值为 `null` 时，保留 `fieldMissing` 并以 `null` 参加规则判断。已准备好的默认值不再转换。其余非 `null` 输入按第 5.4 节转换标量和枚举，或检查当前字段的容器形态。列表先确认结构，只有标量和枚举列表在这一步按原下标转换非 `null` 元素。每个值只转换一次。转换或结构错误立即抛出 `ParamValidateFail`，规则名为 `null`。元素转换失败保留原下标，包括 `0`，例如 `ids[0]` 报 `type.int`。
6. **执行当前层规则。** 本层全部字段准备成功后，按本层字段顺序执行各字段的规则组。列表级规则及引用该列表的条件共用第 5 步的结果。枚举字段按底层值参加判断，枚举列表按底层值列表参加判断，默认值与显式输入相同。嵌套对象和 DTO 列表此时尚未构造。JSON 与 XML 映射的对象和列表的普通业务校验均使用 PHP 数组。读取时才按需生成数组，不提前绑定子字段。容器形态判断遵循第 6.6 节。
7. **递归绑定并交付。** 按本层字段顺序交付，检查可空性并递归绑定子 DTO。列表按下标顺序逐项处理，当前项成功后才处理下一项。标量、枚举及未指定类型的元素先执行声明的 `ListItems::$validate`，通过或跳过后检查元素交付类型。DTO 列表元素在此时检查对象形态并递归绑定该元素的全部字段。首个失败立即停止，不回写同级解析值。所有字段均可交付后，创建当前 DTO 或按位置传递形参。

步骤 1～5 按本层字段顺序逐个完成（普通形参按签名，DTO 按第 4.5 节），列表元素按原顺序准备。首个失败终止绑定。已执行的预处理不重试，后续字段不再准备，本层任何跳过条件、普通规则、分支和 `Func` 都尚未执行。步骤 7 到达子 DTO 时才在该层重复流程，不提前读取后续方法。XML 在第 1 步提取当前字段所需的节点结构，见第 3.5 节。该步骤不执行子 DTO 绑定。

例如 `int $amount` 声明 `Min(10)`，后面的 `int $page` 没有规则。收到 `{"amount":1,"page":"abc"}` 时先报告 `page` 类型错误。改为 `{"amount":1,"page":2}` 后，才报告 `amount` 的 `Min` 失败。

#### 空值策略只匹配一次

下面展示普通标量字段的第 3～5 步。`$fieldMissing` 初始表示来源缺键，`$value` 是第 2 步的结果，缺键时为 `null`。两组匹配值来自当前字段定义。`prepare()` 统一处理补值和本层类型准备。直接注入值与容器形态的处理见第 12.4 节。

```php
if (!$fieldMissing) {
    if (in_array($value, $treatAsMissing, true)) {
        $fieldMissing = true;
    } elseif (in_array($value, $treatAsNull, true)) {
        $value = null;
    }
}

$preparedValue = $field->prepare($value, $fieldMissing);
```

每个字段独立执行上述步骤。DTO 只登记 `!$fieldMissing` 的键。命中 `treatAsNull` 时保留提交记录，命中 `treatAsMissing` 时原值被丢弃，即使补入非空默认值也不登记。普通标量直接复用准备值。枚举和容器如何准备规则读取的值见第 12.4 节。

#### 显式 null、处理结果与默认值

```php
class EditNote extends AbstractDto
{
    #[Param(
        preHandler: 'trim',
        treatAsMissing: [null],
        treatAsNull: [''],
    )]
    public ?string $remark = '默认备注';
}
```

| JSON 输入 | `trim` 调用次数 | 属性或失败 | `FILTER_PROVIDED` |
| --- | --- | --- | --- |
| `{}` | 0 | `'默认备注'` | `[]` |
| `{"remark":null}` | 0 | 命中 `treatAsMissing`，补默认值 | `[]` |
| `{"remark":""}` 或 `{"remark":"   "}` | 1 | 命中 `treatAsNull`，不再匹配 | `['remark' => null]` |
| `{"remark":" 0 "}` | 1 | `'0'` | `['remark' => '0']` |
| `{"remark":" new "}` | 1 | `'new'` | `['remark' => 'new']` |
| `{"remark":[]}`、`{"remark":0}` 或 `{"remark":false}` | 1 | 严格调用 `trim` 抛 `TypeError`，消息键为 `input.preHandler` | 不交付 |

若改用自定义函数把 `'none'` 转成 `null`，上例会忽略该键。去掉 `treatAsMissing: [null]` 后，相同返回值导出 `['remark' => null]`。若需要对原始 `null` 和字符串标记执行不同操作，处理器应返回可区分的值。例如保留 `'none'` 并将它列入 `treatAsNull`。同理，需要“原始 `null` 忽略、空白清空”时可用 `trim` 保留空串，再由 `treatAsNull: ['']` 清空。若处理器提前把空白转成 `null`，两种输入都会命中 `treatAsMissing: [null]`。

#### 预处理异常的边界

只捕获调用处理器时抛出的异常。`Swoole\Coroutine\CanceledException`、`Swoole\Coroutine\TimeoutException`、`Swoole\ExitException` 原样传播。其他 `Throwable`（包括参数类型错误、返回类型错误和函数体抛出的异常）统一包装为 `ParamValidateFail`。保留第 6.2 节定义的方法、来源和字段路径，`getMessageKey()` 为 `input.preHandler`，`getRuleName()` 为 `null`，`getPrevious()` 返回原异常。默认消息不拼入原异常文本。

`input.preHandler` 只标识失败阶段。建议用处理器做输入规范化、解码和转换。若处理器调用外部服务，服务异常也会被包装。业务在 `onException()` 中可根据原异常记录故障并决定响应，组件不指定 HTTP 状态码。

处理器正常返回后，按实际失败阶段定位。例如处理器为 `int $id` 返回 `'abc'` 时，消息键是 `type.int`。外层正文解码失败是 `parse.json`，表单字段内自行解码抛出的 `JsonException` 才属于 `input.preHandler`。来源读取、校验回调和 `initialize()` 自身抛出的异常仍按第 1.2 节传播。

#### 容器检查与错误顺序

经预处理和空值匹配后，第 5 步按第 6.6 节检查当前层非 `null` 输入的容器形态。普通数组只要求是数组，允许 JSON 对象和列表。嵌套 DTO 要求对象，`ListItems` 要求列表，不重排下标。HTTP 从 `FILE`、`DI`、`CONTEXT` 直接取得的非 `null` 值按声明类型检查，仅允许第 5.4 节规定的整数转浮点数，不展开服务对象。下表为 HTTP 输入，业务数组校验对空数组的处理见第 6.6 节。

| 声明与输入 | 首个结果 |
| --- | --- |
| 普通形参或 DTO 的 `#[Param] array $ids` 收到 `"123"` | 准备阶段失败。当前层所有 `Func`、跳过条件和同级比较的调用次数均为 0 |
| 普通 `array $ids` 收到 JSON `{}`，显式声明 `IsList` | 准备成功，业务校验失败，规则名为 `IsList` |
| `#[Param(validate: [new NotEmpty()])] #[ListItems]`，输入 `{}` 或 `{"0":"bad"}` | 在列表字段报告结构错误，不转换元素，不执行 `NotEmpty` |
| 同一字段输入 `[]` | 列表形态合法，规则名为 `NotEmpty` |
| `#[Param] SettingsDto $settings` 收到 `[]` 或字符串 | 在 `settings` 报结构错误。若声明 `treatAsNull: [[]]` 且收到空列表，则先按显式 `null` 处理 |
| `#[Param] SettingsDto $settings` 收到 `{}` 或缺键 | 本层规则通过后才进入子字段。缺键时自动创建，提交空对象时 `fieldMissing` 为 `false`，仅父 DTO 登记 `settings` |
| `#[Param(validate: [new Required()])] ?SettingsDto $settings` 显式提交 `null` | 保留 `null` 参加校验，报告 `Required` 失败 |
| `#[Param] #[ListItems(UserDto::class)] array $users` 收到 `[123]` | 本层列表合法，列表规则通过后在 `users[0]` 报元素结构错误 |

#### 提交状态与跳过规则

`hasSet` 表示字段有效提供且解析值非 `null`，按第 5 步的结果计算。补入默认值和自动创建对象都不会让缺失字段变为已设置。

| 输入处理结果 | `fieldMissing` | `hasSet` | 应用声明的默认值 | `hasProvided()` 为真且 `FILTER_PROVIDED` 选中 |
| --- | --- | --- | --- | --- |
| 缺键或命中 `treatAsMissing` | true | false | 是 | 否 |
| 显式 `null` 未被忽略，或命中 `treatAsNull` | false | false | 否 | 是 |
| 其他已提交值，包括 `0`、`false`、`''`、`[]` | false | true | 否 | 是 |

表中导出结果以校验通过且可交付为前提。默认值不能代替 `Required` 所要求的提交。各验证器对默认值的判断见第 6.5 节。

**跳过只结束当前业务规则组。** 跳过不会修改值、提交状态或导出集合，也不会免除结构绑定和类型检查。对象或列表的值只要不为 `null`，即使是 `{}` 或 `[]`，也要检查容器结构并按声明处理子字段或元素。可空字段的值为 `null` 时按第 6.2 节交付。

例如 HTTP 的 `?SettingsDto $settings` 收到空列表 `[]` 时，在执行 `SkipIfEmpty` 之前就会因结构错误失败。若业务要求清空，声明 `treatAsNull: [[]]`，导出带键的 `null`。若要求忽略，声明 `treatAsMissing: [[]]`，导出时排除该键。JSON 输入匹配须区分空列表 `[]` 与空对象 `{}`，上述配置不匹配 `{}`。

输入匹配与业务比较发生在不同阶段。例如 `#[Param] public array $extra;` 未配置原始值处理时，JSON `{}` 与 `[]` 的解析值均为 PHP 空数组，`WhenIn([[]], then: [new IsList()], strict: true)` 对二者都选中 `then`，其中只有 `[]` 能通过 `IsList()`。若配置 `treatAsMissing: [[]]`，只有 JSON `[]` 会在第 3 步被视为缺键。

#### 更新字段的常用配置

下表假设字段可空、默认值为 `null`，没有预处理，且输入能通过后续转换与校验。用 `FILTER_PROVIDED` 导出时，缺键一律不更新。“忽略”表示不导出该键，“清空”表示导出带键的 `null`。有 `preHandler` 时按其返回值匹配。

| 业务需求 | `#[Param]` 的输入配置或校验 |
| --- | --- |
| 允许直接提交 `null` 清空，字符串字段保留空串 | `#[Param]` |
| 忽略 `null`，字符串字段保留空串 | `treatAsMissing: [null]` |
| 密码留空不改，有值时校验长度 | `treatAsMissing: [null, '']`，配合 `Optional` 和 `Length(32)` |
| `null` 和空串都清空 | `treatAsNull: ['']` |
| `null` 忽略，空串清空 | `treatAsMissing: [null], treatAsNull: ['']` |
| 空串忽略，`null` 清空 | `treatAsMissing: ['']` |
| 原始整数 `0` 或表单字符串 `'0'` 不改 | `treatAsMissing: [0, '0']` |
| 原始整数 `0` 或字符串 `'0'` 清空 | 可空字段声明 `treatAsNull: [0, '0']` |
| 频率限制为零表示不限，其余值至少为 10 | 保留 `0`，在整型转换后按下例校验 |

`Optional` 只让解析值为 `null` 的字段跳过本组校验，不改变提交记录。密码示例中的 `treatAsMissing` 负责排除更新键，`Optional` 负责跳过长度检查。同一 DTO 内不同配置的组合效果见第 9.2 节。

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

未配置 `preHandler` 时，`0`、`'0'`、`0.0` 和 `false` 是不同的原始值。`[0, '0']` 也不会匹配 `'+0'`、`'-0'` 或 `' 0 '`，即使它们随后可转换成整数 `0`。上例按转换后的整数判断，表单 `'0'` 和 JSON `0` 均导出 `['queryLimit' => 0]`，`5` 校验失败。不要用宽松比较或 `empty()` 合并这些输入。

### 6.2 调用前的类型与初始化保证

调用方法前，每个形参都必须有值，所有层级的 DTO 映射属性都必须已初始化。未映射属性由业务管理。下表均为 `#[Param]` 形参或映射属性，假设没有额外业务规则。根 DTO 自身不对应输入键。普通数组和列表共用缺键与可空规则，列表另须满足第 5.2 节的结构和元素约束。

| 字段声明 | 缺键 | 显式 `null` |
| --- | --- | --- |
| `string $name` 或 `array $items` | 参数异常 | 参数异常 |
| `?string $name` 或 `?array $items` | `null` | `null` |
| `string $name = 'abc'` 或 `array $items = []` | 声明的默认值 | 参数异常 |
| `?string $name = 'abc'` 或 `?array $items = []` | 声明的默认值 | `null` |
| `SettingsDto $settings` | 按第 5.1 节自动创建，子字段仍须合法 | 参数异常 |
| `?SettingsDto $settings` | `null` | `null` |

第 6.1 节准备成功后，先执行字段规则，再检查最终交付要求。可空对象或列表的值为 `null` 且字段规则允许时直接交付，无需展开。非可空声明不会隐式增加 `Required`。显式 `Required` 仍可拒绝有默认值或能自动创建的缺失字段。

`#[Param] ?string $name` 即使未声明 PHP 默认值，缺键时也显式传入 `null`。`#[Param(validate: [new Optional()])] string $name` 即使跳过本组校验，缺键时仍无合法交付值。

**统一绑定异常。** 所有参数来源共用同一条失败路径。缺键后无法交付、类型或结构不符、显式校验失败，均抛出 `ParamValidateFail`。HTTP 绑定失败不调用当前方法，按第 3.4 节标明方法、来源、外部字段路径和失败原因。`DI`、`CONTEXT` 同样适用。读取来源或调用业务代码本身抛出的异常按第 1.2 节原样传播。HTTP 状态码由业务决定。

只在发生类型转换或结构检查的具体步骤报告该步骤的错误。不得在整段递归绑定或 DTO 构造外统一捕获 `InvalidArgumentException` 或 `TypeError`。例如子 DTO 的 `initialize()` 抛出 `InvalidArgumentException`，三个入口都传播原异常。`preHandler` 的异常仍按第 6.1 节单独处理。

#### 错误定位与消息

`ParamValidateFail` 提供以下查询。业务可按正在绑定的方法和来源处理错误，无需解析消息文本或取得验证器实例。

| 查询 | 返回值 |
| --- | --- |
| `getMethodName(): string` | HTTP 返回前置方法或 action 的最终声明名，保留大小写。业务数组校验固定返回 `validate`。递归时沿用入口方法名 |
| `getSource(): ?ParamFrom` | 业务数组校验始终返回 `null`。HTTP 返回实际命中的来源。解析或上传失败返回发生错误的来源。全部缺键时，只有一个候选就返回该来源，有多个候选则返回 `null` |
| `getFieldPath(): ?string` | HTTP 用外部键，业务数组校验用 PHP 属性名，按第 3.4 节区分字面键和嵌套路径，保留下标，如 `items[1].amount`、`products[0].@id`、`amount.#text`，不含来源前缀。整份正文无法解析等无法定位字段的情况返回 `null` |
| `getRuleName(): ?string` | 实际失败规则的 `ruleName()`，分支内返回具体规则名。解析、预处理、转换、结构或最终交付错误返回 `null` |
| `getMessage(): string` | 返回按本节“默认消息与语言选择”确定的最终文案，适用于所有绑定失败 |
| `getMessageKey(): string` | 稳定的失败原因标识，独立于语言和自定义文案。例 `rule.Min`、`input.preHandler`、`type.int` |
| `getPrevious(): ?Throwable` | 包装处理器异常时返回原始异常，供后端排查。不要将异常链直接返回客户端 |

HTTP 来源按本次读取确定。显式 `null`、命中 `treatAsMissing` 或 `treatAsNull` 仍能定位最先命中的来源。嵌套字段和列表元素沿用根字段的来源，包括在自动创建的对象中检查必填子字段时。若根字段在多个候选中均缺失，根与自动创建的子字段均返回 `getSource() === null`，路径按第 3.4 节使用普通外部键。单一 XML 来源缺键仍按 XML 位置定位。来源自身抛出的异常仍按第 1.2 节原样传播。多个候选均缺键时，候选列表只用于默认诊断。第 12.4 节规定如何在递归中传递，`getSource()` 始终只返回单个来源或 `null`。

框架不为类型错误创建验证器，不提供字段级 `typeErrorMsg`。默认消息不回显实参值，包括密码、会话、私钥及原始报文。以下用例分别断言字段路径、规则名、消息键和最终文案。

```php
class PaymentRequest extends AbstractDto
{
    #[ParamDoc('订单金额，单位为分')]
    #[Param(validate: [
        new Required(errorMsg: '请输入订单金额'),
        new Min(1, errorMsg: '订单金额必须大于 0'),
        new Max(10000, errorMsg: '订单金额不能超过 10000'),
    ])]
    public int $amount;
}
```

| JSON 输入 | `getFieldPath()` | `getRuleName()` | `getMessageKey()` | `getMessage()` |
| --- | --- | --- | --- | --- |
| `{}` 或 `{"amount":null}` | `amount` | `Required` | `rule.Required` | 请输入订单金额 |
| `{"amount":"abc"}` | `amount` | `null` | `type.int` | amount 必须为整数 |
| `{"amount":"0"}` | `amount` | `Min` | `rule.Min` | 订单金额必须大于 0 |
| `{"amount":10001}` | `amount` | `Max` | `rule.Max` | 订单金额不能超过 10000 |
| `{` | `null` | `null` | `parse.json` | JSON 格式错误 |

去掉 `amount` 全部规则后，缺键和显式 `null` 均在交付时失败，`getRuleName()` 均为 `null`，消息键分别为 `field.missing` 和 `field.null`。

#### 默认消息与语言选择

运行时只在失败时解析错误消息。`ValidationMessage::MAP` 按失败原因提供默认模板。先取实际失败规则显式声明的 `errorMsg`，直接返回原文，不替换占位符。没有显式文案时，优先取业务为该键提供的模板，缺少该键才取框架默认模板。解析、预处理、转换、结构和最终交付错误直接从模板开始查找。文案选择不改变 `getMessageKey()`，键中不含来源、字段路径、状态码或输入值。

| 消息键 | 场景 | 默认模板示例 |
| --- | --- | --- |
| `rule.<ruleName>` | 仅显式规则失败，分支内使用具体规则名 | `rule.Min` 对应 `{field} 不能小于 {min}` |
| `parse.json`、`parse.xml` | 正文无法解析或根结构不合法。XML 含 DTD、命名空间、`xsi:nil` 等不支持的文档结构时也使用 `parse.xml`，路径为 `null` | `JSON 格式错误`、`XML 格式错误` |
| `input.xml` | 可定位的 XML 映射错误，例如同一普通字段收到多个节点、包装节点重复或读取的字段含混合内容 | `参数 {field} 的 XML 结构不合法` |
| `input.upload` | 文件上传失败 | `文件 {field} 上传失败` |
| `input.preHandler` | 字段预处理失败 | `参数 {field} 在预处理阶段失败` |
| `type.int`、`type.float`、`type.string`、`type.bool` | 标量无法交付 | `type.int` 对应 `{field} 必须为整数` |
| `type.enum` | 底层值没有对应成员、传入其他枚举成员，或 HTTP 直接注入的非空值不是目标枚举实例 | `{field} 不是有效的枚举值` |
| `type.array`、`type.list`、`type.object` | 数组、列表或对象类型与形态错误 | `type.list` 对应 `{field} 必须为列表` |
| `field.missing`、`field.null` | 缺失后无法交付、显式空值不允许 | `缺少参数 {field}`、`{field} 不允许为 null` |

XML 绑定错误沿用当前方法名和实际来源 `ParamFrom::XML`。先检查文档与根结构，失败报 `parse.xml`。读取字段时，普通节点或包装节点重复报 `input.xml`。包装内的元素名称或内容不符报 `type.list`。其他字段含混合内容、标量含子元素时用 `input.xml`。对象或普通数组仅收到不允许的纯文本时分别用 `type.object`、`type.array`。上述错误的规则名均为 `null`。成功映射后的转换错误、业务规则失败沿用对应的类型键、规则名和消息键。

业务数组校验的 `$messages` 是本次调用的消息键到模板的映射（`array<string, string>`）。优先级依次为规则显式 `errorMsg`、`$messages` 中该键的模板、`ValidationMessage::MAP`。根字段、嵌套 DTO、列表元素及分支共用本次配置，未覆盖的键逐项使用默认模板。不同调用互不影响，消息表不写入 DTO 或扫描缓存。失败直接向调用方抛出异常，不调用控制器的 `validationMessages()` 或 `onException()`，不显示 HTTP 来源或候选列表。

业务模板与默认模板的 `{field}` 使用 `getFieldPath()` 返回的字段路径，规则模板可使用声明的必要配置，如 `{min}` 和 `{max}`。HTTP 默认诊断保留第 3.4 节的方法和来源信息。`Func` 等自定义规则没有专用模板时，使用通用规则失败消息，仍保留实际规则键。

只格式化所选模板实际引用的规则参数。字符串原样插入，数字、布尔值、`null` 和数组按 JSON 展示，保留 `0` 与 `0.0` 的区别。参数无法编码时，整条消息改用 `{field} 校验失败`，沿用默认消息的方法和来源标记。仍抛出 `ParamValidateFail`，保留字段路径、规则名和消息键。没有更早的异常时，`getPrevious()` 返回编码产生的 `JsonException`。显式 `errorMsg` 不参与格式化。

```php
final class OrderMessages
{
    public const EN = [
        'type.int' => '{field} must be an integer',
        'rule.Min' => '{field} must be at least {min}',
        'input.preHandler' => 'Invalid input for {field}',
    ];
}

abstract class OrderApi extends AnnotationController
{
    protected function validationMessages(): array
    {
        return $this->request()->getHeaderLine('X-Language') === 'en'
            ? OrderMessages::EN
            : [];
    }
}
```

`AnnotationController::validationMessages(): array` 默认返回 `[]`。仅在失败且需要模板时调用。按当前请求选语言，无需为每次成功绑定合并消息表。控制器提供的模板、替换后的消息和异常均不能进入 Worker 的定义缓存。示例中 `X-Language: en` 时，非法整数字段使用英文模板。`PaymentRequest` 上显式声明的 `Min` 消息仍为“订单金额必须大于 0”。

文档按第 6.4 节读取规则配置，不读取 `errorMsg`、`ValidationMessage::MAP`、`validationMessages()` 或业务数组校验的 `$messages`。上例 `amount` 的说明为“订单金额，单位为分”，约束为“必须提交且不能为 null、最小值为 1、最大值为 10000”。修改报错文案不会改变这些约束。在线调试失败时展示服务器实际返回的响应。

#### 在同一控制器区分鉴权参数和业务参数

假设 `checkLogin` 用 `#[Param(from: ParamFrom::COOKIE, key: 'token', validate: [new Required()])] string $session` 检查会话，GET 接口 `detail` 用 `#[Param(validate: [new Required()])] string $token` 接收业务令牌。两处外部键和规则名相同。以下为该控制器的异常处理方法，401 和 422 由业务选择。

```php
protected function onException(\Throwable $throwable): void
{
    if ($throwable instanceof ParamValidateFail) {
        if ($throwable->getMethodName() === 'checkLogin') {
            $this->writeJson(401, null, '请重新登录');
            return;
        }

        $this->writeJson(422, null, $throwable->getMessage());
        return;
    }

    parent::onException($throwable);
}
```

| 输入 | `getMethodName()` | `getSource()` | `getFieldPath()` | `getRuleName()` | 响应 |
| --- | --- | --- | --- | --- | --- |
| 缺少 Cookie，查询串有 `token` | `checkLogin` | `COOKIE` | `token` | `Required` | 401 |
| 会话有效，查询串缺少 `token` | `detail` | `GET` | `token` | `Required` | 422 |
| 会话有效，查询串传 `token[]=a` | `detail` | `GET` | `token` | `null` | 422 |

### 6.3 PATCH 与部分更新

**推荐使用 POST 定义更新接口。** 保留 `HttpMethod::PATCH`，与 POST 共用输入处理、校验和导出规则，不增加 PATCH 专属机制。

对于 `#[Param] public ?string $nickname = null;`，`{}` 和 `{"nickname":null}` 在 DTO 属性上都得到 `null`。通过 `toArray(AbstractDto::FILTER_PROVIDED)` 分别得到 `[]` 和 `['nickname' => null]`。如果显式 `null` 也应忽略，在该字段声明 `treatAsMissing: [null]`。需要区分顶层提交状态时使用根 DTO。若只处理已提交的子字段，可直接读取 DTO 形参的提交集合。详见第 4.3～4.4 节。

### 6.4 请求文档、必填判断与规则说明

文档和在线调试共用运行时的字段定义及各 action 生效的前置方法列表。先按来源确定客户端能提交的内容，再判断这些输入是否必填。框架内部的交付要求仍按第 6.2 节执行。

| 来源 | 请求文档与在线调试 |
| --- | --- |
| `GET`、`POST`、`JSON` | 分别展示查询串、表单和 JSON 字段。调试正文按下表构造 |
| `XML` | 展示第 3.5 节的节点、属性、文本和列表元素名。调试时直接编辑完整 XML |
| `ROUTE` | 单独展示路径参数，按外部键替换第 12.5 节文档路径中的 `{key}`。没有对应模板时由调试方填写实际路径，不推断路由，不追加到查询串 |
| `HEADER` | 每个请求头只填写一次原始值。预处理后交付 DTO 时仍展示子字段的结构与规则，不为子字段另设请求头输入框 |
| `COOKIE` | 展示 Cookie 名及其来源优先级。在线调试使用浏览器随请求实际发送的 Cookie，不提供覆盖其值的输入框 |
| `FILE` | 每个字段提供一个单文件选择框 |
| `RAW_POST` | 单独使用时编辑原文。与结构化来源共用时只提交一份正文，不额外生成 `body` 字段 |
| `DI`、`CONTEXT` | 不列为客户端参数，不提供输入框。非可空且无默认值时仍须由服务端提供 |

**调试正文。** 文档生成时直接读取第 3.2 节已检查的 `ActionDefinition::$bodySources`，确定下表的发送方式。无需增加注解，调试的发送方式不改变服务端取值或校验。

| 有效正文来源 | 调试输入与发送方式 |
| --- | --- |
| 无 | 不发送正文，查询串等照常填写 |
| `POST`，可同时有 `RAW_POST` | 默认按字段填写，可切换到已编码的表单原文。两种模式均只发送一份 `application/x-www-form-urlencoded` 正文 |
| `FILE`，可同时有 `POST` | 只提供字段模式。即使未选文件也使用 `FormData`，由浏览器生成 `multipart/form-data` 及边界。不提交未选择的文件 |
| `JSON` | 默认按字段填写，可切换到完整原文。字段模式下没有选中任何正文键时发送 `{}`，使用 `application/json` |
| `JSON` 与 `RAW_POST` | 直接编辑并发送一份完整 JSON 文本，使用 `application/json` |
| `XML`，可同时有 `RAW_POST` | 直接编辑并发送一份完整 XML 文本，使用 `application/xml` |
| 只有 `RAW_POST` | 直接编辑原文，默认 `text/plain`，允许手动指定 `Content-Type` |

只发送当前模式的内容。原文模式保留用户输入的文本，包括空串，不解析后重新序列化，不追加字段或补成 `{}`。需要保留长整数、数字写法、重复表单键、百分号编码或签名覆盖的空白时使用原文模式。字段模式按实际传输格式提供输入。JSON 可以分别提交缺键、`null`、空串和 `[]`。查询串、表单和文件控件不提供原生 `null` 或空列表选项。`ids=` 表示空串，`ids[]=` 表示含一个空串的列表。

字段模式下，GET、POST 表单和 multipart 的文本字段无法表达 `null`、空列表或空对象。即使这些值出现在内部，也应提示具体位置并停止发送。仅勾选的字段参与检查。同一来源的父对象和子字段不能同时填写，JSON 字段模式也遵循此约定。不同来源可以使用同名键。直接填写表单或 JSON 原文时不检查原文结构，查询串仍独立处理。

查询串和表单文本分别按展开后的完整键名查重，限本次发送。两个输入都生成 `settings[name]` 时提示重复并停止发送。文件不占用文本键名。调试页不模拟 PHP 对点号、空格等字符的改名行为。

按各方法实际的读取顺序展示有效来源，保留外部键、类型、缺键时实际使用的默认值（如第 4.1 节的 `roleIds` 展示为整数列表 `[1, 2]`）、`treatAsMissing` 与 `treatAsNull` 的匹配值，区分数字、字符串及枚举成员。同名字段按来源区分。多个方法读取同一来源的同一字段时，按逐层外部键及 XML 读取位置识别相同路径，分别展示各方法的约束。同一来源的相同路径只填写一次，仅顶层请求头名称忽略大小写，嵌套对象及其他来源按原键比较。即使交付类型不同也只发送一份原始值，例如 JSON 字符串 `"7"` 可分别交付给 `string` 和 `int`。约束不兼容时仍分别展示，不推断折中类型或替用户改写请求，可用原文模式指定正文。有 `preHandler` 时标明先预处理、后匹配。`ParamDoc` 说明与示例展示原始输入，PHP 类型展示最终交付要求。例如第 9.1 节的 `permissions` 提交 JSON 字符串，方法接收 `array`。文档不执行处理器，也不推断用户函数的行为。

**调试按原始输入发送。** 未配置处理器时可提供枚举成员选项，选中后按来源填写底层值。有 `preHandler` 时仍展示交付类型、枚举成员及规则，允许按原始格式填写，例如第 5.5 节的 `"SUCCESS"` 或 `"1,2"`。调试器不执行处理器，不根据枚举或规则改写输入，也不限制只能提交合法值。各来源仍遵守上表的发送方式。

多来源字段只标记一次必填性。第 7.1 节 `FormAdminBase` 的 `admin_session` 是一个必填字段，依次查找 `COOKIE → POST → GET`。任何一处提供有效会话即可满足要求，前提是更高优先级的来源均缺键。Cookie 为空串时直接校验该空串。调试时可以填写候选的表单或查询串字段。若浏览器同时发送了同名 Cookie，它仍然优先，调试器不替换或清除它。

HTTP Router 决定 URL 是否匹配，字段必填只描述进入控制器后的绑定要求。在线调试仅替换简单占位符，按路径段编码输入值，保留其余路径和后缀。同名 GET 字段单独生成查询串。即使 `ROUTE` 字段有默认值，模板中缺少必填路径值时也要提示填写并停止发送。`0` 和 `"0"` 均为有效路径值。

分开展示**缺键时的交付值、PHP 类型是否可空、必填条件和其他校验规则**。可空或有默认值只说明类型允许的交付方式，仍需满足业务校验。下表适用于按键读取的字段。`RAW_POST` 遇到空请求体时读到空字符串，是否允许空报文取决于输入处理和校验规则。

| 声明或条件 | 展示 |
| --- | --- |
| 按键读取的客户端字段非可空、无默认值且无法自动创建 | 必填，包括单文件 `UploadFile`。跳过业务规则仍须满足交付要求 |
| 可空字段或有默认值的字段，无额外约束 | 可选 |
| 非空默认列表带有 `ListItems` 元素校验规则 | 无其他必填条件时标注“受校验规则限制”。不试跑元素规则。默认值为 `[]` 或 `null` 时没有元素可校验，按字段自身约束判断 |
| 允许自动创建的非可空嵌套对象 | 形参和属性均标注缺键时自动创建，仍展示子字段约束，缺少必填子字段时创建会失败。外层 `Required` 或 `NotEmpty` 拒绝缺键时不标注自动创建 |
| 最外层无条件执行的 `Required` | 必填，即使有默认值 |
| `WhenIn` 或 `WhenFieldIn` 分支中的 `Required` | 保留分支条件。基础约束已要求必填时仍标必填，否则展示条件必填 |
| `RequiredIf`、`RequiredWith`、`RequiredWithout` | 基础约束已要求必填时仍标必填，否则展示条件必填。触发时要求实际提供非 `null` 值，空串和空列表的限制另看 `NotEmpty` 等规则 |
| `NotEmpty` | 标明非空要求，结合默认值说明缺键时的值 |
| 其他规则可能拒绝缺键后的值或显式 `null` | 保留规则及执行条件。无法静态确定能否通过时标注“受校验规则限制” |

例如下列字段没有额外的跳过条件。右列是运行时验收结果，文档生成器只读取声明，不试跑验证器、调用 `Func`、构造 DTO 或读取容器。

| 字段与规则 | 文档展示 | 缺键时的实际结果 |
| --- | --- | --- |
| `?int $amount = null`，`Min(1)` | 类型可空，缺键补 `null`，受 `Min(1)` 限制 | `Min(1)` 失败 |
| `int $amount = 0`，`Min(1)` | 缺键补 `0`，受 `Min(1)` 限制 | `Min(1)` 失败 |
| `?int $amount = null`，`Optional()`、`Min(1)` | 可省略，解析值为 `null` 时跳过，其他值至少为 1 | 交付 `null` |

例如 `#[Param] #[ListItems] public ?array $items = [];` 允许省略，也接受显式 `null`。若最外层额外声明 `Required`，则必须提供非 `null` 的值。列表文档分别展示容器可空性、元素类型和元素规则。

第 6.5 节的 `CredentialRequest` 中，`certificate` 应展示为“`mode=1` 时必须提交，其他模式允许缺键或 `null`”。生成文档时保留外层跳过条件及 `then`、`else` 的归属，不将分支中的 `Required` 提升到字段最外层。复杂组合按声明展示，无需推导所有输入的逻辑等价式。

#### 按规则组生成说明

`Document\RuleDescription` 只读访问扫描后的 `RuleGroup`。字段规则与 `ListItems::$validate` 分别展示。每组先列出跳过条件，任一命中只结束本组。再按原顺序列出普通规则和分支，分别保留 `then`、`else` 的条件和子组。只声明 `else` 时写明未命中的条件。分支之后的规则仍列在外层。文档遍历两个分支，不调用 `select`、`shouldSkip` 或 `validate`。

| 声明 | 客户端看到的约束 |
| --- | --- |
| `RequiredIf('mode', 0)` | 实际设置 `mode` 且其值为 `0` 时必须提交本字段，默认值不触发 |
| `WhenFieldIn('mode', [0], then: [new Required()])` | `mode` 生效值为 `0` 时必须提交本字段，含缺键补入的默认值 |
| 第 6.5 节 `range` 的 `GreaterThanField('minPrice')` | `max-price` 必须大于 `min-price` |
| `InArray([0, 0.0, '0', false, null])` | 允许值为 `[0, 0.0, "0", false, null]`。按转换后的值严格比较，仅在 `strict: false` 时另标“宽松比较” |

规则说明按同级 PHP 字段名定位目标，按第 3.4 节展示目标的外部位置。同层有同名键时加上来源限定，多来源按候选顺序分别展示。例如，XML 同名属性与子元素分别写作 `@id`、`id`，当前节点文本写作 `#text`，其他来源仍用普通外部键。嵌套引用限于当前对象或列表元素。展示路径不改变取值方式或规则声明。

若条件引用不可见的 `DI` 或 `CONTEXT` 字段，展示“满足服务端条件时必填”等对应约束，不输出内部键、比较值或输入框。比较规则可写为“必须大于服务端提供的值”。具体业务含义由字段 `description` 补充。

`Func` 和未配置说明的自定义规则显示“自定义校验”，自定义跳过条件显示“满足自定义条件时跳过本组”。业务可在字段说明中解释用途，复用规则可按 `ruleName()` 配置文档模板。生成结果不包含回调名、规则对象或内部状态。模板及调用见第 12.5 节。

只有内置比较规则的 `strict: false` 自动追加“宽松比较”。自定义规则和跳过条件的同名属性由业务定义，文档生成器不主动读取它来推断比较方式。

### 6.5 规则组、条件校验与同级引用

**同级指同一个方法内的映射形参，或同一个 DTO 实例内的映射属性。** 第 4.5 节中通过父类或 Trait 引入的映射属性也计入。按最终属性集合检查引用，允许引用排列在后面的字段。字段来源可以不同。每个前置方法、action、嵌套对象和列表元素都有独立的引用范围。前置方法与 action 即使使用同名字段也不能相互引用。

所有声明式跨字段规则，包括分支内的规则，只能引用同层的**其他**映射字段，按 PHP 字段名查找。多目标规则逐个检查。任一目标引用自身、未声明、未映射或使用跨层路径时，扫描阶段抛出 `Annotation` 并指出方法或 DTO、当前字段、规则和目标。已声明但缺失的目标按规则自身语义处理。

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
| 标量或枚举列表 `amounts` 的 `ListItems::$validate` | `WhenIn` 检查当前元素 | `WhenFieldIn('mode', …)`、`GreaterThanField('min', …)` 等跨字段规则。标量元素没有同级命名字段 |
| DTO 列表 `items` 中的 `amount` 属性 | `WhenFieldIn('mode', …)` 读取当前元素的 `mode` | 引用外层 DTO 或另一元素的字段 |

以上检查也覆盖分支内部。列表字段自己的 `validate` 仍可引用该列表所在层的同级字段。

#### 规则组的扫描与执行

字段的 `Param::$validate`、列表的 `ListItems::$validate`、每个 `WhenIn` 和 `WhenFieldIn` 的 `then`、`else` 各自成组。扫描时检查所有组，包括运行时可能永远不会命中的分支。声明错误抛出 `Annotation`，指出字段、规则组及相关规则。

扫描通过后，按 `SkipConditionInterface` 将每组分成 `skipRules` 和 `rules`，各自保留声明顺序。分支节点保留在 `rules` 的原位置，`then`、`else` 分别构建自己的 `RuleGroup`。例如 `[Min(10), Optional(), Max(100), SkipIfIn([0], strict: true)]` 先检查 `Optional → SkipIfIn`，均未命中时才执行 `Min → Max`。不把分支内的跳过条件提到外层。

- **同组规则名唯一。** 同一组中每个 `ruleName()` 只能出现一次。两个 `Min` 或两个 `WhenFieldIn` 即使参数不同也会报错。`WhenIn` 和 `WhenFieldIn` 可各声明一次，分别判断。不同组可复用同名规则。
- **同组必填与跳过互斥。** `Required*`、`NotEmpty` 均不能与实现 `SkipConditionInterface` 的规则同组。即使调换顺序，`[new Optional(), new RequiredIf('mode', 1)]` 仍然报错。分支与外层分别检查。
- **先判断跳过条件（OR）。** 内置和自定义跳过规则均通过 `shouldSkip(ValidateRequest $request): bool` 表达判断结果。按声明顺序检查，任一返回 `true` 就结束本组。`false` 表示本条件未命中，继续检查下一条。未声明跳过规则或全部未命中时，进入普通校验。
- **再执行普通规则（AND）。** 按声明顺序依次执行，遇到分支时先完成选中的组，再继续外层。首条失败立即抛出 `ParamValidateFail`，报告实际失败的规则与字段路径。外层跳过时不进入分支，分支跳过时只结束该分支。第 6.1 节的结构与交付要求始终有效。

**验证器独立实现。** 每个验证器独立完成判断，不实例化或调用其他验证器，也不调用 `ValueConverter` 代替验证。允许判断逻辑重复。例如 `IsBool` 与 `bool` 转换分别实现，共用第 5.4 节的正反例，只有转换会改变值。规则组合和分支调度由 `RuleGroup` 负责。

**验证器状态。** 内置规则只保留配置，每次从当前上下文计算结果，失败时按第 6.2 节解析消息。供文档模板引用的配置声明为 `public readonly`。例如 `TimestampBefore` 保存阈值表达式，每次执行重新求值。自定义验证器、跳过条件及 `Func` 回调允许有状态，同一缓存定义中的实例会跨请求复用。状态隔离由开发者负责，见第 12.2 节。

#### ValidateRequest 的只读查询

内置验证器、`Func` 和自定义跳过条件使用同一份 `ValidateRequest`。以下查询只读本次绑定中已准备的 `FieldValue`。前三个方法省略 `$field` 或传 `null` 时查询当前字段，指定名称时只允许当前层已映射的 PHP 字段名。`containerType()` 无参数，只查询当前字段或当前列表元素。

| 查询 | 结果 |
| --- | --- |
| `value(?string $field = null): mixed` | 解析值，含已补入的默认值。枚举返回底层值，枚举列表返回底层值列表。嵌套 DTO 和 DTO 列表按需返回当前输入容器的数组形式或 `null`，子字段尚未预处理、补默认值或转换类型 |
| `isMissing(?string $field = null): bool` | 有效缺失状态 `fieldMissing` |
| `hasSet(?string $field = null): bool` | 有效提交且解析值非 `null`。结果等价于 `!isMissing($field) && value($field) !== null`，无需调用 `value()` |
| `containerType(): ?string` | 当前有效容器为对象时返回 `'object'`，列表返回 `'list'`，其余值返回 `null`。不暴露内部容器或 `FieldValue` |

上述自引用限制只针对声明式跨字段规则。`Func` 等自定义回调仍可读取当前值，动态引用在执行时检查。查询按 PHP 名精确匹配，不解析外部别名或跨层路径。找不到定义时抛出 `InvalidArgumentException`，不当成缺键。列表的 `ListItems::$validate` 只能查询当前元素，元素下标始终存在，包括默认列表中的下标。元素的 `isMissing()` 始终为 `false`，`hasSet()` 只看该项是否非 `null`，不继承列表字段的缺失状态。上下文不提供原始输入、HTTP 请求、控制器、已构造的当前 DTO 或写入接口。

父层通过 `value()` 或 `value($field)` 读取嵌套容器时，数组保留当前入口的键名。HTTP 按外部键或 XML 位置组织，`validate()` 按 PHP 属性名组织。父层处理器若替换了容器，以返回的内容为准。父层读取只将容器转成数组，不重命名子键。需要依赖映射及转换结果的子字段规则应声明在子 DTO 上。

```php
final class OrderRules
{
    public static function valid(ValidateRequest $request): bool
    {
        $value = $request->value();
        return is_int($value) && $value > 0 && $value % 2 === 0;
    }

    public static function fitsLimit(ValidateRequest $request): bool
    {
        $quantity = $request->value();
        $limit = $request->value('limit');
        return is_int($quantity) && is_int($limit) && $quantity <= $limit;
    }
}

class QuantityRequest extends AbstractDto
{
    #[Param(validate: [new Func([OrderRules::class, 'fitsLimit'])])]
    public int $quantity = 1;

    #[Param(key: 'max_count')]
    public int $limit = 10;
}
```

| `QuantityRequest` 的输入 | 回调内对 `limit` 的 `value / isMissing / hasSet` | 结果 |
| --- | --- | --- |
| `{"quantity":9}` | `10 / true / false` | 通过，默认上限参与比较 |
| `{"quantity":1,"max_count":"0"}` | `0 / false / true` | `quantity` 的 `Func` 失败 |
| `{"quantity":1,"max_count":"bad"}` | 不调用 | `max_count` 转换失败 |

另用 `?int $limit = null` 单独验证查询。缺键为 `null / true / false`，显式 `null` 为 `null / false / false`。回调按自己的约定处理空值。

例如一个保存显示偏好的 JSON 接口，允许空对象或只包含布尔开关 `compact` 的对象。普通形参使用 `Func` 同时检查容器形态和字段内容。

```php
final class PreferenceRules
{
    public static function valid(ValidateRequest $request): bool
    {
        if ($request->containerType() !== 'object') {
            return false;
        }
        $value = $request->value();
        return $value === [] || (count($value) === 1 && is_bool($value['compact'] ?? null));
    }
}

class PreferencesController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function save(
        #[Param(validate: [new Func([PreferenceRules::class, 'valid'])])]
        array $settings,
    ): void {
        $this->writeJson(200, $settings);
    }
}
```

提交 `{"settings":{}}` 或 `{"settings":{"compact":false}}` 时通过，分别交付 `[]` 和 `['compact' => false]`。提交 `{"settings":[]}` 时，`value()` 也返回 `[]`，但 `containerType()` 为 `'list'`，在 `settings` 报 `Func` 失败。只要求对象结构时直接用 `IsObject`。

#### 自定义规则与跳过条件

只用一次的判断可直接使用上面的 `Func`。需要复用规则名或消息时，普通规则继承 `Validator\AbstractInterface\AbstractValidator`，跳过条件实现同目录的 `SkipConditionInterface`。`ValidateRequest` 位于 `Validator`，提供本节列出的四个只读查询。下面两个业务类不计入内置规则数量。

**自定义验证器的构造约定。** 没有额外配置时直接继承父类构造器。自行声明构造器时，开发者须调用 `parent::__construct($errorMsg)` 初始化消息属性，即使未提供文案也传入 `null`。与 `Func` 回调一样，扩展实现由开发者负责。框架不检查属性是否已初始化，不补写消息，也不把扩展实现错误转换为参数校验失败。

```php
abstract class AbstractValidator
{
    public function __construct(public readonly ?string $errorMsg = null) {}

    abstract public static function ruleName(): string;
    abstract public function validate(ValidateRequest $request): bool;
}

interface SkipConditionInterface
{
    public static function ruleName(): string;
    public function shouldSkip(ValidateRequest $request): bool;
}

final class MerchantAccount extends AbstractValidator
{
    public function __construct(
        public readonly string $prefix = 'M',
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string { return 'MerchantAccount'; }

    public function validate(ValidateRequest $request): bool
    {
        $account = $request->value();
        return is_string($account)
            && str_starts_with($account, $this->prefix)
            && preg_match('/^[0-9]{6}$/D', substr($account, strlen($this->prefix))) === 1;
    }
}

final class SkipImportedAccount implements SkipConditionInterface
{
    public static function ruleName(): string { return 'SkipImportedAccount'; }

    public function shouldSkip(ValidateRequest $request): bool
    {
        return $request->value('imported') === true && $request->isMissing();
    }
}

class MerchantAccountInput extends AbstractDto
{
    #[Param(from: ParamFrom::CONTEXT, key: 'imported')]
    public bool $imported = false;

    #[Param(validate: [
        new SkipImportedAccount(),
        new MerchantAccount(errorMsg: '商户账号应为 M 加六位数字'),
    ])]
    public ?string $account = null;
}
```

在 JSON 接口中使用 `MerchantAccountInput`。Context 的 `imported` 为 `true` 且缺少 `account` 时跳过本组，交付 `null` 且未提交。显式 `null` 仍校验。普通请求缺键、显式 `null` 或传 `"A1"` 时均报告 `rule.MerchantAccount`，使用示例中的显式文案。`"M123456"` 通过。去掉显式文案时按第 6.2 节查模板。两种扩展均须满足同组规则名唯一的要求，跳过条件也参与互斥检查。执行骨架见第 12.4 节。

#### 同组多个跳过条件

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
| `RequiredIf('mode', 1)` | 已设置的模式匹配时要求提交当前字段 | `mode=0` 且缺 `x`，或 `mode=1, x=''` | `mode=1` 且缺 `x` 或 `x=null` |
| `RequiredWith(['a', 'b'])` | 任一目标已设置且非空时要求配套字段 | `a='', b=null` 且缺 `x` | `a=0` 且缺 `x` |
| `RequiredWithout(['a', 'b'])` | 任一目标未设置或为空时要求备用字段 | `a=0, b=1` 且缺 `x` | 仅传 `a=1`，或 `a=1, b=''` 且缺 `x` |

**四条必填规则对当前字段的要求相同。** `Required` 无条件检查，后三条按表中的目标条件触发。触发后只判断当前字段的 `hasSet`，即 `!fieldMissing && preparedValue !== null`。未触发时该条通过，后续规则仍执行。目标字段的触发条件保持独立，多目标按“任一”判断。例如 `a=1` 且缺 `b` 时，`RequiredWith` 和 `RequiredWithout` 都会触发。

| 当前字段状态 | `Required` 或已触发的条件必填规则 | `NotEmpty` |
| --- | --- | --- |
| 缺键或视为缺失，默认值为 `'A'` | 失败 | 通过 |
| 缺键且无默认值，或显式 `null` | 失败 | 失败 |
| 提交 `''` 或 `[]` | 通过 | 失败 |
| 提交 `0`、`'0'` 或 `false` | 通过 | 通过 |

表中各项均以输入处理和类型转换成功为前提。要求实际提交且非空时可同时声明 `Required` 和 `NotEmpty`。若非空要求只适用于某一模式，将两条规则放进同一选中分支。直接在 `RequiredIf` 后追加 `NotEmpty` 会让未触发的模式也执行非空检查。

| 规则 | 场景与跳过条件 | 命中，跳过本组 | 未命中，继续判断 |
| --- | --- | --- | --- |
| `Optional()` | 可选备注，解析值严格等于 `null` | 缺键且默认值为 `null`、`x=null` | `x=''`、`x=0`、缺键且默认值为 `0` |
| `OptionalIfFieldUnset('a')` | 区间两端可一起省略，当前和目标都未设置 | 都缺键，或 `a=null` 且缺 `x` | `a=0` 或 `x=0` |
| `OptionalIfFieldSet('a')` | 已有模板时允许省略配置，当前未设置且目标已设置 | `a=0` 且缺 `x` | 都缺键，或 `a=1, x=''` |
| `OptionalIfFieldIn('mode', [1, 2])` | 指定模式允许省略凭据，当前未设置且目标已设置并命中 | `mode=1` 且缺 `x` | 都缺键、`mode=3` 或 `mode=1, x=''` |
| `OptionalUnlessFieldIn('mode', [1, 2])` | 凭据未设置时，若模式未设置或不在集合内就跳过 | 都缺键，或 `mode=3` 且缺 `x` | `mode=1` 且缺 `x`，或 `mode=3, x=''` |
| `SkipIfEmpty()` | 只看解析值，和 `NotEmpty()` 的非空判断互补 | `null`、`''`、`[]`，包括补入的空默认值 | `0`、`'0'`、`false`、缺键但补入非空默认值 |
| `SkipIfIn([0], strict: true)` | `0` 表示不限，当前解析值命中集合，包含补入的默认值 | `x=0`、缺键且默认值为 `0` | `x=null`、`x=1`、解析值为字符串 `'0'` |

四条带同级条件的可选规则都要求当前字段未设置。即使目标满足条件，只要当前字段已设置，就要继续检查。未命中本身不会产生必填错误。`OptionalIfFieldIn` 和 `OptionalUnlessFieldIn` 的集合比较均支持 `strict`，默认 `true`。

**可选规则的组合。** `Optional()` 在解析值严格等于 `null` 时跳过本组，等价于 `SkipIfIn([null], strict: true)`。跳过不修改提交状态，显式清空仍可进入 `FILTER_PROVIDED`。

- 默认值为 `null` 或未声明默认值时，`Optional()` 已覆盖四条条件可选规则的跳过范围。例如 `?string $certificate = null` 上同时声明 `Optional()` 和 `OptionalIfFieldIn('mode', [1])`，缺键时任何模式都会跳过。若只允许指定模式跳过，应去掉 `Optional()` 并保留需要执行的业务规则。
- 有非空默认值时不能照搬上述简化。例如 `int $limit = 0` 缺键，`Optional()` 未命中，`OptionalIfFieldUnset('mode')` 在 `mode` 也未设置时仍可命中。
- `SkipIfEmpty()` 已覆盖 `Optional()` 的跳过范围。两者同组时可省略后者。

跳过条件的范围可以重叠。只要符合本节的唯一性与互斥要求，就按同组 OR 语义判断。

#### 条件分支

`WhenIn` 读取当前字段的解析值，`WhenFieldIn` 读取另一个同级字段的解析值。两者都允许补入的默认值参与判断，选中的规则始终校验被标注的当前字段。

```text
WhenIn(array $values, array $then = [], array $else = [], bool $strict = true)
WhenFieldIn(string $field, array $values, array $then = [], array $else = [], bool $strict = true)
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

下面的凭据示例分别声明两个分支，允许同名规则出现在不同组。模式 1 要求提交凭据并满足长度，其他模式允许不填，但主动提交的非 `null` 凭据仍需满足长度。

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
| 两项都缺失 | `''` | 长度失败 | 必填通过，长度失败 |
| 仅卡号有值 | `''` | 必填通过，长度失败 | 必填通过，长度失败 |
| 两项都有非空值 | `'abc'` | 长度失败 | 长度失败 |
| 任意组合 | `'abcdef'` | 通过 | 通过 |

`WhenIn` 只控制长度检查，不跳过同组的必填规则。这里显式写出默认值 `strict: true`，防止空串与 `null` 宽松匹配后漏掉长度检查。即使条件必填已触发，提交 `''` 也由 `MinLength` 报错。同组仍禁止将 `Optional()` 与 `Required*` 搭配。

#### 条件必填与清空权限

```php
class UpdatePermissions extends AbstractDto
{
    #[Param(validate: [new InArray([0, 1], strict: true)])]
    public int $mode;

    #[Param(validate: [new RequiredIf('mode', 1, strict: true)])]
    #[ListItems(type: ParamType::INT)]
    public ?array $permissions = null;
}
```

| JSON 输入 | 结果 |
| --- | --- |
| `{"mode":0}` | 条件未触发，交付 `null`，`hasProvided('permissions')` 为 `false` |
| `{"mode":1}` 或 `{"mode":1,"permissions":null}` | `RequiredIf` 失败 |
| `{"mode":1,"permissions":[]}` | 通过，`toArray(AbstractDto::FILTER_PROVIDED, only: ['permissions'])` 返回 `['permissions' => []]`，业务可清空权限 |
| `{"mode":1,"permissions":["7"]}` | 通过，交付 `[7]` |
| `{"mode":1,"permissions":["x"]}` | 在 `permissions[0]` 转换失败，尚未执行 `RequiredIf` |

#### 统计范围决定可用字段

下游统计要求通道编号非零，商户编号必须为空。下例用普通形参表达这两项条件，省略其他查询字段。分支只负责输入约束，模块权限和数据归属仍由业务检查。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: [ParamFrom::GET, ParamFrom::POST])]
public function successRate(
    #[Param(validate: [new InArray(['merchant', 'agent'])])]
    string $statisticsScope = 'merchant',

    #[Param(validate: [new WhenFieldIn(
        field: 'statisticsScope', values: ['agent'],
        then: [new Required(), new Different(0)],
    )])]
    ?int $cId = null,

    #[Param(validate: [new WhenFieldIn(
        field: 'statisticsScope', values: ['agent'],
        then: [new Equal(null)],
    )])]
    ?int $merchantId = null,
): void {
    // 按统计范围检查权限和数据归属，再查询统计结果。
}
```

`Different(0)` 排除零，若要求正整数则改用 `Min(1)`。`Equal(null)` 限制解析值，允许缺键和显式 `null`。如果要求有效缺键，可改用 `Func` 查询 `isMissing()`。若必须先拒绝无权限的请求，再报告字段冲突，应把相应检查放在业务要求的执行阶段，参见第 7.4 节。


#### 默认值与提交状态的对照

例如 `int $limit = 0` 同时声明 `Min(1)` 和下列一种跳过规则。同级 `mode` 已声明但未提交。

| 跳过规则 | 缺少 `limit`，默认值为 `0` | 显式提交 `limit=0` |
| --- | --- | --- |
| `Optional` | 解析值非 `null`，`Min(1)` 失败 | `Min(1)` 失败 |
| `SkipIfEmpty` | 默认值 `0` 非空，`Min(1)` 失败 | `0` 非空，`Min(1)` 失败 |
| `OptionalIfFieldUnset('mode')` | 两个字段均未设置，跳过并交付 `0` | 当前字段已设置，`Min(1)` 失败 |

只有最后一行在缺键时跳过，默认值 `0` 不进入 `FILTER_PROVIDED`。若改为 `int $limit = 5` 配合 `SkipIfEmpty()` 和 `Min(10)`，缺键和显式提交 `5` 均在 `Min` 失败。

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

订单金额区间的两端都缺失时不更新，均为 `0` 时表示不限。启用限制时必须同时提交上下限，并满足 `0 < minOrderAmount < maxOrderAmount`。保留 `0` 参与分支判断。

多个支付渠道共用相同字段和校验时，用 PHP Trait 一起复用。字段作为使用该 Trait 的 DTO 自身属性参与扫描，无需额外的规则集合注解。

```php
trait HasOrderAmountLimit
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

class OrderLimits extends AbstractDto
{
    use HasOrderAmountLimit;
}

class UpdateMerchantLimits extends AbstractDto
{
    use HasOrderAmountLimit;

    #[Param(validate: [new Min(1)])]
    public int $merchantId;
}
```

本例将原始 `null` 和空串视为缺失。处理后两端都缺失时不更新，只有一端有值时校验失败。`'0'` 与 `0` 经过整数转换后组成合法的零值区间。`0 / 100` 和 `10 / 10` 均失败，`10 / 20` 通过。

`OrderLimits` 接收 `{"minOrderAmount":10,"maxOrderAmount":20}`，`UpdateMerchantLimits` 另传 `"merchantId":7`。两者都在各自的同级字段中查找上下限。第二个 DTO 更新时使用 `only: ['minOrderAmount', 'maxOrderAmount']` 排除定位字段，得到相同的两项更新值。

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

    #[Param]
    #[ListItems(PriceRangeDto::class)]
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
| `Enum(OrderStatus::class, strict: true)` | 校验值枚举，第 5.4 节的 `OrderStatus` 包含整数值 `0`、`1`、`2` | `1` | `'1'` |

无值枚举按区分大小写的成员名匹配。`Enum` 只校验，不将标量转成枚举实例。希望交付标量时仍可写 `#[Param(validate: [new Enum(OrderStatus::class)])] int $status`。直接声明 `OrderStatus $status` 时无需重复此规则。

内置验证器的比较参数由业务按解析值的类型填写。例如 `WhenFieldIn('status', [OrderStatus::Paid->value], …)` 可以严格匹配整数 `1`，传 `[OrderStatus::Paid]` 则不能命中。直接 JSON 编码可能把两组参数都显示为 `[1]`，文档按第 12.5 节区分展示。框架不递归改写比较参数，文档生成也不验证条件能否命中。

`Equal` 与 `Different` 的比较参数为 `string|int|float|bool|null $compare`，保留传入的类型。具名调用使用 `new Equal(compare: 1)`、`new Different(compare: null)`。两条规则的文档参数名为 `compare`，规则说明和错误消息模板均用 `{compare}`。例如 `Equal(true, strict: true)` 接受布尔值 `true`，拒绝整数 `1`。`Different(false, strict: true)` 拒绝布尔值 `false`，接受整数 `0`。`Different(null, strict: true)` 拒绝 `null`，接受空串。比较参数的类型与第 5.4 节的请求字段转换相互独立。

所有支持 `strict` 的规则默认 `true`。按转换后的类型严格比较，业务需要宽松比较时在对应规则显式写 `strict: false`。涉及 `InArray`、`NotInArray`、`Equal`、`Different`、`Enum`、`EqualToField`、`DifferentFromField`、`DistinctInArray`、`SkipIfIn`、`WhenIn`、`WhenFieldIn`、`RequiredIf`、`OptionalIfFieldIn`、`OptionalUnlessFieldIn`。这个开关不改变输入转换和 `treatAsMissing`、`treatAsNull` 的严格匹配。

以集合 `[0]` 为例，`InArray` 命中即通过，`NotInArray` 命中即失败，`SkipIfIn` 命中跳过本组，`WhenIn` 命中选 `then`。下表只比较值，涉及 `hasSet` 的规则还须满足第 6.5 节对应的前提。

| 字段声明 | 原始输入 | 解析值 | `strict: false` | `strict: true` |
| --- | --- | --- | --- | --- |
| `int $x = 0` | 缺键或 `"0"` | `0` | 命中 | 命中 |
| `string $x` | `"0"` | `'0'` | 命中 | 未命中 |
| `?int $x = null` | 显式 `null` | `null` | 命中 | 未命中 |
| `bool $x` | `false` | `false` | 命中 | 未命中 |
| `float $x` | `"0"` | `0.0` | 命中 | 未命中 |
| `string $x` | `"00"` | `'00'` | 命中 | 未命中 |
| `string $x` | `""` | `''` | 未命中 | 未命中 |

例如浮点字段比较零值使用 `Equal(0.0)`。编码字段用 `string` 保留前导零，白名单也写字符串。整数值枚举的 `Enum(OrderStatus::class)` 接受整型字段转换后的 `1`，不接受字符串字段的 `'1'`。若列表未声明 `ListItems::$type`，`DistinctInArray()` 允许 `[1, "1"]`，显式使用 `strict: false` 则判为重复。

#### 用枚举表示订单状态

沿用第 5.4 节的 `OrderStatus`。支付回调在已支付时要求提供流水号。`WhenFieldIn` 严格匹配整数 `1`，业务直接使用枚举成员。

```php
class PaymentNotice extends AbstractDto
{
    #[Param]
    public OrderStatus $status;

    #[Param(validate: [
        new WhenFieldIn(
            field: 'status',
            values: [OrderStatus::Paid->value],
            then: [new Required(), new NotEmpty()],
        ),
    ])]
    public ?string $transactionNo = null;
}

$notice = PaymentNotice::validate(['status' => '1', 'transactionNo' => 'T123']);
$notice->status;              // OrderStatus::Paid
$notice->toArray()['status']; // 1
```

`status='0'` 时可以省略流水号。`status='1'` 时，流水号缺失或为 `null` 触发 `Required`，空串触发 `NotEmpty`。`status=99` 在分支执行前报 `type.enum`。若改用上文的 `int` 加 `Enum`，同一输入报 `rule.Enum`。

#### 数值、精度与金额

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `Integer()` | 接受范围同第 5.4 节的 `int`，整数或通过 `FILTER_VALIDATE_INT` 的十进制整数字符串 | `'12'`、`0` | `'01'`、`1.5`、`true` |
| `IsFloat()` | 接受范围同第 5.4 节的 `float`，允许科学计数法，要求结果有限 | `'1.25'`、`'1e3'`、`0` | `'1e999'`、`INF`、`true` |
| `IsNumeric()` | 数字或数值字符串，允许科学计数法 | `'1e3'` | `'12元'` |
| `IsBool()` | 与第 5.4 节的 `bool` 接受范围一致，校验不改变值 | `false`、`1`、`'0'`、`'TRUE'`、`'false'` | `2`、`1.0`、`'yes'`、`' false '`、`''` |
| `AllDigital()` | 仅含数字的编码，保留前导零时用字符串 | `'0012'` | `'-12'` |
| `Min(10)` | 最低金额，含下界 | `10` | `9` |
| `Max(100)` | 单页条数，含上界 | `100` | `101` |
| `Between(1, 10)` | 闭区间内的数量 | `1` | `11` |
| `MultipleOf(5)` | 以正整数 5 为步长的整数数量 | `15`、`'15'`、`0`、`-5` | `16`、`1.5`、`true` |
| `Decimal(2)` | 金额或比率，最多两位小数，允许整数 | `'12.50'` | `'12.501'` |

**数值边界。** `Min`、`Max`、`Between` 和同级数值大小比较先检查参与比较的每个值。接受整数、有限浮点数和符合第 5.4 节有限数值要求的十进制字符串，含科学计数法。`null`、布尔值、非数值字符串、数组、对象、`INF` 和 `NAN` 均失败。

双方均为 PHP 整数范围内的整数或十进制整数字符串时，按整数比较。不得统一强转为 `float`。涉及小数、指数写法或浮点数时遵循 PHP 浮点精度。`Decimal` 只校验格式和小数位数。需要精确比较高精度十进制数时，由业务用自定义规则处理。各验证器独立判断，不改写解析值。

`MultipleOf` 的步长必须是正整数，`0` 或负数在扫描时抛 `Annotation`。被检查的值按第 5.4 节的 `int` 规则判断，仅对通过的整数做取余，拒绝浮点数和小数字符串，不截断。以分为单位的金额可以使用 `MultipleOf(5)` 表达每 5 分一个步长。

| 场景 | 预期 |
| --- | --- |
| `Max(10)` 收到 `null`，`Min(0)` 收到 `'abc'`，`Between(0, 1)` 收到 `false` | 各自在该规则失败。可空字段希望放过 `null` 时显式加 `Optional` |
| `Between(0, 10)` 收到 `'1e1'`、`'1e999'` | 前者按 10 通过，后者失败 |
| 64 位 PHP 下，`string` 字段分别传入 `'9007199254740992'` 和 `'9007199254740993'`，上界为整数 `9007199254740992` | 独立测试各规则。`Max(9007199254740992)` 和 `Between(0, 9007199254740992)` 只接受前者。`Min(9007199254740993)` 和 `GreaterThanField('base')`（`base` 为上界）只接受后者。两次解析值仍为字符串 |
| `MultipleOf(5)` 收到 `'15'`、`15.0`、`'15.5'` | 仅第一项通过。声明 `MultipleOf(0)` 或 `MultipleOf(-5)` 时不进入请求绑定 |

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

上例中 `'-100.01'` 通过精度检查，在 `Min(0)` 失败。JSON 布尔值 `true` 不能转成金额 `'1'`，转换阶段立即失败，不执行 `Decimal` 或 `Min`。需要保留输入格式时，客户端传字符串，字段也声明为 `string`。JSON 数字解码或 `float` 转换可能丢失末尾的零和原始指数写法。必须恰好两位小数时使用 `Regex`。若按最小货币单位传整数，可直接声明 `int` 并配合 `Min(0)`。

**金额要求精确到输入文本时**，仅声明 `string` 仍允许数值转换。JSON 浮点数可能在转换前已损失精度，`Decimal` 无法恢复原文。以下写法用第 5.5 节的严格调用限制解码后的输入类型，不改变通用转换规则。

```php
final class AmountInput
{
    public static function text(string $value): string
    {
        return $value;
    }
}

final class PaymentAmount extends AbstractDto
{
    #[Param(
        preHandler: [AmountInput::class, 'text'],
        validate: [new Required(), new Decimal(2), new Min(0)],
    )]
    public string $amount;
}
```

JSON `"19.90"` 和表单 `amount=19.90` 都保留 `'19.90'`。JSON 数字 `19.90`、`10.00000000000001` 和 `19` 在 `input.preHandler` 失败，字符串 `"19.901"` 在 `Decimal` 失败，显式 `null` 跳过处理器后在 `Required` 失败。处理器只看解码后的类型，超大整数字面量可能已按第 5.3 节解码为字符串。

**浮动金额的文本格式。** 商户配置若允许负数、用 `0` 关闭浮动，并要求整数部分 1～8 位、小数部分最多两位，可在 `string` 字段声明 `#[Param(validate: [new Regex('/^-?[0-9]{1,8}(?:\.[0-9]{1,2})?$/D')])]`。表单 `'0'`、`'-0.01'`、`'99999999.99'` 通过，`'1.234'`、`'1e2'` 和 `'000000001.00'` 失败。最后一项数值为 1，整数部分却有九位。`Decimal(2)` 约束小数位数，`Between` 约束数值范围，两者组合也不能表达整数部分的文本长度。

#### 字符、格式与长度

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `Alpha()` | 纯英文字母 | `'Ab'` | `'A1'` |
| `AlphaNum()` | 英文字母或数字 | `'A1'` | `'A-1'` |
| `AlphaDash()` | 英文字母、短横线或下划线，排除数字 | `'a_b-c'` | `'a_1'` |
| `Regex('/^P[0-9]{3}$/D')` | 自定义订单编码 | `'P001'` | `'P01'` |
| `IsEmail()` | 通知邮箱 | `'a@example.com'` | `'a@'` |
| `IsUrl()` | 默认按 `FILTER_VALIDATE_URL` 校验，不另限协议。传 `['https']` 时仅允许 HTTPS，协议名忽略大小写 | 默认接受 `'http://example.com'`，限定后接受 `'https://example.com'` | 默认拒绝 `'example.com'`，限定后拒绝 `'http://example.com'` |
| `IsIp()` | 默认 `ANY` 接受 IPv4 和 IPv6，`'IPV4'`、`'IPV6'` 只接受相应版本 | 默认接受 `'192.0.2.1'`、`'::1'` | `IsIp('IPV4')` 拒绝 `'::1'`，`IsIp('IPV6')` 拒绝 `'192.0.2.1'` |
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

`DateAfter`、`DateBefore` 及对应的两条同级比较规则按实际时刻严格比较，保留 PHP 日期支持的小数秒精度（至微秒）。`DateDiffWithField` 按实际经过时间比较，允许相等，拒绝负间隔和达到上限的间隔。时区偏移或夏令时变化不改变这一约定。例如起点为 `00:00:00.900`、上限为 60 秒时，同日同一时区的 `00:00:00.100` 失败，`00:01:00.899999` 通过，`00:01:00.900` 失败。

**时间戳。** `Timestamp`、`TimestampAfter` 和 `TimestampBefore` 均要求合法的整数秒时间戳，支持整数及整数字符串。浮点数、小数文本、科学计数法和超出范围的值均失败。例如 `TimestampAfter('1700000000')` 接受 `1700000001`，拒绝 `1700000000.5`、`'1e11'` 和 `'1e999'`。使用时间戳比较规则时无需额外声明 `Timestamp()`。

**动态时间阈值。** `TimestampBefore` 和 `TimestampAfter` 的比较阈值可用固定整数秒，也可用以 `now` 开头、PHP `strtotime` 支持的相对时间表达式，例如 `'now +30sec'`、`'now +30 seconds'` 和 `'now -30 seconds'`。只有规则声明的阈值可以使用表达式，客户端字段仍须满足上面的整数秒约束。

```php
#[Param(
    from: ParamFrom::JSON,
    validate: [new TimestampBefore('now +30sec')],
)]
public int $timestamp;
```

上例用于请求签名的时间检查，只限制上界。若还要限制过早的请求，可同时声明 `new TimestampAfter('now -30 seconds')`。两个比较均不含边界。无效阈值属于声明错误，扫描时抛出 `Annotation`。动态阈值只缓存表达式，每次执行规则时相对于当时的时间求值，不缓存扫描时或上一次执行的结果。

| 同一份规则定义 | 验证时刻（Unix 秒） | 输入 `timestamp` | 预期 |
| --- | --- | --- | --- |
| `TimestampBefore('now +30sec')` | `1700000000` | `1700000029` / `1700000030` | 前者通过，后者等于上界，失败 |
| 复用上行定义 | `1700000001` | `1700000030` | 上界变为 `1700000031`，通过 |
| `TimestampAfter('now -30 seconds')` | `1700000000` | `1699999970` / `1699999971` | 前者等于下界，失败，后者通过 |
| `TimestampBefore('now +30sec')` | 任意 | `'now'` / `'1e3'` | 均不符合整数秒要求 |

#### 结构、去重、上传与自定义

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `IsObject()` | JSON 对象或非列表的 PHP 数组 | `['id' => 1]` | `[1, 2]` |
| `IsList()` | JSON 列表或从下标 0 开始的连续 PHP 列表 | `[1, 2]` | `['id' => 1]` |
| `DistinctInArray(strict: true)` | 输入为数组，元素全部是整数或字符串，按指定比较方式无重复值 | `[1, '1']` | `[1, 1]`、`[null]`、`[false]` |
| `DistinctInString()` | 默认按英文逗号分隔，按原字符串比较，不裁剪。可指定非空分隔符 | `'a,b'`、`'a, a'` | `'a,a'`，指定分隔符 `'/'` 时 `'a/a'` 也失败 |
| `IsFile()` | 默认只要求有效的上传文件对象且上传成功。`maxSize` 按字节计，`allowExt` 按小写扩展名匹配，分别省略时不限制大小或扩展名 | 默认接受成功上传的 `a.jpg`。`IsFile(maxSize: 1024, allowExt: ['png'])` 接受 1024 字节的 `a.PNG` | 默认拒绝路径字符串。上述限制下拒绝 1025 字节的 `a.png` 或 512 字节的 `a.jpg` |
| `Func([OrderRules::class, 'valid'])` | 自定义校验，示例回调要求当前值为正偶数 | `2` | `3` |

**容器形态。** `IsObject` 与 `IsList` 分别以 `$request->containerType() === 'object'` 和 `$request->containerType() === 'list'` 判断。嵌套 DTO 和 `ListItems` 在准备输入时检查对应形态。当 JSON 输入未被替换时，按第 5.3 节区分对象和列表，包括空对象和只有数字键的对象。XML 按第 3.5 节映射，空对象与空包装列表分别为 `object` 和 `list`。处理器返回新值时，以返回值的形态为准。返回 `stdClass` 表示对象，返回 PHP 数组按下述数组规则判定。业务规则读取对象数据时仍使用 PHP 数组。若改用默认值或 `null`，按替换后的值判断，`null` 既非对象也非列表。仅有 PHP 数组时，默认把从下标 0 开始的连续整数键数组及空数组视为列表，其余数组按对象判断。

**业务数组校验的空对象。** `SomeDto::validate($data)` 在预处理和空值匹配后，若嵌套 DTO 属性或 DTO 列表中的单个元素仍为 `[]`，按空对象进入子层。嵌套 DTO 字段的 `IsObject()` 为真、`IsList()` 为假，普通规则仍看到 `[]`，`NotEmpty()` 仍失败。非空连续列表不能代替对象。普通 `array` 和整个 `ListItems` 的 `[]` 仍是空列表。HTTP 中未被输入处理替换的 JSON `[]` 始终按列表识别。

普通业务规则使用解析值。JSON 对象和列表在 `Func` 的校验上下文中均为 PHP 数组，普通长度规则按当前层的元素个数计算。标量、`null`、直接交付的文件和服务实例的 `containerType()` 均为 `null`，两条结构规则都失败。缺键且即将自动创建的子 DTO 在父层规则中仍为 `null`。下表以 `#[Param] public array $extra;` 为例，各规则独立执行。

| 字段输入 | `value()` | `containerType()` | `NotEmpty()` | `Length(1)` | `IsObject()` | `IsList()` |
| --- | --- | --- | --- | --- | --- | --- |
| JSON `{}` | `[]` | `'object'` | 失败 | 失败 | 通过 | 失败 |
| JSON `[]` | `[]` | `'list'` | 失败 | 失败 | 失败 | 通过 |
| JSON `{"a":1}` | `['a' => 1]` | `'object'` | 通过 | 通过 | 通过 | 失败 |
| JSON `{"0":"a"}` | `[0 => 'a']` | `'object'` | 通过 | 通过 | 通过 | 失败 |
| JSON `["a"]` | `[0 => 'a']` | `'list'` | 通过 | 通过 | 失败 | 通过 |
| 仅有 PHP 数组 `[]` | `[]` | `'list'` | 失败 | 失败 | 失败 | 通过 |
| 仅有 PHP 数组 `[0 => 'a']` | `[0 => 'a']` | `'list'` | 通过 | 通过 | 失败 | 通过 |
| 仅有 PHP 数组 `['id' => 1]` | `['id' => 1]` | `'object'` | 通过 | 通过 | 通过 | 失败 |

普通 `#[Param] array` 需要限制容器形态时才额外使用这两条规则。嵌套 DTO 和 `#[Param] #[ListItems]` 自带结构检查，无需重复声明。第 5 节的结构绑定要求始终有效。

`IsObject` 只检查输入形态。普通 `array` 字段接收 JSON `{}` 或 `{"0":"a"}` 后，PHP 数组再编码可能得到 `[]` 或 `["a"]`。`toArray()` 不附带输入形态。需要保留对象表示时由业务明确构造响应对象，需保留原文时使用 `RAW_POST`。

**嵌套数组访问。** 普通 `array` 及未指定元素类型的 `ListItems` 接收 JSON、XML 或预处理器产生的容器时，将其中的 `stdClass` 逐层转为 PHP 数组，保留键、下标和标量类型。首次读取校验值或交付时转换一次，后续复用结果。`IsObject`、`IsList` 仍依据当前字段或元素的准备值判断形态。比如 `{"permissions":{"order":{"create":true},"channels":[{"id":7}]}}` 可直接读取 `$dto->permissions['order']['create']` 和 `$dto->permissions['channels'][0]['id']`。此约定不改变第 4 节直接构造和导出的行为。

去重使用转换后的元素，声明 `ListItems(type: ParamType::INT)` 时输入 `[1, "1"]` 会先转为 `[1, 1]`。`Func` 可使用可调用对象或实例方法，回调接收第 6.5 节的 `ValidateRequest`，返回 `true` 通过，返回 `false` 触发当前字段校验失败。自定义业务逻辑同样遵守本组跳过和同级引用范围。

## 7. 公共字段与控制器生命周期

### 7.1 声明前置方法

#### 一个登录检查

管理后台通常只需一个 `checkLogin`。以下示例把缺少 Cookie、长度不符和会话失效都处理为 401。`findActiveAdmin` 由业务实现，仅在会话有效且管理员可用时返回该管理员。`ProfileController` 只继承一个检查，单独使用时可省略 `order`。这里写出 `10`，便于第 7.3 节的其他子类继续增加检查。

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

若希望缺键或格式不符走统一参数异常，可像下文 `AdminBase` 那样使用 `string $session` 和 `Length(32)`。此时参数校验失败会进入 `onException`，不会调用 `checkLogin`。格式正确但会话失效时才由方法写入 401。两种方式都无需额外的验证失败回调。

#### 只用普通形参的后台表单接口

下面保留后台表单常用的会话读取顺序。基类用一个 `#[Param]` 接收会话，子类分别声明登录、个人信息、订单详情和分页查询。四个接口都使用 POST，只有登录豁免 `checkLogin`。`findAdminBySession`、登录和订单查询由业务实现。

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

例如访问 `list?q=book`，表单只提交有效的 `admin_session`。框架先用 `[$session]` 调用 `checkLogin`，放行后调用原生 `onRequest('list')`，再用 `[1, 'book']` 调用 `list`。三个方法不拼接参数。`profile` 自身没有形参，仍须鉴权。若还要支持 GET 或 JSON 接口，可把公共会话来源改为请求头或 Cookie，见第 9.3 节。

#### 多个普通形参共用一份 JSON 报文

代理接口从同一份 JSON 中读取公共鉴权字段和订单查询条件。`checkSign` 的三个形参共用 `#[OnRequest(paramFrom: ParamFrom::JSON)]`，子类的 `orderList` 只声明自己的两个字段。两个方法独立校验，共用本次分发的 JSON 解析结果。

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

`authenticateAgent` 由业务实现，负责查询账号、按协议确定签名覆盖范围并验签，失败返回 `null`。传入完整原文可保留未映射字段。示例中的时间规则只限制上界，见第 6.6 节。`listOrders` 由业务按已认证的代理查询订单。

以下输入假设验证时刻为 `1700000000`，测试替身接受示例签名。

```json
{"agentAccount":"A1","sign":"demo","timestamp":"1700000000","orderStatus":"2000","extra":"keep"}
```

`checkSign` 收到 `['A1', 'demo', 1700000000]`，验签原文仍含 `extra`。放行后先执行原生 `onRequest('orderList')`，再用 `[1, 2000]` 调用 `orderList`。`profile` 没有业务参数，仍执行同一鉴权。

本例的签名字段位于 JSON 内，绑定 `checkSign` 时就要解析正文。第 3.3 节的回调从请求头取签名，可在解析 JSON 之前拒绝请求。若协议按完整字段集合验签，由业务依照协议处理原文。HTTP 的 `$this->json()` 会独立解码，且不使用第 5.3 节的 `JSON_BIGINT_AS_STRING`。例如在 64 位 PHP 上，数字 `9223372036854775809` 经注解解码保留为字符串，原生方法会得到浮点数。

#### 鉴权信息放在单个 JSON 字段中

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
readonly class OnRequest
{
    public function __construct(
        public ?int $order = null,
        public ParamFrom|array|null $paramFrom = null,
    ) {}
}
```

前置方法必须为 `protected`、非静态，显式返回 `bool`。每个方法只注册一次，遵循第 2.2 节的保留方法限制，不能同时标注 `#[Api]` 或 `#[PreCall]`。按照第 2.3 节检查签名，按第 3.2 节独立解析来源。`order` 保留为第一个参数，`#[OnRequest(10)]` 仍指定顺序。不合规的声明在扫描阶段抛出 `Annotation`。

同一个控制器可以同时使用三种前置方法。每个方法的签名独立。形参模式下，一个嵌套 DTO 和一个 DTO 列表各占一个参数位置。

| 声明方式 | 示例 | 方法收到的数据 |
| --- | --- | --- |
| 单一非可空根 DTO | `checkTenant(TenantRequest $request)` | 已完成校验和初始化的 `TenantRequest` |
| 所有形参均标注 `#[Param]` | `FormAdminBase::checkLogin`、`OrderLookup::checkLogin` | 分别收到会话字符串、`AuthDto` 实例 |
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

上例的租户选择、管理员查询、权限判断、放行策略和日志记录由业务实现。`findActiveAdmin` 只返回指定租户下通过会话检查的有效管理员，失败时返回 `null`。`canAccess` 同时接收具体控制器类名和 action 名，可区分订单和商户各自的 `info`。`allowAction` 接受可空的管理员，拒绝时由业务决定响应。依赖 action 字段和目标记录的检查见第 9.4 节。

### 7.2 继承、重写与排序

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

### 7.3 接口豁免

`Api` 增加 `public array $ignoreOnRequest = []`，扫描时按第 7.2 节的大小写不敏感规则逐项匹配生效方法名。指向同一方法的项自动去重，只豁免一次。指定未知方法、普通方法、原生 `onRequest` 或通配符时扫描失败。不支持用布尔值关闭全部检查。豁免不连带跳过其他方法。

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

| Action | 依次执行的前置方法 | 文档中的公共字段 |
| --- | --- | --- |
| `Auth::login` | `checkTenant` | `x-tenant-id` |
| `Auth::info` | `checkTenant → checkLogin` | `x-tenant-id`、`admin_session` |
| `Auth::update` | `checkTenant → checkLogin → checkPermission` | `x-tenant-id`、`admin_session` |
| `OrderController::list` | `checkTenant → checkLogin → checkMerchant → checkPermission` | `x-tenant-id`、`x-admin-session` |

例如 `Auth::info` 的豁免列表改为 `['checkPermission', 'CheckPermission', 'CHECKPERMISSION']`，最终执行顺序和文档与上表相同。运行时直接使用扫描结果，无需再次匹配名称。

被豁免的方法不读取来源、不校验、不创建 DTO、不执行，也不贡献请求文档、在线调试字段或请求体来源约束。原生 `onRequest` 仍在前面各阶段放行后执行。扫描时缓存每个具体控制器、每个 action 的最终方法列表和字段定义。不同方法的同名参数独立绑定，不覆盖或互相传递。请求数据、DTO 实例和提交集合均不进入该缓存。

豁免时由业务保证剩余方法的依赖成立。上例 `login` 同时豁免登录与权限检查，因为 `checkPermission` 依赖 `checkLogin` 写入的管理员。`info` 只豁免权限检查，仍可读取已认证的管理员。框架不根据属性访问推断或补执行前置方法。

#### 继承后的豁免范围

豁免按方法名作用于具体控制器的最终实现。子类重写 `checkLogin` 后，继承来的 `login` 仍豁免它。子类新增的其他检查默认执行。被豁免的方法仍须满足声明和排序约束，只在生成各 action 的执行列表时被移除。保留方法的相对顺序不变。

多个接口可复用上例的 `self::SKIP_ACCOUNT_CHECKS`。`self::` 指向声明该 action 的类。子类仅重定义同名常量不会改变继承来的注解。需要调整某个接口时，重写该 action 并按第 2.2 节完整声明 `#[Api]`。

例如新增 `checkMerchant` 依赖管理员身份，宜将它声明在商户控制器或商户专用基类中。若加到 `AdminBase`，`Auth::login` 也会执行这项检查，即使它已经豁免 `checkLogin` 和 `checkPermission`。不要依赖框架自动跳过关联方法。

#### 只在特定控制器检查超级管理员权限

沿用第 7.1 节的 `SessionBase`。只有 `Administrator` 新增 `checkSuper`，其他继承同一基类的控制器不受影响。`listAdmins()` 由业务实现。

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

#### 同时支持游客和登录用户

仅当同一接口需要根据登录状态返回不同内容时，才需要把“解析身份”和“要求登录”拆开。本例缺少 Cookie 时允许游客浏览，携带无效会话时返回 401。完全公开的接口连会话也不读取。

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

`findActiveUser`、`productDetail` 和 `favoriteProducts` 由业务实现。`?string $session = null` 允许缺键时传入 `null`，`resolveUser` 仍被调用。`ignoreOnRequest` 才会移除整个前置方法。第 9.3 节列出三种接口的调用和文档结果。

### 7.4 分发与中断

HTTP 4.x 的 `final public function __hook(): void` 是唯一生命周期入口。注解控制器只重写 `protected function __executeAction(?string $action): void`，不调用父类默认执行策略。这样带必填参数的 action 也能被调用，且原生 `onRequest` 只调用一次。

先按第 2.2 节确认 action 已注册。未注册时调用 `actionNotFound` 后立即返回。已注册接口在 `__executeAction` 内依次执行以下步骤。

1. 执行类级 `PreCall`。
2. 将请求实际方法与 `allowMethod` 精确比较。不匹配时抛出 `RequestMethodNotAllow`。
3. 按第 7.5 节向当前实例注入控制器属性一次。
4. 按第 7.2、7.3 节确定的顺序逐个执行 `#[OnRequest]`。每次只绑定、校验当前方法的参数，按需构造 DTO，然后立即调用。只有返回 `true` 才进入下一步。
5. 调用一次原生 `onRequest($action)`。即使没有生效的注解前置方法也执行此步。只传 action 名，返回 `true` 或 `null` 均放行。
6. 绑定和校验 action 参数，按需构造业务 DTO。
7. 执行方法级 `PreCall`。
8. 按位置展开参数并调用 action，忽略返回值。业务方法建议声明 `void`，不强制。

原生 `onRequest` 遵循 PHP 的方法分派规则。到达第 5 步时，框架仅调用最终生效的实现一次。子类重写后如需执行父类逻辑，须自行调用 `parent::onRequest($action)` 并处理返回值。即使所有 `#[OnRequest]` 均已豁免，第 5 步仍然保留。

#### 中断与异常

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

**按需绑定。** 类级回调、属性注入和每个前置方法只能触发当前阶段需要的工作。若前置方法只读取 Cookie 并返回 `false`，即使 action 需要 JSON 且报文格式错误，也不解析 JSON。若前置方法自身需要 JSON，则在调用它之前报告解析失败。解析状态的生命周期见第 3.2 节。

#### 外部回调 PreCall

需要在不同控制器间共用外部回调时可使用 `#[PreCall]`。回调签名固定，仅返回 `false` 时中断，异常处理遵循本节约定。允许 `#[PreCall(new CheckQuota())]` 和 `#[PreCall([new Quota(), 'check'])]` 等实例回调。缓存的闭包会持有对应实例，状态管理见第 12.2 节。

每个具体控制器和每个 action 各允许一个 `#[PreCall]`。使用 `#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]`，不启用重复声明。同一位置重复声明，或在 `#[OnRequest]` 方法上标注 `#[PreCall]` 时扫描抛出 `Annotation`。类级与方法级可以同时存在，各自按下表执行，无需 `order`。

- 类级只读取具体控制器自身的声明。父类声明的类级回调不会自动执行。
- 方法级只读取最终生效的 action。直接继承时保留该方法的回调，重写并重新声明 `#[Api]` 时只使用子类方法上的回调，省略 `#[PreCall]` 即无方法级回调。
- 需要继承的公共检查、排序或逐接口豁免时使用 `#[OnRequest]`。类级 `PreCall` 可与这些前置方法共存。

| 位置 | 回调实参 | 调用时机 |
| --- | --- | --- |
| 控制器类 | `($actionName, $request, $response)` | 第 1 步，检查 HTTP 方法之前 |
| action 方法 | `($request, $response)` | 第 7 步，action 参数绑定成功之后、调用之前 |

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

两个 `X-Demo-*` 请求头仅用于模拟维护和配额结果。`Request`、`Response` 来自 `EasySwoole\Http`。`checkMaintenance` 返回 `false` 时不会读取 `id`。若 `id` 校验失败，`checkQuota` 不执行。两个回调接收 HTTP 请求和响应对象，均不接收已绑定的业务参数或 DTO。`PreCall` 不参与 `OnRequest` 排序、豁免及控制器属性共享。需要声明字段或访问控制器实例的公共检查使用 `#[OnRequest]`。

### 7.5 控制器属性共享与作用域

同一次分发的前置方法、原生 `onRequest`、action、`onException` 和 `afterAction` 使用同一个控制器实例。业务需要复用数据时，在检查成功后显式赋给 `protected` 实例属性，子类直接读取。前置方法的 `bool` 返回值只决定是否继续。

| 第 7.1 节的数据 | 写入时机 | 使用位置 |
| --- | --- | --- |
| `$tenantRequest`，已校验的请求 DTO | `checkTenant` 确认租户可用后保存收到的实例 | `checkLogin` 和子类 `Auth::login`、`Auth::info` 直接读取 `tenantId` |
| `$who`，认证后的业务对象 | `checkLogin` 确认会话有效后保存管理员 | `checkPermission`、原生 `onRequest` 和子类 `Auth::info` 使用同一对象 |
| `$session`，普通形参 | 仅供 `checkLogin` 查询会话，本例不保存 | 不追加到 action 参数，也不进入 action 的请求 DTO |

建议将可能因豁免或中断而没有赋值的共享属性初始化为 `null`。后续方法读取的是当前实例上的实际值。若租户检查通过但登录失败，`afterAction` 可以记录租户 ID，管理员 ID 仍为 `null`。若类级 `PreCall` 已中断，两个值都可能为空。重写前置方法时，子类负责维持后续方法所依赖的属性赋值约定。

框架不自动保存前置参数、DTO 或业务结果，不将其写入 Context，也不增加控制器取值方法。共享值不放入静态属性或扫描缓存。即使多次分发命中同一控制器类，也各自创建实例。未注册 action 或属性注入前中断时，收尾逻辑只能依赖已初始化的属性。

#### 控制器的 Di 和 Context 属性

```php
abstract class TenantOrders extends AnnotationController
{
    #[Di('orderService')]
    protected OrderService $orders;

    #[Context('tenantId')]
    protected ?int $tenantId = null;
}
```

`ControllerSchema` 按具体控制器的最终属性扫描。子类未重写时继承声明，重新声明同名属性时只取新声明，省略注解即取消注入。同一属性只可标注一个 `#[Di]` 或 `#[Context]`。同时标注、静态、只读、私有或从 `AnnotationController` 无法写入的属性均在扫描时抛出 `Annotation`。PHP 8.4 起，只有 getter 的虚拟属性不可注入。具有可访问 setter 的虚拟属性允许注入，赋值时由 PHP 调用 setter。请求 DTO 的映射属性仍按第 4 节禁止属性钩子。

第 7.4 节第 3 步才按注解键向 `Di` 或 `ContextManager` 取值。启用 `strict_types=1`，按普通 PHP 属性赋值，返回 `null` 时也直接赋值。控制器属性不参与参数绑定，不补默认值或执行验证规则。容器抛出的异常和 PHP 赋值错误按原样交给 `onException`，后续业务中断，收尾仍执行。`#[Param(from: ParamFrom::DI)]` 与 `ParamFrom::CONTEXT` 的参数绑定继续遵循第 1.2、3.2 节。

#### Context 的读取时机

`ParamFrom::CONTEXT` 仍是独立的显式参数来源。只有业务主动写入 Context 时，后续读取才可能看到该值。

| 读取方式 | 时机 |
| --- | --- |
| 控制器属性 `#[Context('tenantId')]` | 第 7.4 节第 3 步注入一次。前置方法随后写入同名键不会自动刷新该属性 |
| 前置方法参数或其根 DTO 字段的 `ParamFrom::CONTEXT` | 绑定当前前置方法时读取，可见此前方法显式写入的值 |
| action 参数或其根 DTO 字段的 `ParamFrom::CONTEXT` | 原生 `onRequest` 放行后在第 6 步读取 |

例如业务在 `checkTenant` 中主动写入 `'tenantId' => 7`，后续方法可用 `#[Param(from: ParamFrom::CONTEXT, key: 'tenantId')] int $tenantId` 接收。豁免 `checkTenant` 不清除已有的 Context 键。显式写入的值由业务管理共享范围和清理时机。

## 8. 响应声明与报文示例

`#[Api]` 决定接口准入及请求绑定。`#[ApiResponse]` 描述预期响应，`#[ApiExample]` 描述一个具体业务情景。后两者都是可选的文档注解，可以单独使用、重复声明或全部省略。各自按声明顺序展示，状态码或标题相同也保留，不按名称、状态码或位置配对。直接继承方法时沿用其声明，重写时只取新方法上的注解。

### 8.1 响应结构与媒体类型

`ApiResponse` 描述完整响应，可单独说明状态码、响应头、媒体类型或正文结构。业务决定序列化、写入和重定向。框架不调用响应类构造器，不根据 `writeJson()` 或返回值追加包装字段，也不检查实际输出。响应类可使用普通 PHP 类，无需继承 `AbstractDto`。

以下注解位于 `Attributes`，枚举位于 `Enum`。媒体类型可用常见枚举或自定义字符串，例如 `'application/vnd.api+json'` 或带参数的 `'text/plain; charset=utf-8'`。省略时不从 DTO 推断格式。

```php
enum ContentType: string
{
    case JSON = 'application/json';
    case XML = 'application/xml';
    case TEXT = 'text/plain';
    case HTML = 'text/html';
    case FORM_URLENCODED = 'application/x-www-form-urlencoded';
    case FORM_DATA = 'multipart/form-data';
    case OCTET_STREAM = 'application/octet-stream';
    case PDF = 'application/pdf';
    case CSV = 'text/csv';
    case PNG = 'image/png';
    case JPEG = 'image/jpeg';
    case GIF = 'image/gif';
    case WEBP = 'image/webp';
}

enum ResponseType: string
{
    case OBJECT = 'object';
    case ARRAY = 'array';
    case STRING = 'string';
    case INT = 'int';
    case BOOL = 'bool';
    case FLOAT = 'float';
}

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ApiResponse
{
    public function __construct(
        public string|array|ResponseType|null $schema = null,
        public ResponseType|string|null $items = null,
        public ?int $statusCode = null,
        public ContentType|string|null $contentType = null,
        public array $headers = [],
        public string|Text|Markdown|null $description = null,
    ) {}
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ResponseField
{
    public function __construct(
        public string $name = '',
        public ResponseType|string|null $type = null,
        public ResponseType|string|null $items = null,
        public string|Text|null $description = null,
        public array|string|int|float|bool|null $examples = [],
        public bool $deprecated = false,
    ) {}
}
```

响应类属性与内联 `ResponseField` 都按第 5 节处理说明、示例和弃用标记。`name`、`type`、`items` 只描述响应结构。同一个 PHP 属性同时用于请求和响应时，两个方向各自读取声明，不互相填补。

**位置参数。** `ResponseField` 的第一个参数始终是输出名。属性类型已足够时写 `#[ResponseField] public OrderStatus $status;`，需要指定类型时写 `#[ResponseField(type: OrderStatus::class)] public int $status;`。内联字段写 `new ResponseField('status', type: OrderStatus::class)`。`#[ResponseField(OrderStatus::class)]` 会把类名用作输出名，框架不根据字符串内容猜测用途。

`headers` 为响应头名称到业务说明的映射（`array<string, string>`），例如 `['Set-Cookie' => '登录会话，有效期两小时']`。具体值放入第 8.2 节的响应示例。`statusCode` 表示 HTTP 状态，省略时保持未知，与正文中的业务码无关。

| 声明 | 文档展示 |
| --- | --- |
| `#[ApiResponse(CreateOrderResponse::class)]` | 根对象，字段路径如 `id`。同一类也可配合 `contentType: ContentType::XML` 描述数据字段，XML 节点写法见具体报文 |
| `#[ApiResponse(OrderStatus::class)]` | 根枚举，`type` 为 `int`，`enum` 列出三个成员。实际响应可以是 `1` |
| `#[ApiResponse(items: CreateOrderResponse::class)]` | 根对象列表，路径如 `[].id` |
| `#[ApiResponse(schema: [new ResponseField('result', items: CreateOrderResponse::class)])]` | 根对象中有一个列表，路径如 `result[].id` |
| `#[ApiResponse(schema: [new ResponseField('status', type: OrderStatus::class), new ResponseField('order', type: CreateOrderResponse::class)])]` | 内联对象含枚举字段 `status` 和对象字段 `order`，展开 `order.id` |
| `#[ApiResponse(items: ResponseType::INT)]` | 整数列表，如 `[7, 42]` |
| `#[ApiResponse(items: ResponseType::STRING)]` | 字符串列表，如 `["alipay", "wechat"]` |
| `#[ApiResponse(items: OrderStatus::class)]` | 枚举列表，如 `[0, 1]`。展示第 5.4 节的整数类型及全部成员 |
| `#[ApiResponse(ResponseType::BOOL)]`、`#[ApiResponse(ResponseType::ARRAY)]` | 根布尔值、普通数组。`ResponseType` 只说明根类型，不推断子字段或元素类型 |
| `#[ApiResponse(ResponseType::STRING, contentType: ContentType::TEXT)]` | 纯文本，例如支付通知返回 `success` |
| `#[ApiResponse(statusCode: 302, headers: ['Location' => '支付授权地址'])]` | 描述跳转位置，不自动补正文 |
| `#[ApiResponse(contentType: ContentType::PNG)]`、`#[ApiResponse(statusCode: 204)]` | 分别只声明媒体类型、状态码。未声明结构不代表一定没有正文 |

`ApiResponse` 的 `schema` 描述根值，`ResponseField` 的 `type` 描述字段值。两者都接受 `ResponseType`、具体 `BackedEnum` 类名或响应 DTO 类名。根 `schema` 还接受按声明顺序排列的具名 `ResponseField` 列表，空列表表示未列出字段的对象。仅描述普通数组时用 `ResponseType::ARRAY`。根 `schema` 和 `items` 都省略时保留这条响应及其余说明。

**根列表与字段列表共用 `items`。** 指定后外层类型为 `array`。根 `items` 与 `schema` 互斥，字段 `items` 与 `type` 互斥，即使写 `type: ResponseType::ARRAY` 也属于重复声明。元素可以是 `ResponseType::INT`、`STRING`、`FLOAT`、`BOOL`，或用类名指定具体 `BackedEnum`、响应 DTO。字符串仅用于类名。`ResponseType::ARRAY`、`OBJECT` 不能用作元素声明。声明冲突或无法解析元素时，生成文档抛 `Annotation`，不影响 HTTP 分发。

```php
class MerchantResponse
{
    #[ResponseField(items: ResponseType::INT, description: '角色编号')]
    public array $roleIds;

    #[ResponseField(items: PayChannel::class, description: '支持的支付渠道')]
    public array $channels;

    #[ResponseField(items: CreateOrderResponse::class, description: '最近订单')]
    public array $orders;

    #[ResponseField(
        type: ResponseType::OBJECT,
        description: '按 cId_{通道ID} 索引的通道信息',
        examples: [['cId_7' => ['code' => 'wechat']]],
    )]
    public array $channelInfo;
}
```

`#[ApiResponse(MerchantResponse::class)]` 复用第 5.4 节的 `PayChannel` 和第 8.3 节的 `CreateOrderResponse`。以下是一个实际响应示例。

```json
{"roleIds":[7,42],"channels":["alipay","wechat"],"orders":[{"id":1001,"orderNo":"ORDER20260001"}],"channelInfo":{"cId_7":{"code":"wechat"}}}
```

文档以 `fields` 描述对象属性，以 `items` 描述列表元素。普通数组的 `items` 为 `null`，不根据示例或 PHPDoc 推断类型。生成结构见第 12.5 节。

`orders` 是连续列表，`channelInfo` 用动态键查找，显式声明为 `ResponseType::OBJECT`，以说明和示例展示键名及值。文档不把 `cId_7` 当作固定属性，也不推断所有值的类型。若协议要求空时也返回 `{}`，由业务在序列化时保证。

按下表顺序确定**对象内字段**的类型。属性的 PHP 类型单独提供可空性。有 PHP 类型时 `nullable` 为 `true` 或 `false`。无类型属性和内联字段的 `nullable` 为 `null`，HTML 标注“可空性未知”。显式指定输出类型不改变可空性，`examples` 不参与类型推断。业务控制实际序列化，文档不据此承诺某个键一定出现。

| 响应声明 | 文档结果 |
| --- | --- |
| `items` | 按根列表的规则展开元素。PHP 属性的可空性只描述整个列表，不推断元素是否允许 `null` |
| `type` 为类名 | 具体 `BackedEnum` 展示底层类型及成员，响应 DTO 展开对象属性。内联字段与类属性遵循同一规则 |
| `type` 为 `ResponseType` | 使用指定类型，不再从 PHP 类型推断枚举成员或子字段。可描述日期或自定义序列化后的值 |
| `int`、`float`、`string`、`bool`、`array` 及其可空形式 | 按 PHP 类型展示，普通数组不猜测元素类型 |
| 具体 `BackedEnum` 或其可空形式 | 展示底层 `int` 或 `string`、可空性及成员，见第 12.5 节 |
| 响应 DTO 类或其可空形式 | 递归展开该类的 `ResponseField` 属性 |
| 无 PHP 类型的普通字段，包括直接构造的 `ResponseField` | 默认 `string` |
| 其余无法推断的类型，包括多种非空类型的联合、日期和无值枚举 | 生成文档时报 `Annotation`，指出字段并要求显式声明文档类型 |

例如 `#[ResponseField(description: '订单状态')] public ?OrderStatus $status;` 推断为可空整数，并展示 `Pending`、`Paid`、`Refund` 对应的值。若业务返回成员名，显式声明 `#[ResponseField(type: ResponseType::STRING)]`。根值或列表元素按成员名输出时，同理用 `schema: ResponseType::STRING` 或 `items: ResponseType::STRING`。组件只生成文档，不改写实际响应。

**响应字段展开。** `ResponseSchema` 只在生成文档时检查以下约定。声明错误抛出 `Annotation`，指出所属接口和出错位置。

- 内联字段列表的每一项必须是具名 `ResponseField`，同层名称唯一。显式类名须指向具体有值枚举或可展开的响应类。
- 响应类按第 4.5 节的最终属性原则收集公开、非静态的 `#[ResponseField]` 属性，包含继承和 Trait 引入的属性。子类同名重写只取最终声明，重写时省略标记即取消映射。省略 `name` 时取 PHP 属性名，同层按输出名查重，不跨层查重。
- 每个需要展开属性的响应 DTO 至少有一个公开、非静态且标有 `#[ResponseField]` 的属性。
- 只沿当前展开路径检查循环。再次遇到同一响应类时，保留当前字段及其类型、可空性和说明，停止展开该字段的子属性。退出该层后，其他分支仍可完整展开同一个类。请求 DTO 的循环仍按第 4 节拒绝。

例如 `MenuResponse` 包含 `id` 和标有 `#[ResponseField(items: MenuResponse::class)]` 的 `array $children`。文档展示 `id` 和 `children` 对象列表，在 `children` 处停止。此约定不限制业务实际返回的菜单层数。

**同一状态码下的权限差异。** 同一接口可以依次声明以下两种成功响应。是否返回详细信息由业务鉴权和输出逻辑决定，文档按声明顺序保留两种结构。

```php
#[Api]
#[ApiResponse(
    schema: [new ResponseField('merchantId', type: ResponseType::INT), new ResponseField('appId')],
    statusCode: 200,
    description: '有查看权限，返回应用标识',
)]
#[ApiResponse(
    schema: [new ResponseField('merchantId', type: ResponseType::INT), new ResponseField('hasAppId', type: ResponseType::BOOL)],
    statusCode: 200,
    description: '普通管理员，仅返回是否已配置',
)]
public function merchantInfo(): void
{
    // 业务根据当前管理员权限选择并写入响应。
}
```

#### 实际响应的处理边界

| 调用或返回值 | 结果 |
| --- | --- |
| action 只返回 `'/target'`、数组或 DTO | 不再次分发，不自动序列化或写入正文 |
| 业务调用 `$this->writeJson(201, $result)` | 使用 HTTP 的 JSON 响应。编码异常按第 7.4 节传播，调用方处理写入失败 |
| 业务调用 `$this->response()->redirect('/target')` | 由 HTTP 设置重定向状态和 `Location`，当前请求不再匹配另一条路由 |
| Router 的回调返回非空控制器路径 | HTTP 在创建控制器前选择目标，保留本次匹配的路由参数。回调已自行输出时应停止分发 |

应用只安排一个最终提交方。使用框架服务入口时沿用其提交逻辑，自行接入 Swoole 时见第 13 节。

### 8.2 一个情景中的请求与响应

`Attributes\ApiExample` 把同一情景的请求和响应放在一起。`title` 用于区分情景，`description` 可说明触发条件，每一侧还能单独解释报文。可只给一侧，两侧都省略时生成文档报 `Annotation`。第 5 节的字段级 `examples` 仅随字段展示，不会被自动拼成整份报文。

```php
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ApiExample
{
    public function __construct(
        public ?string $title = null,
        public string|Text|Markdown|null $description = null,
        public ?RequestExample $request = null,
        public ?ResponseExample $response = null,
    ) {}
}
```

以下类型位于 `Bean\Example`。`route` 与 `query` 按外部键分别展示路径值和查询参数，不覆盖接口的路径或来源。`headers` 保存实际头值，类型为 `array<string, string|list<string>>`。一项有多个值时逐行展示，尤其是 `Set-Cookie`。未声明的状态码、请求头和字段不从接口、响应声明或其他示例补入。

```php
readonly class RequestExample
{
    use ExampleBody;

    public const DEFAULT_CONTENT_TYPE = null;

    public function __construct(
        public array|string|Text|null $body = null,
        public ContentType|string|null $contentType = null,
        public array $headers = [],
        public array $query = [],
        public array $route = [],
        public string|Text|Markdown|null $description = null,
    ) {}
}

readonly class ResponseExample
{
    use ExampleBody;

    public const DEFAULT_CONTENT_TYPE = null;

    public function __construct(
        public array|string|Text|null $body = null,
        public ?int $statusCode = null,
        public ContentType|string|null $contentType = null,
        public array $headers = [],
        public string|Text|Markdown|null $description = null,
    ) {}
}

final readonly class JsonRequestExample extends RequestExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::JSON;
}

final readonly class JsonResponseExample extends ResponseExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::JSON;
}

final readonly class FormRequestExample extends RequestExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::FORM_URLENCODED;
}

final readonly class FormResponseExample extends ResponseExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::FORM_URLENCODED;
}

final readonly class XmlRequestExample extends RequestExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::XML;
}

final readonly class XmlResponseExample extends ResponseExample
{
    public const DEFAULT_CONTENT_TYPE = ContentType::XML;
}
```

六个便捷类沿用两个基础类的构造器，只声明各自的 `DEFAULT_CONTENT_TYPE`。第 12.5 节的 `ExampleBody` 提供共用的正文读取和编码逻辑。

| 请求类与响应类 | 默认媒体类型 | 数组正文 |
| --- | --- | --- |
| `RequestExample`、`ResponseExample` | 未指定 | 无默认编码，提供原文或由子类实现编码 |
| `JsonRequestExample`、`JsonResponseExample` | `ContentType::JSON` | 按 JSON 编码 |
| `FormRequestExample`、`FormResponseExample` | `ContentType::FORM_URLENCODED` | 按 URL 编码表单处理 |
| `XmlRequestExample`、`XmlResponseExample` | `ContentType::XML` | 不自动生成 XML，提供原文 |

- **正文。** `null` 表示未提供正文，`''` 表示提供空串。字符串和 `Text` 内容始终按原文展示，不解析、裁剪或重新排版。JSON 的 `'null'`、`'{}'`、`'100.00'` 和 `'"success"'` 均可直接写成原文。可用 `new Text(__DIR__ . '/examples/notify.xml', isFile: true)` 延迟读取文件。
- **编码。** 只有数组才调用示例类的数组编码逻辑。表单沿用 `http_build_query` 的行为，`null` 和空数组字段会被省略。需要保留原始顺序、重复键、空白或签名覆盖的字节时用原文。没有数组编码能力时直接报告错误。
- **媒体类型。** 示例中已有 `Content-Type` 头时保留原值，名称忽略大小写。否则依次使用显式 `contentType`、类默认值。均未指定就不添加。覆盖媒体类型不改变数组编码方式。`ApiResponse::headers` 中的说明不参与该选择。
- **展示。** 示例采用第 1.2 节的边界，允许错误报文和协议搭配。只展示声明的内容，不执行请求、不模拟响应，也不把示例自动填入第 6.4 节的调试表单。

#### 登录与支付通知

同一登录接口可以分别说明会话头的用途和报文中的具体值。支付通知可以只展示响应，也可以配对展示 XML 请求和纯文本响应。以下方法放在已分组的注解控制器内，省略业务实现。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]
#[ApiResponse(
    statusCode: 200,
    contentType: ContentType::JSON,
    headers: ['Set-Cookie' => '登录会话及语言偏好'],
)]
#[ApiExample(
    title: '登录成功',
    request: new FormRequestExample(['account' => 'demo', 'password' => 'example']),
    response: new JsonResponseExample(
        body: ['adminId' => 8],
        statusCode: 200,
        headers: ['Set-Cookie' => ['admin_session=demo; Path=/; HttpOnly', 'language=zh-CN; Path=/']],
    ),
)]
public function login(#[Param] string $account, #[Param] string $password): void {}

#[Api(allowMethod: HttpMethod::POST)]
#[ApiResponse(ResponseType::STRING, contentType: ContentType::TEXT)]
#[ApiExample(
    title: '支付成功',
    description: '订单处理完成后确认收件。',
    request: new XmlRequestExample(
        body: '<order><id>001</id></order>',
        headers: ['X-Signature' => 'example'],
    ),
    response: new ResponseExample('success', contentType: ContentType::TEXT),
)]
#[ApiExample(title: '处理失败', response: new ResponseExample('fail'))]
public function notify(#[Param(from: ParamFrom::RAW_POST)] string $body): void {}
```

### 8.3 订单接口与调用结果

下面是一组独立的 5.x 示例，展示查询参数、请求头、JSON、嵌套 DTO 和对象列表。代码省略命名空间和导入，不依赖上文同名示例。

```php
#[ApiGroup('订单管理', description: '查询和创建订单')]
class OrderController extends AnnotationController
{
    #[Api(description: '订单列表')]
    #[ApiResponse(OrderListResponse::class, contentType: ContentType::JSON)]
    #[ApiExample(title: '查询第二页', request: new RequestExample(query: ['page' => 2]))]
    public function list(OrderListRequest $request): void
    {
        // 使用 $request->page、$request->pageSize 和 $request->orderNo 查询订单。
    }

    #[Api(
        allowMethod: HttpMethod::POST,
        paramFrom: ParamFrom::JSON,
        description: new Markdown(__DIR__ . '/docs/create-order.md'),
    )]
    #[ApiResponse(CreateOrderResponse::class, statusCode: 201, contentType: ContentType::JSON)]
    #[ApiResponse(
        schema: [new ResponseField('message', type: ResponseType::STRING, examples: '购买数量不能小于 1')],
        statusCode: 422,
        contentType: ContentType::JSON,
    )]
    #[ApiExample(
        title: '创建成功',
        response: new JsonResponseExample(
            body: ['id' => 1001, 'orderNo' => 'ORDER20260001'],
            statusCode: 201,
        ),
    )]
    #[ApiExample(
        title: '缺少收货地址',
        request: new JsonRequestExample(
            body: ['items' => [['productId' => 101]]],
            headers: ['x-user-id' => '1001'],
        ),
        response: new JsonResponseExample(['message' => '请输入收货地址'], statusCode: 422),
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
    #[ParamDoc('用户编号', examples: '1001')]
    public int $userId;

    #[Param(validate: [new Required()])]
    public AddressDto $address;

    /** @var OrderItemDto[] */
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(OrderItemDto::class)]
    #[ParamDoc('订单明细', examples: [[['productId' => 7, 'quantity' => 2]]])]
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
    #[ParamDoc('购买数量', examples: 2)]
    public int $quantity = 1;
}

class OrderListResponse
{
    #[ResponseField(description: '订单总数', examples: 12)]
    public int $total;

    #[ResponseField(items: CreateOrderResponse::class, description: '订单列表')]
    public array $items;
}

class CreateOrderResponse
{
    #[ResponseField(description: '订单 ID', examples: 1001)]
    public int $id;

    #[ResponseField(description: '订单编号', examples: 'ORDER20260001')]
    public string $orderNo;
}
```

可将下面的请求示例写入 `docs/create-order.md`，并在同一文件补充成功和失败报文。创建订单时，请求头提供 `x-user-id: 1001`，JSON 请求体如下。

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

文档中 `items[].quantity` 展示购买数量、类型 `int`、默认值 `1`、示例值 `2` 和最小值 `1`。列表响应中的 `items[].id` 与创建响应中的 `id` 均为 `int`，示例值为 `1001`。第 12.5 节直接使用此控制器生成文档。

#### 同一份订单列表的两种响应

以下两个 action 共用 `CreateOrderResponse` 的字段定义。示例用空列表展示实际输出，业务可以换成查询结果。

```php
abstract class JsonResponse
{
    #[ResponseField]
    public int $code;

    #[ResponseField(description: '处理结果', examples: ['成功' => null, '失败' => '订单不存在'])]
    public ?string $msg;
}

class OrderResult extends JsonResponse
{
    #[ResponseField(items: CreateOrderResponse::class)]
    public array $result;
}

#[ApiGroup('Admin.Order')]
class OrderExport extends AnnotationController
{
    #[Api]
    #[ApiResponse(items: CreateOrderResponse::class, contentType: ContentType::JSON)]
    public function rows(): void
    {
        $this->response()->withHeader('Content-Type', 'application/json');
        $this->response()->write('[]');
    }

    #[Api]
    #[ApiResponse(OrderResult::class, contentType: ContentType::JSON)]
    public function wrapped(): void
    {
        $this->writeJson(200, []);
    }
}
```

`rows` 输出 `[]`，`wrapped` 输出 `{"code":200,"result":[],"msg":null}`。共用的外层结构由业务响应类声明，重写 `writeJson()` 后按实际格式调整声明。

## 9. 从真实业务提取的验收用例

样本取自 `pay-api` 的 `App/HttpController`（`904012c`）。254 个直接声明 `#[Api]` 的方法包含 243 个 POST 接口和 11 个 GET 接口，共声明 823 个业务字段。243 个 POST 接口中，190 个至少有一个字段按 GET、POST 顺序读取，涉及 721 个字段。其中 187 个接口的全部业务字段都使用这一顺序。样本中有 51 个字段使用 `NULL_WHILE_EMPTY`，其中 50 个同时声明 `ignorePassArgWhenNotSet: true`。这些数据用于选择高频场景。

业务字段数量不决定绑定方式。样本中有 20 个方法没有业务字段，170 个方法只声明了 1～3 个业务字段。需区分缺键与显式清空时，即使只更新一个字段也适合用 DTO。

以下用例以给出的声明为准，可以用独立控制器和 DTO 验证，无需连接业务数据库。验收关注读取哪个值、是否通过校验、交付和导出哪些字段、调用了哪些方法。示例中的空值策略由具体接口选择。项目当前的取值方式、数据表约束和路由配置不能推导出框架默认行为。

涉及文档的片段和 DTO 用例，放入带 `#[ApiGroup]` 的具体控制器，通过 `#[Api]` 方法验证。单独测试未分组行为时省略 `#[ApiGroup]`。

### 9.1 入口、来源与查询

#### 普通形参的取值与校验

下表使用第 2.3、6.5 节的签名，除标明 POST 的用例外，另列的独立声明均为 GET action。记录业务方法实际收到的参数列表。校验失败时不调用方法。

| 声明与输入 | 预期结果 |
| --- | --- |
| `search` 仅传 `q=book`，另有未声明的 `extra=1` | 位置参数为 `[1, 20, 'book']`，不传入 `extra` |
| `search(#[Param] string $account, #[Param] int $page = 1)` 只传 `account=A` | 交付 `['A', 1]`。另测将 `$page = 1` 写在 `$account` 前的签名，PHP 将其视为必需形参，反射无默认值时缺页码即交付失败，不恢复 `1` |
| `search?page=0&pageSize=bad` | `pageSize` 转换失败，规则名为 `null`。`page` 的 `Min` 尚未运行 |
| `search?page=0&pageSize=50` | 转换全部成功，报告 `page` 的 `Min` 失败 |
| `range?min-price=2&max-price=10`，再将上限改为 `2` | 先交付整数 `[2, 10]`，第二次在 `max-price` 报 `GreaterThanField` 失败。引用名为 `minPrice` |
| `detail(#[Param(validate: [new Required()])] int $id = 1)` 缺键 | 默认值不满足 `Required`。显式传 `id=0` 时交付 `[0]` |
| `filter(#[Param] bool $enabled)` 分别传 `false`、`0`、`off` 三个字符串 | 前两次交付 `[false]`，最后一次转换失败 |
| `batch(#[Param] array $ids)` 收到 `ids[]=1&ids[]=2&other=3` | 只有一个实参 `[['1', '2']]`。不展开数组，不推断元素类型 |
| `find(#[Param(validate: [new MinLength(2)])] ?string $q = null)` 缺键 | `MinLength` 失败。显式在规则组加入 `Optional` 后交付 `[null]` |
| 第 5.2 节 `batchDetail` 分别提交 `ids[]=1&ids[]=2`、`ids[]=0` 和 `ids[]=bad` | 依次收到一个整数列表实参、在 `ids[0]` 报 `Min`、在同一路径报 `type.int`。仅去掉 `ListItems` 后保留原字符串元素 |
| 第 5.2 节 `quote` 提交 POST JSON `{"items":[{"productId":7},{"productId":8,"quantity":2}]}` | 两个独立的 `OrderItemDto`，数量分别为 `1`、`2`，`hasProvided('quantity')` 分别为 `false`、`true`。第二项数量改为 `0` 时在 `items[1].quantity` 报 `Min`。直接提交顶层列表仍失败 |
| 给普通形参或 DTO 属性单独标注 `ListItems`、在 `string` 上附加 `ListItems`，或使用 `ListItems(UserDto::class, validate: [new Required()])` | 均在扫描时拒绝。另测 `#[Param] #[ListItems] ?array $ids = null`，缺键交付 `null`，非连续下标报 `type.list` |

#### 根 DTO 与形参中的嵌套对象

下例放在独立控制器中，复用第 8.3 节的 `AddressDto`。`sender` 与 `receiver` 是同级字段，各自在本对象内校验地址。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function calculateFreight(
    #[Param(validate: [new Required()])] AddressDto $sender,
    #[Param(validate: [new Required()])] AddressDto $receiver,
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
| 分别用第 2.3 节两种 `save` 签名提交 `{"notification":false}` | 根 DTO 的 `notification` 为 `false` 且已提交。形参模式下 `settings` 缺失，自动创建后 `$settings->notification` 仍为 `true`，`$settings->hasProvided('notification')` 为 `false` |
| 对 `#[Param] SettingsDto $settings` 和同类型映射属性分别执行第 5.1 节的必填、非空与跳过用例 | 字段规则与交付结果相同。将 `language` 设为必填，缺键且外层 `Optional` 命中时仍在 `settings.language` 失败 |
| 第 4.4 节 `updatePreferences` 的路由 `id=8`，依次提交 `{}`、`{"settings":null}`、`{"settings":{}}`、`{"settings":{"unknown":1}}` 和 `{"settings":{"notification":false}}` | 前四次不写入，仅最后一次调用 `updateSettings(8, ['notification' => false])`。另用根 DTO `UpdateUserRequest` 重测，显式 `null` 可由 `hasProvided('settings')` 识别并清空 |
| 给根 DTO 增加第二个形参，分别使用普通字段、另一个 DTO、`ROUTE`、`FILE`、`DI`、`CONTEXT`，交换参数位置 | 即使来源互不重叠也在扫描时抛 `Annotation`。把原根 DTO 改成 `#[Param]` 后，所有形参都须标注，每个字段独立遵守来源与结构约束 |

#### 直接交付文件、服务与 Context 对象

用第 3.3 节的 `FileController`，各行独立测试 POST 请求，除指定字段外均提供合法值。

| 声明或输入 | 应断言的结果 |
| --- | --- |
| `create` 上传 1024 字节的文件，再改为 1025 字节 | 首次收到与 `getUploadedFile('file')` 相同的实例，第二次在字段 `file` 上报 `IsFile`。别名 `Upload` 与完整类名等效 |
| `create` 缺文件，或分别传单元素文件数组、部分上传的文件 | 缺失时 `IsFile` 校验失败。后两者在读取阶段失败，均不调用方法 |
| `update` 只提交 `title=A`，另传同名的表单 `fileService`、`loginUser` | 按位置交付 `['A', $service, $user, null]`，服务和用户与实际来源返回的对象分别全等。文档只提供 `title` 和 `cover` |
| `update` 的 `cover` 为 `UPLOAD_ERR_NO_FILE`、`UPLOAD_ERR_PARTIAL` | 前者交付 `null`，后者报 `input.upload`。可空性不掩盖上传失败 |
| `DI` 提供接口实现，`CONTEXT` 提供声明类的子类 | 均通过并保留原实例。任一改为数组或缺少非可空对象时绑定失败，不从数组创建对象 |
| `#[Param(from: ParamFrom::CONTEXT)] SettingsDto $settings` 分别取得已有实例、数组和缺失值 | 仅第一种成功，保留实例和提交集合。后两种均失败，不递归绑定或自动创建。将来源改为 `DI` 结果相同 |
| POST 接口的 `#[OnRequest]` 声明 `#[Param(from: ParamFrom::CONTEXT)] LoginUser $user` | 前置方法收到当前用户实例。来源返回不兼容对象时，前置方法及 action 均不调用 |
| `create(Upload $file)` 缺少注解、`#[Param] Upload $file` 继承 POST 来源、`FILE` 形参声明为数组，或与未标注的根 DTO 混用 | 各自扫描失败。普通形参和根 DTO 文件属性共用第 3.3 节的文件约束 |

#### 通道 DTO 的复用与嵌套验收

使用第 4.5 节的示例。`FormPassageDetail` 和 `ContentOnly` 分别作为独立 POST 表单接口的根 DTO，涉及 `content` 的表单用例除特别说明外均提交 `content=hello`。扫描失败的变体在独立控制器中测试。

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

#### 需要导出筛选条件的订单查询

订单查询允许 POST 请求同时携带查询参数和表单字段。分页直接使用 DTO 属性，查询条件仅导出允许筛选、实际提交且当前值非 `null` 的字段。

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
    public function orderList(OrderQuery $request): void
    {
        $where = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED | AbstractDto::FILTER_NOT_NULL,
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
| 另以 JSON 来源复用 `OrderQuery`，提交 `{"agentId":null,"orderNum":"0"}` | `hasProvided('agentId')` 为 `true`，`$where` 只含 `['orderNum' => '0']`。若只用 `FILTER_PROVIDED`，则还会导出 `agentId => null` |

补充用例覆盖独立形参和来源冲突。

| 声明与输入 | 预期结果 |
| --- | --- |
| `#[Param] ?string $targetUrl = null` 继承上例来源，查询串与表单给出不同值 | 形参接收查询串的值，文档按 GET、POST 排列。业务可使用该形参重定向 |
| `?string $id = null` 的 `#[Param]` 声明 `from: [ParamFrom::GET, ParamFrom::COOKIE], treatAsMissing: ['']`，Cookie 含 `id=7` | 查询串缺键时交付 `'7'`，查询串为 `id=` 时交付 `null` |
| `Api` 或 `OnRequest` 的 `paramFrom` 含 `HEADER` 或 `ROUTE` | 扫描报 `Annotation`，即使未被字段使用。改为在字段上单独指定则合法 |
| 两种 `paramFrom` 与字段 `from` 分别传 `[]`、`[GET, GET]` 或含非枚举元素的数组 | 均在扫描时报 `Annotation`，指出声明位置 |
| 三处分别传 `[3 => GET]` 和 `['first' => COOKIE, 2 => GET]` | 规范化为 `[GET]` 和 `[COOKIE, GET]`。必填字段全部缺键时前者 `getSource()` 为 `ParamFrom::GET`，后者为 `null` 且默认消息按 COOKIE、GET 排列 |
| 字段来源为 `[GET, CONTEXT]`、`[DI, HEADER]`、`[RAW_POST, GET]`、`[ROUTE, GET]` 或 `[FILE, POST]` | 均在扫描时拒绝。不同字段分别使用 `POST` 和 `FILE` 时允许上传 |
| `x-channel` 提供 `['', 'web']`，读取键为 `X-Channel`，候选顺序为 HEADER、GET，查询串也有值 | 命中首值 `''`。若配置 `treatAsMissing: ['']` 则按缺失处理，不再读取第二个值或查询串 |
| 同一方法两个字段分别读取 `HEADER.X-Id` 和 `HEADER.x-id` | 扫描失败。改为 `ROUTE.id` 和 `GET.id` 后独立取值 |
| 分别使用 `DI`、`CONTEXT`，返回值类型与字段声明一致 | 返回 `null` 时按缺失处理。返回 `0`、`false` 或 `''` 时保留键和值，除非命中显式输入处理规则 |
| `#[Param] #[ListItems(type: ParamType::INT)]` 继承 `[GET, COOKIE]`，或直接声明 `from: ParamFrom::CONTEXT` | 均在扫描时抛出 `Annotation`。前者显式覆盖为 `GET` 后，查询参数 `ids[]=1` 交付 `[1]` |
| POST JSON 的订单号按第 5.3 节分别用字符串形参和 DTO 字段接收 | 两个相邻的超长整数交付为两个不同的十进制字符串。改用 `int` 后，两种模式均在 `JSON.orderNo` 失败 |
| 同一 DTO 分别用于默认来源为 `JSON` 和 `[GET, POST]` 的两个 POST 接口 | 两个接口各自继承来源。交换扫描及调用顺序，文档和交付结果保持不变 |
| 第 3.1 节的 `MerchantController::search` 收到查询串 `page=2`、表单 `page=3&keyword=book` 和请求头 `x-channel: web` | `self::FORM_SOURCES` 与内联数组等价。交付 `2`、`'book'`、`'web'`。同名表单字段不能覆盖请求头 |

#### 表单内的 JSON 字符串

`Administrator::updateAccessModule` 使用表单传递权限配置。可将形参声明为 `#[Param] string $permissions`，接口使用 `allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST`。以表单解码后的字段值为准。

| `permissions` 表单值 | 框架交付 | 业务处理 |
| --- | --- | --- |
| `{"view":1}` | 原样交付字符串 | 解码并检查权限键和值 |
| `{` | 仍交付字符串，不触发 JSON 请求体解析 | 业务可拒绝格式错误的配置 |

也可在绑定阶段要求权限配置为 JSON 对象。第 5.5 节的 `InputHandler::permissions` 保留对象形态，由返回类型 `\stdClass` 限定根节点。按第 6.6 节将对象交付为 PHP 数组，业务仍须检查权限键、取值与授权。若直接解码成关联数组，`{}` 和 `[]` 都会得到 `[]`，此后无法区分。以下两个接口分别接收表单权限和批量编号。`savePermissions`、`applyBatch` 由业务实现。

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
    public function batch(BatchIds $request): void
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
| `ids` 为 `{"0":"1"}` | 按第 5.3 节传入 `stdClass`，处理器只接受字符串或数组，在 `ids` 报预处理失败 |

#### 表单列表与嵌套对象

以下接口采用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]`，唯一形参为 `BatchForm $request`。`SettingsDto` 沿用第 5.1 节的声明。表单以 HTTP 提供的数组为准，示例直接展示方括号以便阅读。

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

#### XML 映射验收

以第 3.5 节的订单报文为基准，每行独立变更，其他输入均合法。除多来源对照外，自动绑定 XML 的字段错误断言 `getSource() === ParamFrom::XML`、当前方法名和表中路径，失败后不调用该方法。

| 输入或声明 | 预期结果 |
| --- | --- |
| 原报文，将根名改为 `request`，另将 `orderNo` 改为普通文本 | 三次结果相同。`001` 保留前导零，CDATA 与普通文本等价。未声明的普通兄弟字段忽略 |
| `quote` 的根属性 `currency` 缺失、`currency=""`，两次均给文本 `19.90` | 缺失报 `@currency` 的 `field.missing`。属性存在但值为空时交付 `''`。另用 `string` 文本字段测试前后空格保留 |
| `amount` 缺失、`<amount/>`、`<amount currency="USD">0</amount>` | 依次为自动创建且两层都未提交、`amount.#text` 的 `rule.Decimal`、币种 `USD` 和文本 `'0'`。仅移除 `Decimal` 后，空节点交付 `''` 且两层都已提交 |
| 单独测试 `?SettingsDto $settings = null`，其子字段 `language` 声明 `Required` | 缺节点交付 `null` 且未提交。`<settings/>` 和只含格式化空白的节点都进入子层，在 `settings.language` 报 `Required`。非空文本报 `type.object` |
| 上例改为非可空 `SettingsDto $settings`，缺少节点，根另有 `<language>en</language>` | 自动创建时仍执行子字段规则，在 `settings.language` 报 `Required`，不读取根的同名节点 |
| 第 3.5 节 `delete`，另在前置方法用 `#[OnRequest(paramFrom: ParamFrom::XML)]` 和未指定来源的 `#[Param]` 声明相同列表，分别测试 | 两处均能实例化 `XmlItem`。两项得到 `[1, 2]`，`<ids/>` 得到 `[]`，缺包装报 `field.missing`，第二项为 `x` 在 `ids[1]` 报 `type.int` |
| 将 `products` 中的商品改为两项，第二项 `id="bad"`，随后删去该属性 | 分别在 `products[1].@id` 报 `type.int` 和 `Required`。单个 `<product/>` 也要在第 0 项执行属性规则 |
| `<products count="3" version="1"><product id="7"/><product id="8"/></products>` | 交付两项，`productId` 依次为 `7`、`8`。忽略包装属性，仍按实际元素校验 |
| `<products/>` 或 `<products count="0"/>`，另测 `<products count="1"><other/></products>`、`<products>1</products>`、正确商品中混入 `other` | 前两种均为已提交的空列表，在 `products` 报 `NotEmpty`。其余均报 `type.list`，不能触发清空操作 |
| 单独测试无包装的整数列表 `#[Param(key: 'id')] #[ListItems(type: ParamType::INT)]` | 无节点为缺键，`<id>1</id>` 得到 `[1]`，两个节点按顺序交付。`<id/>` 报 `id[0]` 的 `type.int` |
| `#[Param] array $config` 读取 `<config><enabled>1</enabled></config>`，再增加同名子节点 | 首次交付 `['enabled' => '1']`。重复时在 `config.enabled` 报 `input.xml`。同样检查两个 `orderNo`、两个包装节点 `products` |
| `<merchant id="7"><id>8</id></merchant>` 分别映射属性和子元素到两个不同的 PHP 字段，外部键均为 `id` | XML 得到两个值，分别以 `merchant.@id` 和 `merchant.id` 定位。换为 JSON 用法时同层键冲突，扫描失败 |
| `Param + XmlItem`、`Param + ListItems + XmlAttribute`、`XmlText` 指定 `key`、`XmlItem('')`、同字段使用多个 XML 标记 | 在构建字段声明时抛 `Annotation`，即使首次使用是业务数组校验 |
| 同层多个 `XmlText`，或同层同时映射 XML 文本与子元素 | `ControllerSchema` 扫描 XML 用法时抛 `Annotation`。单独的 GET 参数与 XML 文本可同时声明 |
| 空正文、损坏的 XML、含 DTD 或命名空间的报文（包括 `xsi:nil`） | `parse.xml`，路径及规则名为 `null`。另测注释和 CDATA 中仅出现 `<!DOCTYPE` 字样时允许。`<order/>` 能解析，按缺键绑定 |
| 开启或关闭 libxml 内部错误收集，初始无错误，连续提交损坏的 XML | 每次均报 `parse.xml`，收集模式不变，`libxml_get_last_error()` 返回 `false`，错误列表为空。若调用方已收集错误，则不清空已有记录，见第 12.4 节 |
| `<amount>10<discount>1</discount></amount>` | `amount` 报 `input.xml`，不拼接成 `101` |
| POST 字段 `#[Param(from: [ParamFrom::XML, ParamFrom::GET], key: 'id', validate: [new Required()])] #[XmlAttribute] int $merchantId` | `<r id="bad"/>` 即使有 `?id=3` 仍报 `XML`、`@id`、`type.int`。改为 `<r/>` 且查询串为 `id=bad` 报 `GET`、`id`、`type.int`。两处均缺时返回来源 `null`、路径 `id`、`rule.Required`，默认消息按顺序列出 XML、GET。同级规则引用该字段时文档展示 `XML.@id → GET.id` |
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

### 9.2 更新、清空与条件校验

#### 同一请求中忽略、清空和写入不同字段

商户编号只定位记录，其余五个字段各自声明空值策略。以下接口接收 JSON，按第 6.1 节处理每个字段。业务用 `FILTER_PROVIDED` 和写入白名单生成一份更新数据，保留需要清空的 `null` 和需要写入的 `0`。

```php
class UpdateMerchant extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $merchantId;

    #[Param(treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = null;

    #[Param(treatAsNull: [''], validate: [new Optional(), new Min(1)])]
    public ?int $proxyId = null;

    #[Param(
        treatAsMissing: [null, ''],
        validate: [new Optional(), new Length(32)],
    )]
    public ?string $password = null;

    #[Param(
        treatAsMissing: [null, ''],
        validate: [new Optional(), new InArray([0, 1])],
    )]
    public ?int $isEnable = null;

    #[Param(
        treatAsNull: [0, '0'],
        validate: [new Optional(), new Min(1)],
    )]
    public ?int $agentId = null;
}

class MerchantUpdates extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(UpdateMerchant $request): void
    {
        $changes = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED,
            only: ['remark', 'proxyId', 'password', 'isEnable', 'agentId'],
        );
        if ($changes !== []) {
            $this->updateMerchant($request->merchantId, $changes);
        }
        $this->writeJson(200);
    }
}
```

`updateMerchant` 由业务实现，负责授权、凭据处理及持久化。以下验收只记录传给该方法的参数与调用次数。`Length(32)` 仅演示该接口的输入长度约束。

```json
{"merchantId":100,"remark":null,"proxyId":"","password":"","isEnable":0,"agentId":0}
```

| 字段 | DTO 属性值 | `hasProvided()` | 业务处理 |
| --- | --- | --- | --- |
| `merchantId` | `100` | true | 单独作为更新条件，白名单排除该键 |
| `remark` | `null` | false | 原始 `null` 按缺键处理，保留原备注 |
| `proxyId` | `null` | true | 空串清空代理编号 |
| `password` | `null` | false | 空串按缺键处理，跳过长度检查，保留原凭据 |
| `isEnable` | `0` | true | 写入整数 `0`，关闭开关 |
| `agentId` | `null` | true | 整数 `0` 解除关联 |

只调用一次 `updateMerchant(100, ['proxyId' => null, 'isEnable' => 0, 'agentId' => null])`。若叠加 `FILTER_NOT_NULL`，两项清空都会丢失。检查 `$changes` 中是否含有某个清空操作时用 `array_key_exists`，`isset` 对值为 `null` 的键返回 `false`。

下表各行都另外提交 `"merchantId":100`。成功且有变更时调用一次 `updateMerchant`。不存在待更新字段时仍调用 action，跳过业务写入。

| 其余 JSON 字段 | `$changes` 或失败结果 |
| --- | --- |
| `{}` 或 `{"remark":null,"password":"","isEnable":null}` | `[]`，不写入 |
| `{"remark":"","proxyId":null,"password":null,"isEnable":"","agentId":"0"}` | `['remark' => null, 'proxyId' => null, 'agentId' => null]` |
| `{"remark":"0","proxyId":"7","isEnable":"0","agentId":12}` | `['remark' => '0', 'proxyId' => 7, 'isEnable' => 0, 'agentId' => 12]` |
| `{"password":"0123456789abcdef0123456789abcdef","isEnable":1}` | 只传入该 32 字节测试值和整数 `1`，键为 `password`、`isEnable` |
| `{"remark":"","proxyId":0}` | `proxyId` 的 `Min` 失败，不调用 action，备注保持原值 |
| `{"proxyId":"","password":"abc"}` | `password` 的 `Length` 失败，不调用 action，不清空代理编号 |
| `{"isEnable":0,"agentId":""}` | `agentId` 未声明空串策略，报 `type.int`，不调用 action，不关闭开关 |

**预处理。** 单独给 `remark` 增加 `preHandler: 'trim'`，提交 `{"merchantId":100,"remark":"   ","password":""}` 时只导出 `['remark' => null]`。若处理器直接返回 `null`，备注也会被忽略。

**嵌套更新。** 另测一个扩展示例，给 `UpdateMerchant` 增加 `#[Param] public ?SettingsDto $settings = null;`，并按第 4.4 节在 action 中单独处理设置。父层白名单仍只选上面的五个字段。先检查 `hasProvided('settings')`，提交 `null` 时清空整份设置，提交对象时从子 DTO 单独导出。例如提交 `{"merchantId":100,"isEnable":0,"settings":{"language":"en"}}`，父层 `$changes` 为 `['isEnable' => 0]`，子层导出 `['language' => 'en']`，保留原有通知设置。

#### 表单输入与有效提交

绑定从 HTTP 实际提供的数据开始。下表只看来源命中，后续 `preHandler`、空值匹配及默认值仍按第 6.1 节执行。

| 客户端实际发送 | 来源中的值 | 初始状态 |
| --- | --- | --- |
| 省略 `x` | 缺键 | 未命中 |
| 表单 `x=` | `''` | 命中 |
| 表单 `x=0`、`x=false` | 字符串 `'0'`、`'false'` | 命中 |
| JSON `{"x":null}`、`{"x":[]}` | `null`、`[]` | 命中 |

例如 `pay-admin` 的通用表单 `getForm()` 会在编码前删除 `null`、空串和纯空白字符串，直接调用 `qs.stringify({x: null})` 则发出 `x=`。前者未提交字段，后者可按声明清空。框架无法从缺键推断用户是否清空过输入框。

将上述 `UpdateMerchant` 单独用于 `paramFrom: ParamFrom::POST` 的表单接口。直接用 `qs.stringify` 编码时，`{remark: null, proxyId: '', password: ''}` 和 `{remark: '', proxyId: '', password: ''}` 都得到 `remark=&proxyId=&password=`。另附 `merchantId=100` 时，两次均导出 `['remark' => null, 'proxyId' => null]`。要保留原备注并清空代理编号，可只发送 `merchantId=100&proxyId=`。协议若需区分显式 `null` 与空串，可采用上面的 JSON 接口。

#### 表单解除代理关联

以 `pay-admin` 支付宝商户直接提交 `proxyId` 取消代理为例，`qs.stringify` 使用当前默认配置。以下表格只列出变动字段，省略每次均提交的 `configId=7`。接口采用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]`。

```php
class UpdateProxyRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $configId;

    #[Param(treatAsNull: [''], validate: [new Optional(), new Min(1)])]
    public ?int $proxyId = null;
}
```

| 客户端值 | 实际表单 | `toArray(AbstractDto::FILTER_PROVIDED, only: ['proxyId'])` |
| --- | --- | --- |
| 省略或 `undefined` | 无该键 | `[]`，保持关联 |
| `null` 或 `''` | `proxyId=` | `['proxyId' => null]`，解除关联 |
| `12` | `proxyId=12` | `['proxyId' => 12]` |
| `0` | `proxyId=0` | 转换成功，`Min` 失败 |
| 字符串 `'null'` | `proxyId=null` | 整数转换失败 |

若另一个接口约定 `proxyId=0` 表示取消关联，可用 `treatAsNull: [0, '0']` 将其交付为 `null`。若业务需要写入整数 `0`，则保留原值，允许下界为 `0`。这两种约定均独立于上例。要明确清空列表，可用 JSON 提交 `[]`，或将列表编码为表单内的 JSON 字符串并声明相应的 `preHandler`。第 6.5 节的 `UpdatePermissions` 收到 `{"mode":1,"permissions":[]}` 时允许清空，缺少 `permissions` 键时 `RequiredIf` 失败。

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
| `{"forbidForeign":2}` | 转换成功，`InArray` 失败 | 不交付 DTO |
| `{"forbidForeign":"abc"}` | 转换失败，不执行 `Optional` 和 `InArray` | 不交付 DTO |

若接口希望拒绝空串，将上例改为 `treatAsMissing: [null]`，其余声明不变。此时 `""` 无法转换为整数，不会执行 `InArray`。若业务允许清空，可声明 `treatAsMissing: [null], treatAsNull: ['']`，同一输入通过校验并导出 `['forbidForeign' => null]`。业务层须自行确认目标属性允许清空。

#### 缺键放行与显式 null 拒绝

`treatAsMissing` 命中后改变提交状态，`Optional` 命中只跳过本组校验。以下三行分别替换同一 JSON 更新 DTO 的 `isEnable` 字段，均用 `FILTER_PROVIDED` 导出。各行都接受整数 `0`、`1` 及其字符串形式并导出整数，`2` 均在 `InArray` 失败。

| 业务约定与声明 | 缺键 | 显式 `null` | 空串 |
| --- | --- | --- | --- |
| 忽略空输入。`#[Param(treatAsMissing: [null, ''], validate: [new Optional(), new InArray([0, 1])])] public ?int $isEnable = null;` | 导出 `[]` | 导出 `[]` | 导出 `[]` |
| 允许清空。`#[Param(treatAsNull: [''], validate: [new Optional(), new InArray([0, 1])])] public ?int $isEnable = null;` | 导出 `[]` | 导出 `['isEnable' => null]` | 导出 `['isEnable' => null]` |
| 缺键时业务默认关闭。`#[Param(validate: [new InArray([0, 1])])] public int $isEnable = 0;` | 属性为 `0`，通过校验，导出 `[]` | `InArray` 失败 | `type.int` 失败 |

第三行只有在 `0` 确为业务默认值时才适用。改成默认值 `2` 后，即使缺键也会在 `InArray` 失败。若缺键时属性必须保留 `null`，同时要求拒绝显式 `null`，可用现有 `Func` 读取有效缺失状态。不要在同组添加 `Optional`，否则显式 `null` 也会跳过回调。

```php
final class SwitchRules
{
    public static function valid(ValidateRequest $request): bool
    {
        return $request->isMissing()
            || in_array($request->value(), [0, 1], true);
    }
}

class UpdateSwitch extends AbstractDto
{
    #[Param(validate: [new Func([SwitchRules::class, 'valid'])])]
    public ?int $isEnable = null;
}
```

验收 `UpdateSwitch` 时，缺键交付 `null` 且导出 `[]`。显式 `null` 和 `2` 均在 `Func` 失败，规则名为 `Func`。`"0"` 导出 `['isEnable' => 0]`。`""` 在转换阶段失败，回调调用次数为 0。

#### 非客户端来源与写入范围

假设更新 DTO 映射了表单字段 `name`、`CONTEXT` 字段 `tenantId` 和 `DI` 字段 `service`。客户端只提交 `name=demo`，上下文提供整数 `7`，容器提供符合声明的服务实例。

| 调用 | 预期结果 |
| --- | --- |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED)` | 包含 `name`、`tenantId` 和 `service` 三个键，值沿用第 4.2 节的导出规则 |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED, only: ['name'])` | 仅得到 `['name' => 'demo']`，可作为业务允许写入的字段集合 |
| `$dto->hasProvided('tenantId')`、`$dto->hasProvided('service')` | 均为 `true`，只检查提交记录，不导出服务对象 |

本例的请求文档和在线调试只列出 `name`。表单中的同名字段不能给 `tenantId` 或 `service` 补值。以下各行独立测试，其他字段均合法。

| 注入字段与来源行为 | 绑定结果 |
| --- | --- |
| `int $tenantId` 无默认值，Context 返回 `null` 或字符串 `'7'` | 分别因缺失或类型不符抛出 `ParamValidateFail`，定位到 `CONTEXT.tenantId`。不将字符串转为整数 |
| `float $weight` 声明 `Equal(1.0)`，分别从 DI、Context 得到整数 `1` | 准备阶段得到 `1.0`，严格比较通过，最终交付 `float`。普通形参与 DTO 属性结果相同 |
| 同一字段从 DI、Context 得到字符串 `'1'` 或非有限浮点数 | 准备阶段抛 `ParamValidateFail`，消息键为 `type.float`，不执行 `Equal` |
| `int $tenantId` 声明 `Min(1)`，Context 返回整数 `0` | 已命中来源，`Min(1)` 失败，抛出 `ParamValidateFail` |
| `?int $tenantId = null` 无额外规则，Context 返回 `null` | 按缺键交付 `null`，`hasProvided('tenantId')` 为 `false` |
| `UserService $service` 无默认值，DI 返回 `null` 或不符合类型的对象 | 抛出 `ParamValidateFail`，定位到 `DI.service` |
| DI 工厂或 Context 读取过程抛出异常，即使字段可空或有默认值 | 直接中止绑定，`onException` 收到原异常对象，不用默认值替代 |

#### 下游统计的条件约束

沿用第 6.5 节的 `successRate`，只检查方法能否进入，不访问数据库。

| 查询串或表单 | 预期结果 |
| --- | --- |
| 省略全部字段 | 统计范围为 `'merchant'`，两个编号均为 `null` |
| `statisticsScope=agent&cId=7` | 放行，通道编号为整数 `7` |
| `statisticsScope=agent`，再分别补 `cId=0`、`cId=-1` | 缺键报 `Required`，零报 `Different`，负数满足本例的非零条件 |
| `statisticsScope=agent&cId=7&merchantId=2` | `merchantId` 报 `Equal`。改成 `merchantId=` 时空串先报 `type.int` |
| 同一签名独立改用 JSON 来源，提交 `{"statisticsScope":"agent","cId":7,"merchantId":null}` | 显式 `null` 通过 `Equal(null)`。换成只允许缺键的回调后失败，省略该键则通过 |


#### 其他更新与查询用例

下表各行独立验证。更新用例只检查相关字段的 `FILTER_PROVIDED` 结果。未特别指定时，使用 POST 接口和 JSON 来源。

| 业务意图与声明 | 输入与验收结果 |
| --- | --- |
| 密码留空、备注清空与显式清空昵称，按第 4.3 节声明 | 携带有效 `id`，密码和备注传空串、昵称传 `null`，排除 `id` 后只导出 `['remark' => null, 'nickname' => null]`。密码改为 `'abc'` 时整次校验失败 |
| 解除关联，`?int $configId = null` 声明 `treatAsNull: [0, '0']` | 缺键导出 `[]`，原始 `0` 和 `'0'` 导出带键的 `null`，`'+0'` 转换为整数 `0` 后不再匹配。字符串标记可单独声明 `treatAsNull: ['none']` |
| 关闭频率限制，按第 6.1 节 `LimitRequest` 声明 | `queryLimit='0'` 导出整数 `0`，`5` 失败。只提交限制值不会自动增加周期字段 |
| 金额上下限，按第 6.5 节 `OrderLimits` 声明 | 两端均缺失或均为空串时导出 `[]`。仅提交一端有效值、`0/100`、`10/10`、`20/10` 均失败。`0/0`、`10/20` 导出两个整数。分别用表单字符串和 JSON 整数验证 |
| 新增时 `int $mode` 限制为 0、1，公钥和证书均为可空字符串，各用 `WhenFieldIn('mode', [0], then: [new Required(), new NotEmpty()], strict: true)` 和对应的 `[1]` 分支 | `mode=0` 要求公钥，`mode=1` 要求证书。选中字段缺键或为 `null` 时 `Required` 失败，空串时 `NotEmpty` 失败，非空通过。另一字段可省略 |
| 更新时只校验提交的凭据，两个字段均声明 `treatAsMissing: [null]` 和 `[new Optional(), new MinLength(1)]` | 只修改名称时无需凭据。显式提交空串时长度校验失败。已有凭据能否满足切换模式的要求由业务层判断 |
| 可选耗时，`?float $pageLoadTime = null` 声明 `treatAsMissing: [null]` | 原始 `null` 不导出，`"0"` 导出浮点数 `0.0`，空串无法交付。若接口还需忽略空串，可将其加入 `treatAsMissing` |
| 数值查询，`int $checkCount = 15` 限制为 1～1000，`float $checkAmount = 1.0` 限制为 0～99999999.99 | 缺键交付默认值，金额两端均通过，`'0'` 交付 `0.0`。次数为 `0` 或金额越界时失败 |

### 9.3 前置方法、请求体与回调

#### 普通形参鉴权与 action 独立绑定

使用第 7.1 节的 `FormOrders`，全部发起 POST 请求。除特别说明外，会话为有效的 32 字节字符串，原生 `onRequest` 放行。参数失败沿用第 6.2 节，不约定统一的 HTTP 状态码。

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

单独测试第 5.2 节的前置列表形参。提交 `ids[]=1&ids[]=2` 时前置方法收到 `[1, 2]`，放行后无参 action 仍收到 `[]`。传 `ids[]=bad` 在 `ids[0]` 失败，两个方法都不调用。把 `from` 移到 `#[OnRequest(paramFrom: ParamFrom::GET)]` 后结果相同。两处均省略则扫描失败，即使 action 为 GET 也一样。

以下用独立声明检查普通形参与前置方法的来源和作用域。

| 声明或输入 | 应断言的行为 |
| --- | --- |
| `#[OnRequest]` 的两个形参分别从请求头 `x-account`、`x-sign` 读取 `?string $account = null`、`?string $sign = null`。后者声明 `[new RequiredWith(['account']), new WhenIn([null], else: [new MinLength(1)], strict: true)]` | 两者都缺时方法收到 `[null, null]`。账号非空且缺签名时在 `RequiredWith` 失败，签名为空串时在 `MinLength` 失败。签名真实性由业务检查 |
| 上例改引用 `x-account`、action 形参或另一个前置方法的形参，或在未设置前置默认来源时省略任一 `from` | 扫描抛出 `Annotation`。action 配置了 `paramFrom` 也不能补足前置来源 |
| 前置方法和 action 的 `$token` 分别读 `COOKIE.token` 与 `GET.token`，值为 `a`、`b` | 两次调用分别收到 `['a']`、`['b']`，文档分来源展示 |
| 两个方法同读 `GET.id`，前置形参为 `string`，action 为 `int` 且声明 `Min(2)`，传 `id=1` | 前置方法收到 `['1']` 并放行，action 在 `Min` 失败。错误指向 action，文档只填一次 `id` 并保留两套约束 |
| 第 7.1 节 `OrderLookup` 的 `checkLogin` 使用 `#[OnRequest(paramFrom: ParamFrom::JSON)]` | 保留形参 `#[Param(validate: [new Required()])]` 时读 `auth.token`。去掉形参注解改为根 DTO 时读 `token`。两次均不在子字段上补 `from` |
| 上例改为 `#[Param] #[ListItems(AuthDto::class)] array $auth`，提交 `{"auth":[{"token":"demo"}],"orderId":7}` | 前置方法拿到一个元素，其 `token` 为 `'demo'`。给元素属性另设 `from` 时扫描失败 |
| 第 13 节普通形参 `checkSession` 配合 `update(OrderChange $request)`，第 7.3 节 `checkTenant(TenantRequest $request)` 配合 `login` | 分别覆盖形参到 DTO、DTO 到形参。只在到达对应方法时构造该 DTO，其他方法不接收它 |
| 第 7.1 节 `OrderLookup::detail` 提交示例正文，再分别去掉 `auth` 和将 `auth` 改为 `{}` | 首次只解码一次，`checkLogin` 收到包含 `demo` 的 DTO，放行后 `detail` 只收到 `[7]`。后两次分别在 `auth` 报 `Required`、在 `auth.token` 报 `NotEmpty`，不调用鉴权方法或 action |
| 让 `acceptToken` 拒绝格式合法的令牌并提交 `orderId="bad"`。另测移除 `auth` 的 `from` 或给 `token` 设置 `from` | 拒绝时不绑定 `orderId`。两种来源变体和直接改为 `checkLogin(AuthDto $auth)` 均在扫描时报错。豁免原声明的 `checkLogin` 后不读取或构造 `auth`，文档也不展示该字段 |

#### JSON 鉴权与订单查询

使用第 7.1 节的 `AgentOrder`。以示例报文为基础，各行单独修改，原生 `onRequest` 放行。分别记录绑定次数、业务调用、异常查询结果和注解内部的解码次数。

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

#### 普通形参鉴权与更新、下单 DTO

用第 7.1 节的两个基类分别验收。测试控制器记录传给业务的参数，不实际写库。鉴权方法只接收各自的普通形参，两个 action 分别接收单一 DTO。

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

`recordUpdate` 和 `recordOrder` 为测试记录方法。实际更新管理员权限前还要做字段授权。管理员示例特意保留备注空串，区别于第 4.3 节声明了 `treatAsNull` 的资料更新接口。

| 同一 Dispatcher 下的请求 | 预期结果 |
| --- | --- |
| 有效会话 Cookie，表单 `adminId=7&isSuper=0&remark=` | `checkLogin` 放行后，DTO 的 `FILTER_PROVIDED` 只有 `adminId=7`、`isSuper=0`、`remark=''`。记录 `7` 和 `['isSuper' => 0, 'remark' => '']`，不含密码或会话 |
| 再携带有效会话，仅提交 `adminId=8` | 记录 `8` 和 `[]`，`hasProvided('remark')` 为 `false`。前次的空串和零值均不沿用 |
| 下单时按第 7.1 节的测试时钟提交下方 JSON | 注解层只解码一次。`checkSign` 收到三个鉴权值，订单记录只含 `['orderAmount' => 100, 'orderTitle' => 'demo', 'channelCode' => 'WX']`，另传认证后的代理 |
| 改为无效签名且 `orderAmount="bad"` | `checkSign` 返回 `false`，不绑定金额，不构造订单 DTO，不调用 `recordOrder` |

```json
{"agentAccount":"A1","sign":"demo","timestamp":"1700000000","orderAmount":"100","orderTitle":"demo","channelCode":"WX"}
```

#### 公共登录字段与业务请求体

会话示例沿用 `Admin/Base` 和 `Agent/Base` 的组合来源，假设 `checkLogin` 声明 `from: [ParamFrom::COOKIE, ParamFrom::POST, ParamFrom::GET]`。先应用豁免，再检查所有生效字段的候选来源，结果与请求是否携带 Cookie 无关。标为独立示例的各行只使用该行列出的来源。

| 业务接口 | 扫描与绑定结果 |
| --- | --- |
| POST 表单 | 允许。会话按 Cookie、表单、查询串顺序取值 |
| POST，action 有字段读取 JSON | 抛出 `Annotation`，前置方法的表单来源与 JSON 冲突 |
| 独立示例，POST，分别组合 XML 与表单字段、XML 与上传文件、XML 与 JSON | 三种组合均抛出 `Annotation`，跨方法声明时结果相同 |
| POST，独立示例的前置方法读 `RAW_POST`，action 读 XML | 允许。前置方法先读取原始字节，放行后才按 XML 解析 |
| `#[OnRequest]` 显式从 XML 读取 `orderNo`，仅在前置形参使用 `trim`。action 以第 3.5 节的 DTO 读取同一字段 | 输入 `<orderNo> A </orderNo>` 时前置方法得到 `'A'`，action 得到 `' A '`，XML 解析一次。改成前置方法仅读 Cookie 并拒绝时，非法 XML 也不触发解析 |
| POST 候选来源 `[XML, GET]`，查询串 `id=2` | 合法空根时读取 GET。`<root><id/></root>` 命中 XML，即使 `treatAsMissing` 命中也不回退。非法 XML 直接报 `parse.xml`。顺序改为 `[GET, XML]` 且所有字段在 GET 命中时不解析正文 |
| 独立示例，POST，前置方法读 `RAW_POST`，action 读 `FILE` | 扫描失败。若该接口豁免了唯一读取 `RAW_POST` 的前置方法，上传声明合法 |
| 独立示例，POST，普通表单 `a=1&b=2`，前置读 `RAW_POST`，action 读 `POST.a` | 若 HTTP 提供该原文，分别得到 `'a=1&b=2'` 和 `'1'`。不重新编码表单 |
| 独立示例，POST，仅声明表单和文件，文件为零字节且成功上传 | 返回文件对象，不读取原始正文。改成部分上传则在文件绑定时报错，`Optional` 也不能跳过 |
| GET，action 只读查询串 | 抛出 `Annotation`，生效的前置方法仍声明了请求体来源 |
| 上述 GET 查询与 POST JSON 会话冲突场景中，子类显式覆写 `#[OnRequest]`，会话只读请求头和 Cookie | 两种接口均可通过来源检查，按覆写后的顺序读取会话 |
| 登录接口显式豁免 `checkLogin` | 该方法的来源不参与检查，其他生效方法仍照常检查 |
| 独立示例，POST action 读取 JSON，前置方法的 `paramFrom` 为 `[GET, POST]` | 有字段继承时即使 GET 能命中也报正文冲突。改为所有字段显式只读 HEADER，或仅该接口豁免此前置方法，均通过。豁免不能消除前置方法自身的声明错误 |

框架不根据 HTTP 方法或请求头自动删减候选来源。需要同时服务 GET、表单、JSON 和上传接口的公共鉴权，推荐使用不占请求体的来源。例如 `#[Param(from: [ParamFrom::HEADER, ParamFrom::COOKIE], key: 'admin_session')]` 先查请求头，再查 Cookie。二者使用同一个外部键，请求头命中空串时也不回退。只有部分控制器需要表单会话时，可在对应基类或子类上单独声明。

#### 控制器排序与继承验收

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
| `OrderController::list` 沿用第 7.2 节的重写 | 只读取 `x-admin-session`，显式调用父类不会再读 Cookie。若 `checkTenant` 中断，两个会话来源都不读取 |
| 父类 `#[OnRequest(10, ParamFrom::GET)]` 的形参只有 `#[Param]`，子类分别直接继承、重写并重标 `#[OnRequest]`、重写并重标 `#[OnRequest(paramFrom: ParamFrom::COOKIE)]` | 保留相同的形参声明。直接继承读 GET。第一次重写因缺来源扫描失败，第二次重写只读 COOKIE，顺序仍为 10 |
| 将 `#[Api]` 或 `#[OnRequest]` 标到保留方法，例如重写的 `actionNotFound`，或标到 `__` 开头的方法 | 对 PHP 允许的声明，扫描抛出 `Annotation`。改用不同大小写或提升可见性仍拒绝 |
| 同一方法标注 `#[OnRequest]` 和 `#[PreCall]`，即使所有接口都豁免它 | 扫描失败。将 `PreCall` 移至具体控制器类上则允许，执行顺序见第 7.4 节 |

#### 部分豁免与文档验收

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

#### 运行时调用顺序

以下用例假设来源检查已通过、请求方法合法且其他检查放行。测试记录每个方法的绑定与调用，分别统计原生 `onRequest`、`onException` 和 `afterAction`。凡进入 HTTP `__hook` 都应恰好执行一次 `afterAction`。

| 第 7 节场景 | 验收结果 |
| --- | --- |
| `Auth::update` 正常请求，配置两级 `PreCall` | 类级 `PreCall` → HTTP 方法检查 → 属性注入 → `checkTenant` → `checkLogin` → `checkPermission` → 原生 `onRequest` → 绑定 `UpdateProfileRequest` → 方法级 `PreCall` → `update` → `afterAction`。各前置方法均在自身调用前绑定 |
| 第 7.1 节的 `ProfileController::info` 分别缺少 Cookie、收到空串、长度错误或会话失效 | 四种情况均由 `checkLogin` 响应 401 并返回 `false`。不调用 `onException`、原生 `onRequest` 或 `info` |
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
| 第 7.4 节的 `ReportController::export` 收到 `id=0`，类级回调放行 | 类级回调收到 `'export'`、请求和响应。`Min(1)` 失败后不调用方法级回调。改为 `id=1`，方法级回调只收到请求和响应 |
| 子类未声明类级回调，直接继承 `ReportController::export`，传入 `id=1` | 不执行父类的 `checkMaintenance`，仍执行继承方法上的 `checkQuota` |
| 子类重新声明类级回调，重写 `export` 并保留 `#[Api]`、省略方法级 `#[PreCall]` | 两级回调中只执行子类的类级回调，不再执行父类方法的 `checkQuota` |
| 第 7.4 节同时传 `X-Demo-Maintenance: 1` 和 `X-Demo-Quota: 0` | 类级回调写入 503，方法级回调不执行。去掉维护头并传 `id=1` 后，方法级回调写入 429，两次均不调用 `export` |

#### 属性、Context 与分发隔离

| 场景 | 验收结果 |
| --- | --- |
| 同一控制器类的两个请求分别认证不同管理员 | 各自的 action 和 `afterAction` 只看到本次分发保存的管理员。另一次豁免登录的请求中 `$who` 从 `null` 开始 |
| 继承 `TenantOrders`，再分别测试同名属性移除注解、改用新键 | 继承时按原键注入一次，移除后不读取该键，改键后只取新键。未注册、类级回调中断或 HTTP 方法不匹配时均无注入 |
| 控制器属性同时有两种注解，或注入属性为 `static`、`readonly`、`private` | 扫描抛出 `Annotation`，不访问容器，不发布控制器定义 |
| `TenantOrders` 的 Context 返回 `null`、`0`、字符串 `'7'` | 前两次分别写入 `null`、整数 `0`。最后一次赋值抛出 `TypeError`。另测服务工厂抛出异常，异常实例不变。两种失败均不执行 `#[OnRequest]`、原生 `onRequest` 和 action，收尾一次 |
| 属性注入时 Context 的 `tenantId` 为 `3`，第一项前置检查显式写入 `7` | 已注入的控制器属性仍为 `3`。后续前置方法和 action 通过 `ParamFrom::CONTEXT` 均读到 `7`。若豁免写入方法，两者仍读到 `3` |
| action 返回 `'/target'`，另一个 action 恰好也叫 `target` | 只执行当前 action 和本次收尾，不创建第二个控制器，不写入路径字符串 |
| 共享一个 Dispatcher，交替请求同一接口，第一次请求有 `ROUTE.id` 和 JSON，第二次直接按控制器路径访问，未提供路由参数 | 第二次没有上次的路由参数、解析结果、提交集合或控制器属性。缺少必填路由参数时按本次输入报错 |

#### 请求体按需解析与回调

| 声明与输入 | 验收结果 |
| --- | --- |
| 管理员、代理各自用 `#[OnRequest]` 检查会话，各自的登录 action 豁免该方法 | 登录时不读取对应会话，文档也不展示该字段。访问资料接口时只检查本组会话，失败则不调用 action |
| 前置方法只读 Cookie 并返回 `false`，action 读取 JSON，请求体为 `{` | 按前置方法结果中断，不触发 JSON 解析异常，不构造 action DTO |
| 同一请求改为注解前置方法返回 `true`，原生 `onRequest` 放行，action 的 JSON 字段声明 `Optional` | 绑定 action 时抛出 `ParamValidateFail` 并进入 `onException`，不调用 action |
| 前置方法本身读取 JSON，请求体为 `{` | 绑定前置字段时抛出 `ParamValidateFail`，前置方法和 action 均未被调用 |
| POST 接口只有一个字段，来源为 `[ParamFrom::GET, ParamFrom::JSON]`，请求体为 `{` | 查询串已命中合法值时正常交付。删除该键后才读取 JSON 并报错 |
| 第 7.1 节的 `AgentOrder` 和第 3.3 节的 `PaymentCallback` 分别收到损坏的 JSON，后者签名头有效且验签放行 | 前者在绑定 `checkSign` 时失败，后者在绑定 `notify` 时失败。来源都是 `JSON`，路径均为 `null` |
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

#### HTTP 4.x 分发集成验收

使用实际的 `Dispatcher`、`Request`、`Response` 和测试控制器。注册第 3.3 节的路由，默认允许未命中时按控制器路径查找，不设置 404、405 路由回调。控制器记录回调顺序，异常处理器分别测试正常返回和重抛。表中状态码只在 HTTP 有默认行为或示例明确写入时断言。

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
| 业务和收尾分别失败 | action 和 `afterAction` 分别抛出异常 | 验证第 7.4 节中两次异常处理与一次收尾，组件不补发响应 |

#### DTO 构造与恢复验收

使用第 4.1 节的 `MerchantConfig`。下表业务数组通过直接 `new` 恢复，默认包含 `'merchantId' => '42'`，HTTP 对照组使用 JSON 对象且包含 `"merchant_id":"42"`。两组测试复用同一个 DTO 定义，分别交换首次构造和首次 HTTP 扫描的顺序。

| 输入或操作 | 应断言的结果 |
| --- | --- |
| 仅提供商户编号 | `merchantId === 42`，`remark` 为默认备注，`primary` 有独立默认设置，`backups === []`，`roleIds === [1, 2]`。两组都只有 `merchantId` 已提交 |
| 显式传 `roleIds = ['1', '2']` | 与缺键交付值相同，`hasProvided('roleIds')` 为 `true`。另测缺键时修改列表，下个实例仍使用原默认值 |
| `roleIds` 默认 `['1', '2']`，加上元素规则 `validate: [new Min(2)]`，两组均缺键 | 扫描时只转换元素，不执行规则。文档标为 `constrained`，即使元素规则改为 `Min(1)` 也不静态判定通过。使用 `Min(2)` 时 HTTP 在 `roleIds[0]` 报 `Min` 失败。直接构造得到 `[1, 2]` 且未提交。重复构造不再次转换默认值 |
| 对第 5.2 节的非法列表默认值分别先做 HTTP 扫描和直接构造，即使提供了合法列表 | 均在读取声明时抛 `Annotation`，不发布错误定义。另测合法声明下业务传非空 `backups` 可以恢复 |
| HTTP 只给 `merchantId` 或业务数组只给 `merchant_id` | HTTP 的 `merchant_id` 缺失，解析值 `null` 在 `Min` 失败。直接构造报 `MerchantConfig::class . '.merchantId (field.missing)'`。显式传 `merchantId = null` 则报 `field.null`，位置不变。另用第 3.4 节的可空 `channelId` 验证双键同时出现和显式 `null` |
| 第 3.4 节的 `ImportOrderRequest`，分别通过 HTTP 和 `new` 提供订单及明细 | HTTP 逐层读 `line-items`、`product-id`，业务数组逐层读 `items`、`productId`。两者均以 PHP 名导出，按 PHP 名查询提交状态 |
| `channelId` 映射 `id`，同级 `id` 映射 `order_id`，HTTP 提交 `{"id":10,"order_id":20}` | 导出 `['channelId' => 10, 'id' => 20]`，用该数组重新构造仍分别得到 `10`、`20`。外部键与其他属性的 PHP 名同名不构成重复映射 |
| `remark` 依次传 `null`、`'  '` | 业务数组分别保留 `null`、两个空格，均已提供。HTTP 前者使用默认备注且未提交，后者经 `trim` 后清空为 `null` 且已提交 |
| `primary` 缺键、业务传 `[]` 或 HTTP 传 `{}` | 三者均得到 `ChannelConfig`，仅缺键时父层未提交。子层提交集合均为空。HTTP 传 `[]` 失败，两种入口显式传 `null` 都失败 |
| 按第 4.1 节提供 `primary` 和 `backups` | 得到 `false` 和 `0.25`，子层分别只登记 `enabled`、`weight`。父层按提交过滤后，选中的子对象仍完整导出。根、子对象和每个列表元素各初始化一次 |
| 业务用上例的 `$dto->primary`、`$dto->backups` 再构造父对象 | 父层登记这两个键，子实例逐一用 `===` 比较相同，提交状态不变，子层初始化次数不增加 |
| 同一 `ChannelConfig` 实例同时传入 `primary` 和 `backups[0]` | 两处均为原实例，修改一处对另一处可见。对照组分别传入内容相同的数组，得到两个独立实例 |
| 分别给 `primary`、`backups[0]` 传入 `ChannelConfig` 子类实例 | 两次均抛 `InvalidArgumentException`。另测将声明改为该具体子类后可复用其同类实例。DI 服务接口仍接受实现类 |
| `primary` 或 `backups[0]` 的 `initialize()` 抛出预先创建的 `InvalidArgumentException` | HTTP 的 `onException` 和直接构造的调用方各自收到原异常实例，父对象不执行 `initialize()`。另测子字段类型错误仍按各自入口报告 |
| 直接恢复时，`primary` 的 `initialize()` 内执行 `new PaymentRequest([])`，捕获后原样重抛 | 外层收到同一异常实例，消息为 `PaymentRequest::class . '.amount (field.missing)'`，不带 `primary` 前缀。另测 `TypeError` 同样原样传播 |
| 业务传 `merchantId = '0'` 或将 `roleIds` 加上元素规则 `validate: [new Min(1)]` 后传 `roleIds = ['0']` | 分别得到 `0`、`[0]`，不执行字段或元素规则。HTTP 在对应规则失败。另测 `merchantId = '01'`、`enabled = 'yes'`、`weight = '1e999'`，两种入口均拒绝转换 |
| 直接恢复 `roleIds = ['bad']`、`['1', 'bad']`、`[null]`、`[1 => '7']` | 均抛 `InvalidArgumentException`，消息以 `MerchantConfig::class . '.'` 开头，依次接 `roleIds[0] (type.int)`、`roleIds[1] (type.int)`、`roleIds[0] (field.null)`、`roleIds (type.list)`。前两项的 `getPrevious()` 保留原 `ConversionFailure` 及下标 |
| 直接恢复 `backups = [null]`、`backups = [[], [1]]`，或把 JSON 文本交给 `primary` | 由 `MerchantConfig` 报 `type.object`，分别定位到 `backups[0]`、`backups[1]`、`primary`。不重排、解码或回退默认值 |
| 直接构造和 `validate()` 传 `backups = [['weight' => 1], ['weight' => 'bad']]`，HTTP 提交相同的对象列表 | 直接构造报 `ChannelConfig::class . '.weight (type.float)'`。两个校验入口仍抛 `ParamValidateFail`，路径均为 `backups[1].weight` |
| 将 `primary` 的子类型换成要求提供 `#[Param] public int $id` 的 DTO，再省略 `primary` | 子层缺少 `id` 时构造失败。另测可空且无默认值的 `?string $memo` 和 `?ChannelConfig $secondary`，缺键均已初始化为 `null` 且未提交 |
| 业务恢复带 DI 服务属性的 DTO | 传匹配实例时保留原对象，不查容器。非可空服务缺失或传数组均失败 |
| 全量导出再恢复，或将同一实例直接传给 Service | 重新构造后的字段值相同，各层导出的键均算提供过。直接传实例保留原提交记录 |
| HTTP 绑定后构造，分别测试自动创建和显式提交子对象 | 给父层增加 `Func`，断言它读取 `null` 或对象数据，构造后仍保留原缺失标记。构造器不再执行转换、规则或子 DTO 恢复。另测普通形参只交付最终值 |

#### 非 HTTP 业务数组校验验收

除特别说明外，调用第 4.1 节的 `MerchantConfig::validate($data)`，数组包含 `'merchantId' => '42'`。每行独立测试，不启动 HTTP 或初始化容器。字段、结构和交付失败均断言 `ParamValidateFail` 的 `getMethodName() === 'validate'`、`getSource() === null`。

| 输入或操作 | 应断言的结果 |
| --- | --- |
| 只给 `merchant_id`，再同时给 `merchant_id = 9` 和 `merchantId = '42'` | 前者缺少 `merchantId`，错误路径为 `merchantId`。后者只读取属性名，交付整数 `42`。额外键不导出 |
| 第 3.4 节 `ImportOrderRequest::validate(['orderType' => '2', 'items' => [['product-id' => 7]]])` | 先在 `reason` 报 `Required`。补入非空 `reason` 后报 `items[0].productId` 缺失，换用 `productId` 后通过。两次错误均不显示外部别名 |
| `remark` 依次给 `null`、`'  '`、`' A '`、`[]` | 依次为默认备注且未提交、`null` 且已提交、`'A'` 且已提交、`input.preHandler` 失败并保留原 `TypeError`。非空值各处理一次 |
| `merchantId = '0'`，`roleIds = ['1', 'bad']` | 先在 `roleIds[1]` 报 `type.int`，本层规则执行 0 次。修正列表后在 `merchantId` 报 `Min`。直接 `new` 可恢复编号 `0` |
| 给 `roleIds` 增加元素规则 `validate: [new Min(1)]`，传 `['1', '0']` | 元素先转整数，`roleIds[1]` 报 `Min`。另测缺键时使用已转换的默认列表，未提交 |
| `primary` 缺键、`[]`、`null`、`[1, 2]` | 前两者均得到默认子对象，父层依次未提交、已提交，子层均无提交键。后两者分别在 `primary` 报不可空和结构错误 |
| `primary = []`、`backups = [[]]`，分别测试结构规则，另测 `backups = []` | `primary` 的 `containerType()` 为 `'object'`，通过 `IsObject`、不通过 `IsList`，普通规则看到 `[]`。前一份列表创建一个默认元素，后一份为空列表。对照 HTTP 的 `{"primary":[]}` 仍为结构错误 |
| 给 `ChannelConfig` 增加 `#[Param(validate: [new Required()])] public string $code;`，`primary` 加 `SkipIfEmpty`，缺键或显式给 `[]` | 自动创建和显式空对象都执行子规则，在 `primary.code` 报 `Required`。父字段的跳过条件只结束本组 |
| `backups = [['weight' => '0.25'], ['weight' => -1]]` | 第二项的 `enabled` 默认真，命中 `WhenFieldIn`，路径为 `backups[1].weight`，规则为 `Min`，消息键为 `rule.Min`。改为 `'enabled' => 'false'` 后通过 |
| 分别向 `primary`、`backups[0]` 传入 `new ChannelConfig()` | 各自在对应路径报结构错误，不调用实例的 `toArray()`。直接 `new MerchantConfig($data)` 仍可复用同类实例 |
| 第 13.7 节的 `CONTEXT` 标量和 `DI` 服务 | `'7'` 转整数 `7`，服务保留对象身份。缺少服务或用数组代替实例均失败。另用可空、有默认值的 Context 字段传 `null`，保留显式提交，不从 Context 取值 |
| 第 3.3 节 `UploadRequest::validate(['title' => '附件', 'file' => $file])` | 调用方提供符合声明的 `UploadFile`，合法 PNG 通过，超出大小限制报 `IsFile`。路径字符串不能代替实例，不调用请求的上传读取方法 |
| `PaymentRequest::validate(['amount' => 0], messages: OrderMessages::EN)`，再将金额改为 `'bad'` | 前者保留显式文案“订单金额必须大于 0”。后者返回 `amount must be an integer`，键为 `type.int`。控制器消息回调、前置方法、`onException` 调用次数均为 0 |
| 沿用第 13.7 节的 `rule.Min` 模板，分别让 `primary.weight`、`backups[0].weight` 为负数，再单独传 `roleIds = ['bad']` | 前两次按 `rule.Min` 替换对应属性路径和下限 `0`。第三次未覆盖 `type.int`，得到“roleIds[0] 必须为整数” |
| 同一进程并发校验相同的非法 `merchantId = 'bad'`，分别传入两种语言的 `type.int` 模板。随后省略 `messages` 或传 `[]` | 前两次各用自己的文案，后两次均为“merchantId 必须为整数”。路径和消息键不变，不受 DTO 定义缓存命中顺序影响 |
| 先失败再成功，记录根和各子对象的 `initialize()` 次数 | 每个新实例只初始化一次，失败时不构造尚未完成绑定的父对象。独立调用不共享提交集合。子对象初始化主动抛出的异常原样传播 |
| DTO 列表第 0 项正常，第 1 项缺少必填子字段，第 2 项合法 | 仅第 0 项调用 `initialize()` 一次。第 1 项失败后停止，不构造父对象，不进入 action，也不回滚第 0 项 |
| POST 的非可空 `settings` 按 `[GET, JSON]` 读取，子字段 `language` 声明 `Required`。依次测试无查询参数且正文 `{}`、正文 `{"settings":{}}`、业务数组 `validate([])` | 三次均在 `settings.language` 失败。第一次 `getSource()` 为 `null`，默认消息按顺序列出 GET、JSON。第二次来源为 JSON。第三次来源为 `null` 且消息无 HTTP 来源 |

#### BackedEnum 绑定验收

沿用第 5.4 节的控制器和 `OrderSearch`、第 6.6 节的 `PaymentNotice`。单值及列表分别覆盖普通形参和 DTO 属性，另用子 DTO 验证失败路径保留父级前缀。

| 输入或操作 | 应断言的结果 |
| --- | --- |
| 普通形参和 DTO 属性分别用 `ListItems(OrderStatus::class)`、`ListItems(type: OrderStatus::class)`，另以 `OrderItemDto::class` 和 `ParamType::INT` 重测 | 位置参数与具名参数得到相同的字段定义和交付结果。枚举与整数元素可加 `validate`。`type: 'int'`、无值枚举、`BackedEnum` 接口和普通非 DTO 类均在扫描时拒绝 |
| `x-channel: alipay`，查询 `status=1` 或省略 `status` | 前置方法收到 `PayChannel::Alipay`。放行后 action 分别收到 `Paid`、`Pending`。改为 `Alipay` 则前置绑定报 `type.enum`，两个方法都未调用 |
| 整数枚举输入 `' 1 '`、`'+1'`、`'01'`、`false`、`99` | 前两项得到 `Paid`，中间两项报 `type.int`，最后一项报 `type.enum`。失败时规则名为 `null`，本层 `Func` 调用次数为 0 |
| `OrderStatus` 来自 `CONTEXT`，分别注入 `OrderStatus::Paid` 和整数 `1` | HTTP 只接受前者，规则读到 `1`，后者在准备阶段报 `type.enum`。同一 DTO 用 `validate()` 从业务数组读取整数 `1` 时可正常转换 |
| 字符串枚举成员值为 `'1'`、`''`，分别传整数 `1`、空串、`false` | 前两项匹配对应成员，最后一项报 `type.string`。空串若先命中 `treatAsMissing` 则走缺键流程 |
| 同一有限浮点数分别传给普通 `string` 字段和字符串枚举字段 | 枚举按普通字段转换得到的字符串匹配。测试使用当前 PHP `precision` 下的转换结果，不写死小数位数 |
| `?OrderStatus $status = null`，分别缺键、传 `null`、传 `'0'` | `FILTER_PROVIDED` 分别导出 `[]`、`['status' => null]`、`['status' => 0]`。若改为 `OrderStatus $status = OrderStatus::Pending`，缺键时同级规则读到 `0`，`hasSet()` 仍为 `false`。非可空且无默认值、无规则时，前两种分别报 `field.missing`、`field.null` |
| `?OrderStatus $status = null` 配置 `treatAsMissing: [0]`，用 `validate()` 分别传 `0`、`'0'`、`OrderStatus::Pending` | 仅整数 `0` 命中，未提交且交付 `null`。后两项均已提交，规则看到 `0`，属性得到 `Pending`。改用 `[0, '0']` 也不匹配成员实例 |
| 第 5.5 节 `ChannelNotice` 额外配置 `treatAsNull: [1]`，传 `'SUCCESS'` | 处理器返回成员，严格匹配整数 `1` 未命中。随后规则读取 `1`，交付 `Paid`。直接向 `validate()` 传 `Paid` 仍先调用处理器，在 `input.preHandler` 失败 |
| 枚举字段的处理器接受 `OrderStatus` 成员并返回底层整数，配置 `treatAsMissing: [0]` | `validate()` 传 `Pending` 时，处理结果 `0` 命中，`FILTER_PROVIDED` 排除此字段。换成只接受字符串的处理器后，传成员报 `input.preHandler` 并保留 `TypeError` |
| 第 5.5 节的 `ChannelNotice` 用 `'SUCCESS'` 校验成功后，取 `$data = $notice->toArray()` | 导出 `['status' => 1]`。`new ChannelNotice($data)` 恢复 `Paid`，不执行处理器。`ChannelNotice::validate($data)` 再次调用处理器，整数 `1` 在 `status` 报 `input.preHandler` |
| `PaymentNotice` 传 `status='1'` 和流水号，再把 `status` 换为 `OrderStatus::Paid` 调用 `validate()` | 两次 `WhenFieldIn` 都命中，附加的 `Func` 读到整数 `1`。属性均为同一成员，`toArray()` 导出整数。其他枚举即使底层值相同也报 `type.enum`。把同一错误成员放在 `OrderSearch` 的列表首项时，定位到 `statuses[0]` |
| `OrderSearch` 缺少 `statuses`、传 `[]`、传 `[1, "1"]` | 缺键得到默认成员列表，`hasProvided('statuses')` 为 `false`。后两种分别触发 `MinLength`、`DistinctInArray`，去重时看到 `[1, 1]` |
| `OrderSearch` 的元素规则增加 `Required`，省略 `statuses` | 默认列表通过元素检查。字段 `isMissing()` 为 `true`，`hasProvided('statuses')` 为 `false`。第 0 项 `isMissing()` 为 `false`，`hasSet()` 为 `true`，校验值为 `0` |
| `statuses` 为 `[0, 2]`、`[0, 99]`、`[0, "bad"]` | 分别在 `statuses[1]` 报 `rule.InArray`、`type.enum`、`type.int`。另在列表级用 `SkipIfIn([[0, 2]])` 跳过本组，第一种仍触发元素规则 |
| 单独声明 `#[Param] #[ListItems(type: OrderStatus::class)] array $statuses`，传 `[null]`，再给元素添加 `validate: [new Optional()]` 重测 | 两次都在 `statuses[0]` 报 `field.null`。第二次只跳过元素规则，仍检查交付类型 |
| 保留 `OrderSearch` 的列表规则，给元素规则加 `Optional`，传 `[null]` | `statuses` 报 `rule.DistinctInArray`。列表级规则先失败，未执行任何元素规则 |
| 同上，传 `[null, 99]` | 准备阶段在 `statuses[1]` 报 `type.enum`，列表和元素规则均未执行 |
| 同一未知值分别用于声明列表默认值、HTTP、`validate()`、直接 `new` | 依次抛 `Annotation`、`ParamValidateFail`、`ParamValidateFail`、`InvalidArgumentException`，均保留出错下标。合法输入经 `new OrderSearch($query->toArray())` 恢复成员列表 |

#### 跨模块验收检查

第 2～7 节各表的正反例直接作为对应模块的验收输入。集成测试再检查以下组合，避免单独测试通过后在分发、缓存或文档阶段改变语义。

| 组合 | 操作与断言 |
| --- | --- |
| 入口与文档 | 覆盖第 2.2、7.2、7.3、9.3 节的继承、重写、同序冲突和豁免。分发与文档使用同一份生效定义。带必填形参的合法 action 能调用，未注册方法不能进入业务流程 |
| 动态时间阈值 | 按第 6.6 节复用同一缓存定义，在不同验证时刻重复提交同一时间戳。覆盖上下界相等、两侧及无效表达式，不依赖真实等待 |
| 来源与错误定位 | 按第 6.2 节让鉴权和 action 的同名字段分别失败，断言方法、来源、外部路径和规则名。同一来源同一路径只填写一次。另测 `[GET, JSON]` 首项命中 `null` 后被 `treatAsMissing` 忽略，`Required` 失败仍返回 `GET`。嵌套列表中的 `items[1].amount` 失败沿用根字段的 `JSON` |
| 形参与 DTO | 对同一组扁平字段比较缺键、显式 `null`、默认值、类型错误、同级引用和字段别名。调换顺序时遵循 PHP 形参默认值约定。两种模式的字段交付和错误一致，文档按第 6.4 节区分类型与规则 |
| 构造与缓存 | 普通数组默认值含对象时扫描失败。枚举列表可缓存目标成员，不能混入其他枚举。合法嵌套数组在一次请求中被修改后，下次缺键仍得到原始值。分别验证根、嵌套和列表元素 DTO 的 `initialize()` 各执行一次，派生字段不进入提交集合 |
| 独立 DTO | 第 4.1 节的 `new PageRequest()` 与 `new PageRequest([])` 均得到 `page=1`、`offset=0` 和空提交集合。`new MerchantConfig()` 缺少 `merchantId`，抛 `InvalidArgumentException`。PHP 仍拒绝子类重写构造器。用独立用例覆盖不可公开写入的映射属性，PHP 8.4+ 加测 `get`、`set` 钩子，均在扫描时拒绝 |
| 同名属性与严格赋值 | 子类分别映射 `public string $provided`、`public array $properties`、`public array $convertMap`，按提交值读写并导出。业务 `provided` 缺键但有默认值时，`hasProvided('provided')` 为 `false`。单测直接通过 `writeTo` 向 `int` 属性写入字符串应抛 `TypeError`，HTTP 绑定和业务数组均在写入前转换 |
| 对象复用 | 直接构造与 HTTP 扫描都拒绝第 4 节的循环路径，同级复用合法。交换自动创建字段与引用字段的顺序，解析值、最终对象和提交记录保持一致 |
| 列表与分支 | 用第 5.2 节的混合输入核对列表规则、同级条件和元素规则读取同一转换结果。分支跳过后外层继续。外层跳过仍检查元素，缺失必填子字段时定位到 `users[0].id` |
| 列表首个失败 | HTTP 与 `SomeDto::validate()` 复用第 5.2 节的 `[null, 0]` 和 `[null, "abc"]`。分别断言 `ids[0]` 的 `field.null`、`ids[1]` 的 `type.int`。前者只检查首项的跳过条件，后者不执行元素规则 |
| 原始值与交付 | 按第 6.1 节，预处理后的值只匹配一次空值策略。JSON `{}` 与 `[]` 在业务规则中都可表现为 PHP 空数组，结构判断仍有区别。声明 `treatAsMissing: [['a']]`，输入 `["a"]` 后使用默认值 `['id' => 1]`，此时 `IsObject()` 通过，`IsList()` 失败 |
| 当前字段形态 | 第 6.5 节 `save` 的三个输入按示例验收。另用 `Func` 和自定义跳过条件逐行核对第 6.6 节表中的两个查询，覆盖空对象与数字键对象。命中 `treatAsNull` 后形态为 `null`，改用关联数组默认值后为 `'object'` |
| 输入形态与导出 | 普通 `array` 属性带 `IsObject`，分别提交 `{}` 与 `{"0":"a"}` 作为属性值。均通过，导出后对该值调用 `json_encode` 分别得到 `[]` 和 `["a"]`。原始容器仍供其他方法独立读取 |
| 当前元素形态 | `#[Param] #[ListItems(validate: [new IsObject()])]` 的 `rows` 收到 `[{},{"0":"a"},[]]`。列表本身是 `'list'`，三个元素分别是 `'object'`、`'object'`、`'list'`，首个失败为 `rows[2]` 的 `IsObject` |
| 预处理声明 | 第 5.5 节的函数、公开静态方法、可调用对象及绑定实例的公开方法均通过。不存在的函数、`'Class::method'` 字符串、用类名引用非静态方法、不可调用对象、非公开或抽象方法、仅靠 `__callStatic` 响应的方法及处理器链均被拒绝。`RAW_POST`、`FILE`、`DI`、`CONTEXT` 配置处理器同样抛 `Annotation`。扫描不执行处理逻辑 |
| 预处理时机 | 对照第 6.1 节 `EditNote`，用计数函数分别验证普通形参和 DTO。缺键、显式 `null` 和默认值均不调用。提交非 `null` 后命中缺失策略也不再次处理默认值，不回退来源 |
| 字段隔离 | `#[OnRequest]` 和 action 同读 `JSON.code`，前者显式声明 JSON 来源并裁剪 `" A "`，后者保留原文。分别收到 `'A'` 和 `' A '`，注解只解码一次。两者都声明处理器时各执行一次。前置拒绝时 action 的处理器调用次数为 0 |
| 预处理结果 | 回调返回 `false`、`0`、`''`、`[]` 时，对应类型的字段照常交付。返回 `null` 时分别验证保留提交与 `treatAsMissing: [null]`。处理器把 JSON 对象换成 PHP 列表时按新形态检查 |
| 嵌套容器 | 第 9.1 节 `BatchForm` 改用 JSON 来源，提交 `{"items":[{"id":1,"settings":{},"roles":[]}]}`。`settings` 构造为 `SettingsDto` 且子层无提交键，`roles` 交付空列表。两者均在该元素登记为已提交 |
| 普通数组与无类型列表 | 第 6.6 节的 `permissions` 在 `Func`、交付和 `toArray()` 中均可按下标读到 `true`、整数 `7`。`ListItems(validate: [new IsObject()])` 分别收到 `[{}]`、`[{"0":"a"}]`、`[[]]`，前两者通过，第三种在下标 0 失败。前置方法读取后，action 的处理器仍能取得原始对象形态 |
| 嵌套结构错误 | 分别只将上例 `settings` 改为 `[]`、`roles` 改为 `{}` 或 `{"0":7}`。前者在 `items[0].settings` 报 `type.object`，后两者在 `items[0].roles` 报 `type.list` |
| 嵌套预处理隔离 | 让前置方法和 action 各自用 `paramFrom: ParamFrom::JSON` 绑定 `items`。原报文中 `roles` 为 `{"0":7}`，仅前置方法的元素 DTO 用处理器返回新列表 `[7]`。前置放行后，action 仍在 `items[0].roles` 报 `type.list`。注解只解码一次，不改写共享对象 |
| 预处理异常 | 在 `items[1].name` 对 JSON 整数调用 `trim` 失败，断言所属方法、来源、外部路径、`input.preHandler`、规则名 `null` 和原始 `TypeError`。该元素本层 `Func` 未执行。分别抛出取消、超时和退出异常时，`onException` 收到原实例 |
| 准备与交付 | 对照第 12.4 节的字段状态表，步骤 5 完成后 `deliveredValue` 尚未初始化。步骤 6 核对规则所见的底层值和容器形态。步骤 7 交付枚举时复用成员，普通 `array` 接收的 JSON 对象交付 PHP 数组。转换或规则失败的字段不写入 `deliveredValue`。自动创建后不改写该字段的 `fieldMissing` 和 `validationValue()` 的结果 |
| 按需读取 | 同层 `merchantId` 有 `Min(1)`，`items` 是 DTO 列表。只检查 `merchantId` 或查询列表的缺失、设置状态和形态时，列表字段不生成校验数组。改用同级 `Func` 连续读取 `items` 两次，只生成一次。父层看到 `"7"`，进入子层后 `int` 字段得到 `7`。用单个嵌套 DTO 重测 |
| 复用边界 | 普通数组与无类型列表分别测试只交付、先校验再交付，当前字段均只生成一次数组。`{}`、`{"0":"a"}`、`[]` 在读取前后形态不变。显式 `null` 和直接注入的 `stdClass` 均不转换。前置方法、action 及两次 `validate()` 各自独立 |
| 标量转换 | 两种绑定模式下，整数 `page` 收到 `"abc"`、`false` 或 `[]` 均立即报类型错误。`""` 配合 `SkipIfEmpty` 仍转换失败。改为 `?int $page = null` 且声明 `treatAsMissing: ['']`、`Optional` 后，可交付 `null` |
| 字符串拒绝布尔值 | 对普通 `string` 形参、DTO 的 `string` 属性和 `ListItems(type: ParamType::STRING)` 的列表元素分别提交 JSON 布尔值 `true`、`false`，不配置预处理或空值匹配。均在转换时抛出 `ParamValidateFail`，消息键为 `type.string`。列表 `{"tags":["ok",false]}` 定位到 `tags[1]`，本层规则未执行 |
| 规则输入 | `bool` 字段收到 `"false"` 时 `Func` 收到布尔值 `false`。收到 `"yes"` 时调用次数为 0。将第 5.4 节的布尔输入同时用于 `bool` 转换及仅声明 `ListItems(validate: [new IsBool()])` 的列表，接受范围一致，列表保留原值和类型。浮点字段及浮点列表元素遇到 `1e999` 时在规则前失败 |
| 容器与回调 | 按第 6.1 节交换非法容器和带 `Func` 字段的顺序，本层 `Func` 调用次数均为 0。已在非法容器之前执行的预处理器不受影响。第 6.5 节 `QuantityRequest` 通过 PHP 名访问后声明的字段，改在回调中读 `max_count` 时原样抛出 `InvalidArgumentException`。声明式规则引用同一别名则在扫描时失败 |
| 同级错误顺序 | `int $minAmount` 收到 `"abc"`，`int $maxAmount` 收到 `100`。交换字段顺序后仍定位到 `minAmount`，`GreaterThanField` 调用次数为 0。第 6.1 节的 `amount` 与 `page` 同时非法时先报告 `page` 的转换错误 |
| 必填与空值 | 按第 6.5 节分别触发四条必填规则。缺键即使有默认值也失败。显式 `null` 失败。合法的 `''`、`[]`、`0` 和 `false` 均通过必填判断。另测 `UpdatePermissions` 清空权限及 `BankRequest` 空串失败规则 |
| 跳过与交付 | 逐项执行第 5.1 节 `SavePreferences` 与第 11.1 节的用例。非可空对象允许最外层跳过，仍须校验子字段。补入的 `0`、`false`、`5` 均不命中 `SkipIfEmpty` |
| 比较类型 | 对照第 6.6 节用整数、浮点数、字符串、枚举和列表分别验证省略 `strict` 与显式 `true` 等价。单条改为 `false` 不改变其他规则或两组输入匹配 |
| `InArray([0, 0.0, '0'])` 失败，再将选项改为含 `INF` 的数组 | 前者展示 `[0,0.0,"0"]`。后者在模板引用 `{values}` 时显示通用失败消息，消息键仍为 `rule.InArray`。显式文案或不引用选项的模板照常使用 |
| 错误消息 | 第 6.2 节的 `PaymentRequest` 核对路径、规则名及消息。另用错误的密码或会话测试默认消息不含原值。分支内失败报告 `MinLength` 等实际规则，类型失败的规则名为 `null` |
| 模板与隔离 | 同一缓存定义并发处理两种语言，消息键相同且文案互不影响。第 6.2 节在英文模板下分别验证显式 `errorMsg` 中的 `{field}` 原样保留、`type.int` 采用业务模板、未覆盖的 `field.null` 采用框架模板。文案变化不改变消息键。成功请求和显式消息不读取控制器消息表。文档规则说明独立配置，见下表 |
| 读取阶段的消息 | 分别为 `parse.json`、`parse.xml`、`input.xml` 和 `input.upload` 设置业务模板，触发对应失败。核对方法、实际来源、路径、消息键与文案。前置方法已读 XML，action 映射另一字段失败时，错误属于 action。正文流或容器自身抛出的异常原样传播，不调用消息模板 |
| 自定义规则 | 第 6.5 节 `MerchantAccount` 使用默认前缀和自定义前缀分别验证。传入显式文案时原样返回，传入 `null` 时按 `rule.MerchantAccount` 查模板 |
| 规则组复用 | 在 `?int` 字段上复用第 6.5 节交错声明的规则组，依次提交 `null`、`0`、`5`、`10`。分别在第一个跳过条件、第二个跳过条件、`Min` 处停止，最后一次通过。每个到达的条件每次最多判断一次，不复用上次结果 |
| Trait 复用 | `OrderLimits` 和 `UpdateMerchantLimits` 分别执行金额区间表。对照同级引用、错误路径和导出字段。改变扫描顺序或并发绑定不同金额，提交记录彼此独立 |
| 导出与更新 | 对照第 4.2～4.4 节检查当前层的 `hasProvided()` 与 `FILTER_PROVIDED`。修改属性不改变提交记录。单独查询状态不触发子对象序列化。嵌套局部更新不写入未提交的默认值 |
| 多字段混合更新 | 按第 9.2 节验证同一次绑定中属性同为 `null` 的字段可以有不同的 `hasProvided()` 和导出结果。先提交混合更新，再仅提交商户编号，第二次不沿用任何提交键。单字段失败时不调用 action，其他合法字段也不写入 |
| 筛选与序列化 | `only: []` 返回 `[]`，同名排除优先。按第 4.3 节比较四种过滤结果，未知位 `4` 及负数抛 `ValueError`。`FILTER_NOT_NULL` 保留 `0`、`false` 和 `''`。用未选中的子 DTO 验证只导出其他字段时不读取其属性。随后 JSON 仍按全部映射字段导出 |
| 递归范围 | 子 DTO、DTO 列表递归导出全部子映射字段，父层过滤不下传。普通数组和直接注入的服务保留原值。以带调用计数的服务验证 `toArray()` 不触发其 `jsonSerialize()` |
| 分发隔离 | 用计数器确认只读 Cookie 的拒绝路径不读取正文，多个方法绑定 JSON 时注解内部仅解码一次。并发请求复用定义及其回调，框架为每次绑定分别保存 DTO、解析结果、错误和提交集合 |

#### 文档生成与调试验收

对同一组声明分别调用 `scan()` 和 `scan2Html()`，按第 12.5 节逐项核对 `DocumentDto` 的属性与页面展示。调试提交由实际请求断言。

**扫描与路径**

| 场景与输入 | 预期行为 |
| --- | --- |
| 目录同时包含子目录、抽象基类、普通 HTTP 控制器、未分组的注解控制器和已分组的具体控制器 | 递归收录最后一类的有效 `#[Api]`。缺少分组的接口仍可按原配置分发，加入 `pathMap` 也不会出现在文档中 |
| 分别扫描控制器根目录、`Api/Admin` 子目录、其中的 `User.php` | 收录范围逐次缩小，三次 `User::info` 都是 `/api/admin/user/info`。单文件不收录相邻文件 |
| 路径不存在，另测已分组控制器的 `#[Api]` 引用了未知前置方法 | 前者指出路径，后者指出声明位置，均抛 `Annotation`，不返回部分结果 |
| 两个已分组子类中，`Admin` 继承 `Base::info`，另一个重写 `info` 并省略 `#[Api]` | 前者生成 `/admin/info`，后者不收录该方法。另测只有父类声明 `#[ApiGroup]` 时，子类不自动入选 |
| 扫描第 13 节的 `app/HttpController` 目录，核对 `Order`、`DemoAdmin`、`Merchant` | `scan()` 和 `scan2Html()` 均收录“订单查询与更新”“后台管理”“商户管理”。`DemoAdmin` 包含继承的 `login`、`info`、`update`，`Merchant` 另有 `save`。仅移除 `Merchant` 的 `#[ApiGroup]` 时不再收录该类，HTTP 分发不变 |
| 第 12.5 节默认路径各行，另测 `Admin\UserProfile::Detail` | 逐项核对大小写、根路径和尾斜杠。`Detail` 生成 `/admin/userProfile/Detail` |
| 根命名空间为 `App\HttpController`，扫描 `Business\Controller\Payment::create` | 默认生成 `/business/controller/payment/create`。配置 `pathMap` 后使用指定路径 |
| `Passage::detail` 和 `Passage\Index::detail` 默认路径相同。只映射前者，另带一条未扫描控制器的配置 | 两个接口均保留。前者展示 `/passage/detail/{id}.html`，后者仍为 `/passage/detail`。未使用的条目无影响 |
| 两个文档实例先后扫描同一个控制器，仅第一个设置 `pathMap`。再交换顺序 | 两者复用同一 `ControllerSchema`，第二个始终输出默认路径。文档生成期间 `Router::initialize` 调用次数为 0，HTTP 分发不变 |
| 第 8 节 `list` 和 `create` 都映射到 `/orders` | `DocumentDto` 和 HTML 各有 GET、POST 两个接口，每项只有一个 `path`，字段与方法各自对应 |
| 两个具体控制器分组名相同，都有 `detail`，文档路径也相同 | `groups` 保留两个 `GroupDto`，按 `controller` 区分。两份 `apis` 均保留对应的 `ApiDto`，HTML 也保留两项 |
| `Admin`、`Admin.PayChannel.Wechat`、`Admin.PayChannel.Alipay` 均有接口 | `scan()` 保留三个完整名称。HTML 的 `Admin` 同时展示自己的接口和 `PayChannel` 子目录，后者包含两个分支 |
| 第 12.5 节订单文档，另建未设置项目信息的实例 | 前者包含项目名、服务地址和 Markdown 内容，`isMarkdown` 为 `true`。后者三项均为 `null`，`isMarkdown` 为 `false`。两者 `path` 在相同映射下均为 `/orders`，调试分别使用配置地址和页面同源地址 |
| 对含 JSON 来源、枚举规则、预处理器及嵌套响应的 `scan()` 结果直接使用示例中的 `json_encode` | 编码成功，解码后来源为字符串 `"JSON"`，组与接口数量、根结构、字段和规则说明与 HTML 一致，无回调和运行时对象 |
| 第 5.4 节的查询接口、枚举列表及第 8.1 节的枚举响应字段 | HTML 与 JSON 都保留底层类型和有序成员。列表在 `items` 上列出全部三项，另列 `InArray` 的两个允许值。默认成员导出为 `0`，列表默认值为 `[0]`。显式覆盖响应类型后不再推断成员 |
| 用 JSON 调试第 5.5 节的 `ChannelNotice` 和第 6.6 节无处理器的 `PaymentNotice` | 前者标记预处理，展示原始示例 `"SUCCESS"` 和整数成员。手填 `"SUCCESS"`、`1` 分别按字符串、整数发送。后者可手填 `99`，请求实际发出，由绑定器报 `type.enum` |
| 扫描无入选控制器的目录，再对第 12.5 节的订单示例使用不同的 `pathMap` 连续生成两次 | 前者返回 `DocumentDto` 且 `groups === []`。后者两次的 `path` 分别对应各自配置，先前返回的对象不变 |
| 第 12.5 节通道详情依次填写 `123`、`0`、留空 | 分别请求 `/passage/detail/123.html`、`/passage/detail/0.html`。留空时提示填写，不发送。移除映射后允许手填实际路径 |
| 第 3.3 节 `User::detail` 映射到 `/users/{id}`，填写 `ROUTE.id=100` 和 `GET.id=200` | 发出 `GET /users/100?id=200`，分别交付整数 `100` 和 `200`，不使用 PHP 形参名替换占位符 |
| 第 3.4 节的两个字段均声明为 `string`，JSON 字面键 `user.name` 与嵌套的 `user` 下的 `name` 同时出现 | 两个输入分别填 `A` 和 `B`，发出 `{"user.name":"A","user":{"name":"B"}}`。逐一改为 `false`，`getFieldPath()` 分别为 `["user.name"]` 和 `user.name` |
| 第 7.1 节 `FormOrders::profile`，表单填写有效的 `admin_session` | 浏览器未携带同名 Cookie 时命中 POST。携带同名空 Cookie 时命中 COOKIE 并在 `Length` 失败。页面展示候选顺序，不提供 Cookie 覆盖框 |
| 前置方法和 action 各自默认读 JSON，同读 `id`，分别要求 `string` 和 `int`。另有两个字段分别读 `HEADER.X-Id` 与 `HEADER.x-id` | 调试页提供一个正文输入和一个请求头输入，各自保留两组要求。原文 `{"id":"7"}` 只发一次，正文分别交付 `'7'` 和 `7`。豁免后只展示 action 的要求 |
| 非可空 `settings` 缺键自动创建，子字段 `language` 必填 | 文档标明外层可省略及子字段必填，实际省略仍在 `settings.language` 失败。加外层 `Required` 后直接在 `settings` 失败 |
| 第 3.3 节的 `FileController::create`、`update` 和 `UploadRequest`，另将 `create` 的 `IsFile` 换成 `Optional` 后重测 | `create` 和根 DTO 的 `file` 均标为必填，`update` 的 `cover` 可选。换成 `Optional` 后 `file` 仍必填，缺文件时跳过规则，在交付阶段报 `field.missing` |
| 表单 action 的前置方法声明可选 `FILE`，分别保留和豁免该方法，均不选文件 | 保留时只有字段模式，仍发送 multipart。豁免后仅有 `POST`，可切换为表单原文。纯查询接口不发正文 |
| `POST` 单独使用或配合 `RAW_POST`，先填写表单，再切换原文并输入 `amount=100.00&name=Hello%20World&tag=a&tag=b` | 只发一份 URL 编码正文，文本与输入完全相同。保留重复键和 `%20`，不二次编码、不拼接表单。验签读取的原文一致，解析后的字段以 HTTP 组件为准 |
| 调试查询串、表单及 multipart 文本字段，勾选 `ids` 后填 `[1,null,2]`、`[]` 或 `{}` | 分别提示 `ids[1]` 或 `ids` 无法表达，均不发送。合法的 `0`、`false`、空串照常发送。JSON 正文可保留上述结构 |
| 同一来源同时填写 `settings` 和 `settings.name` | 无论顺序如何均停止发送，提示只选一种填写方式。不同来源的同名键不冲突 |
| multipart 中先选择文件，再填写同名文本和查询字段 | 三者可共存。再加入展开后与文本键重复的字段，发送前提示重复。下次发送重新查重 |
| 第 5.3 节的 JSON 分页字段全部省略，随后切到原文模式留空 | 字段模式发送 `{}`，交付默认页码 1。原文为空时发送空正文，绑定报 `parse.json` |
| 第 3.3 节的签名回调填写 `{"orderNo":9223372036854775809, "amount":1.00}` | 使用 JSON 原文输入。请求正文中的数字、空白和额外字段均保留，签名检查读到同一份文本。普通 JSON 切换到原文模式时也不合并先前填写的字段 |
| 仅有 `RAW_POST` 的 action，先用默认类型再手动指定 `application/xml` | 两次正文不变，仅请求头的 `Content-Type` 分别为 `text/plain`、`application/xml`。均不触发框架 XML 解析 |

**字段、规则与响应**

| 场景 | 核对结果 |
| --- | --- |
| 分别生成第 2.3 节两个 `save` 和第 9.1 节运费接口的文档并调试 | 根 DTO 展示 `notification`，嵌套形参展示 `settings.notification` 及外层自动创建行为。两个地址分别展示 `sender.city`、`receiver.city`，标明外层必填。按各自路径生成正文，不合并同类对象 |
| 对 `ParamDoc`、响应属性和内联 `ResponseField` 分别使用第 5 节的示例表 | 省略与 `[]` 均为零项，显式 `null` 为一项。核对五种标量或空值、带说明项和单个数组示例的数量、顺序与类型。三处都导出 `description`、`value`、`text`，`0`、`0.0`、`'0'` 和 `null` 的展示文本分别为 `0`、`0.0`、`"0"` 和 `null`。`deprecated: true` 只影响文档 |
| 分别生成第 8.1 节对象、`ResponseType::ARRAY`、根 `items` 和包装列表的文档 | 对象读 `fields`，普通数组的 `items` 为 `null`，根列表从 `items.fields` 展开 `[].id`，包装列表从 `result` 字段的 `items.fields` 展开 `result[].id`。不生成额外响应层 |
| 第 8.1 节 `MerchantResponse`、根整数列表与根枚举列表 | `roleIds.items.type` 为 `int`，`channels.items.type` 为 `string` 且有两个成员，`orders.items.fields` 展开 `orders[].id`。`channelInfo` 为 `object`，`fields` 为空，`items` 为 `null`，示例中的动态键保持原样。根整数列表与 `roleIds` 结构相同，根 `OrderStatus` 列表的 `items.enum` 有三个成员 |
| `OrderStatus::class` 分别用于根 `schema`、内联字段 `type`、属性推断和 `items` | 四个位置的类型和成员顺序完全一致，单值的 `enum` 与 `type` 同层，列表的 `enum` 在 `items` 内。内联 `order` 用 `type: CreateOrderResponse::class` 时展开 `order.id`。改用 `ResponseType::STRING` 只展示字符串。`ResponseField(OrderStatus::class)` 的首参只设置名称，`ResponseField(type: OrderStatus::class)` 才显式指定类型 |
| 响应类属性分别声明为 `?string`、`string`、无类型，另测内联 `new ResponseField('id', ResponseType::INT)` | `nullable` 依次为 `true`、`false`、`null`、`null`，列表元素仍不生成该键 |
| 根和字段分别使用 `items: ResponseType::BOOL`、`FLOAT`，字段用 `?array` 声明 | 分别得到元素类型 `bool`、`float`，外层均为 `array`，字段的 `nullable` 为 `true`，元素不带 `nullable`。标量元素的 `fields` 为空，不生成 `enum` |
| `items` 分别填 `ResponseType::ARRAY`、`OBJECT`、`'int'`、无值枚举或无映射属性的类。字段另测 `items` 分别与 `type: OrderStatus::class`、`type: ResponseType::ARRAY` 并存 | 仅生成文档时抛 `Annotation`，能定位到接口和冲突声明。`AnnotationChecker` 不读取响应注解 |
| 第 7.1 节继承的 `checkLogin`、豁免它的 `login`，再重写前置方法且只保留运行时注解 | 继承时 `admin_session` 展示“后台登录会话”，豁免时整个输入消失。重写后仍有字段与约束，说明为空。DTO 同名属性重写同样只看最终声明 |
| 只在辅助属性声明 `ParamDoc`，给 `DI`、`CONTEXT` 字段加示例，另在公开字段用 `Text` 指向不存在的文件 | 辅助属性与注入值都不出现在请求文档。公开字段只在生成文档时报告读取失败，HTTP 扫描、`AnnotationChecker` 和绑定均不读取文件 |
| 将第 8 节订单明细的 `quantity` 示例改为 `0`，接口 Markdown 同时列出损坏的 JSON 和结构不同的失败响应 | 文档保留 `0`、`Min(1)` 约束及两段原文。实际下单时，其余输入合法但 `items[0].quantity` 为 `0`，仍报 `Min`。另测损坏的 JSON，仍报 `parse.json` |
| 第 6.2 节 `PaymentRequest` 先改写 `Min` 的 `errorMsg`，再将文档模板覆盖为不含占位符的“金额不得低于下限” | 前者只改变失败消息，后者只改变规则说明。两次生成的 `Min` 规则的 `params` 均为 `{"min":1}`，字段描述、上界和消息键均不变 |
| 第 6.5 节两种 `mode=0` 的条件必填、`RateLimitRequest` 的分支内跳过 | 文档区分实际设置与补入默认值。`mode=1` 且值为 `1001` 时仅跳过分支内的 `Max(500)`，外层 `Max(1000)` 仍展示且运行时失败 |
| 同级引用 | `range` 仍展示 `min-price`。第 3.4 节的 `GET.id` 和 `HEADER.id` 同层存在时，分别引用两者的比较规则应展示对应的来源和键。两处实际读取键仍为 `id` |
| 第 9.1 节 `merchant` 的同名属性和子元素分别作为同级条件目标。另在第 3.5 节 `XmlAmount` 的 `currency` 上用 `RequiredWith(['value'])` 引用文本字段 | 两个 `id` 分别展示 `XML.@id`、`XML.id`。`value` 展示为 `#text`，完整位置为 `amount.#text`。规则仍按 PHP 名定位 |
| 服务端条件和自定义规则 | `RequiredIf` 引用 `CONTEXT` 时不输出内部键或匹配值。`MerchantAccountInput` 只展示 `account`。使用第 12.5 节的自定义说明模板时，`MerchantAccount` 的 `params` 为 `{"prefix":"M"}`，不含 `errorMsg`。跳过条件保持独立 |
| 自定义规则有 `strict = false` 或实现 `__isset()`，同组另有 `InArray([0], strict: false)` | 仅 `InArray` 追加“宽松比较”。不探测自定义规则的 `strict`，不触发其 `__isset()` |
| 第 5.5 节 `BatchIds`、第 8 节订单及第 9.2 节局部更新 | `ids` 标明已配置预处理，分别保留原串 `"1,2"` 与字符串数组 `["1","2"]`，元素约束单列，不输出处理器名称。第 9.1 节的 `permissions` 示例仍为字符串，交付类型为 `array`。未填写 `quantity` 时不代传 `1` 或 `2`。用 JSON 更新请求分别验证省略、显式 `null` 和 `0`，提交状态与手写请求一致 |
| 第 8.3 节的 `rows`、`wrapped` 和第 8.1 节内联的 `result` 字段 | 分别展示 `[].id`、含 `code` 和 `msg` 的 `result[].id`、仅有 `result[].id` 的根对象。无隐式包装 |
| 第 8.1 节 `merchantInfo` 的两条 200 声明，再追加一条 302 及 `Location` 说明 | HTML 与 JSON 依次保留 200、200、302。前两条分别含 `merchantId` 和 `appId`、`merchantId` 和 `hasAppId`，各自保留描述，字段不合并。第三条无正文结构。另测只给媒体类型时不补状态码 |
| `schema` 与根 `items` 同时出现，另测引用不存在的类 | 均在文档生成时报告对应接口与声明位置。用同一合法 DTO 分别声明 JSON 和 XML，展开相同字段，不生成 XML 节点 |
| 将 `JsonResponse::$msg` 移入 Trait，子类分别重写为 `#[ResponseField(name: 'message')]` 和无标记属性 | 直接继承保留 `msg`。两种重写分别只展示 `message` 和取消该字段，`code` 不受影响。扫描不调用响应类构造器 |
| 第 8 节响应类另加 `?CreateOrderResponse` 和 `DateTimeImmutable` 两个字段 | 保留可空对象的子字段。日期缺少显式类型时生成失败，指定 `ResponseType::STRING` 后通过。未标注的属性不展开 |
| 第 8 节的菜单树，再分别测试间接循环及两个兄弟字段复用 `MenuResponse` | 循环处保留字段并停止向下展开。两个兄弟字段各自展示 `id` 和 `children`，互不影响 |
| 同层两项分别显式命名和按属性名推断为 `user_id`，另测空响应类和内联列表中出现无名称的 `new ResponseField()` | 三种情况均在生成文档时抛出 `Annotation`。不同对象层中出现同名字段仍可正常展开 |
| `InArray([0, 0.0, '0', false])`，分支比较和两种空值策略分别用同一组值单独测试 | 结构化结果保留匹配值的类型，页面按 `[0, 0.0, "0", false]` 展示，整数与浮点数可区分 |
| 第 5.5 节的 `ChannelNotice` 将 `status` 改为可空，先后声明 `treatAsMissing: [1]` 与 `[OrderStatus::Paid]`，提交 `"SUCCESS"` | 前者交付 `Paid`，后者按缺键交付 `null`。页面分别展示 `[1]` 与 `[OrderStatus::Paid]`。另测嵌套匹配值 `[[OrderStatus::Paid]]`，保留两层括号。按第 12.5 节核对同名字符串、混合类型及关联键，使用实现 `JsonSerializable` 的枚举重测，序列化方法调用次数为 0 |
| 第 7.1 节 `FormOrders` 及第 8 节 Markdown | `login` 无会话输入，其余三个接口各显示一次“后台登录会话”。移走说明文件后 HTTP 扫描及调用仍可进行，生成文档报告文件位置，恢复后可重新生成 |
| 第 6.5～6.6 节的 66 条规则 | 内置约束有对应说明，`Func` 使用自定义校验提示。保留 `0` 与 `"0"`、宽松比较及分支范围。处理器、校验、跳过判断和业务回调调用次数均为 0 |
| 第 3.5 节 `ImportOrders::create` | 展示 `amount.@currency`、`amount.#text`、包装元素 `products` 和元素名 `product`。以完整 XML 文本调试，保留 CDATA 和空白。另测前置方法读取原文时仍只发一份正文 |

**情景与报文**

| 场景 | 核对结果 |
| --- | --- |
| 第 8.2 节登录及通知 | 登录表单为 `account=demo&password=example`，响应头说明与两条实际 `Set-Cookie` 分开展示。通知的 XML、签名头、`success` 和 `fail` 均保留，后一个情景没有请求 |
| 第 8.3 节的 `list`、`create`。另测子类直接继承、重写后只保留 `#[Api]` | `list` 仅有请求示例。`create` 的两个响应和两个情景各自有序，缺地址的示例正常展示。继承时保留，重写后两份列表均为空 |
| 两个同名情景，分别只给 `route: ['id' => 7], query: ['id' => 8]` 的请求和 `new ResponseExample(statusCode: 204)` | 不合并。路径与查询值独立保留，204 无正文。省略标题仍可展示，两侧都省略时生成失败 |
| JSON 示例分别传入 `[]`、`'{}'`、`'null'`、空串、`'{"amount":100.00}'` 和损坏的 `'{"amount":'` | 数组编码为 `[]`，其余均按原文展示。空串与未提供正文可区分。`scan()`、JSON 导出后解码和 HTML 文本内容一致 |
| `JsonRequestExample(['a' => 1], contentType: ContentType::XML)`，再加 `headers: ['content-type' => 'application/custom']` | 两次均按 JSON 编码。展示的媒体类型分别为 `application/xml`、`application/custom`，不重复添加头，不校验协议搭配 |
| `FormResponseExample(['a' => null, 'b' => [], 'c' => 0, 'd' => false, 'e' => ''])`，另测原文 `'a=&a=2'` | 数组得到 `c=0&d=0&e=`，原文保留重复键。`XmlResponseExample` 传文本时原样展示 |
| 基础类或 XML 便捷类传数组、JSON 数组含 `INF`、`Text` 文件缺失 | 分别报告不支持的编码、JSON 编码失败及文件读取失败，保留出错位置。修正后重新生成不受上次失败影响 |

### 9.5 首阶段不纳入验收的能力

#### 暂缓项

- 顶层 JSON 列表及其专用声明（`root: true`、`#[Root]`），见第 5.3 节。
- 解析 PHPDoc 泛型、自动构造日期、自动绑定无值枚举、自定义对象转换接口及自动响应 DTO。
- 多维列表（如 `list<list<int>>`）的递归元素类型声明和自动转换。普通数组可保留多维数据，`ListItems(validate: [new IsList()])` 可检查每行是否为列表。DTO 对象列表中各元素自己的列表字段仍按第 5.2 节处理。
- 同一个外部键的多文件上传（如 `photos[]`）。仍可声明多个不同键的单文件字段，见第 3.3 节。
- 第 8.2 节的报文示例先用于展示。一键载入调试、OpenAPI 导出及文档插件暂缓。

#### 明确不提供的能力

- 额外的 DTO 标记注解、形参来源注解、空标记接口和公共鉴权 DTO 注解。
- 4.x 参数模式兼容开关和 DTO 对象池。
- 依据请求头猜测参数来源。按第 3 节的声明取值。
- 不增加 `SkipIfMissing`。`treatAsMissing` 决定有效缺失，`Optional` 只看解析值是否为 `null`。需要区分缺键放行和显式 `null` 拒绝时，见第 9.2 节。
- XML 自动映射限第 3.5 节。根名校验、命名空间、XPath、XSD、SOAP、混合内容、特殊空值协议及复杂报文生成交给业务。框架不提供 XML 专用 DTO、校验器或自动降级。

## 10. 5.x 首阶段范围

RFC-0001 统一定义控制器生命周期、参数绑定与校验、响应文档、扫描缓存及文档生成。原规划的 RFC-0002～0005 中已定案的内容并入本稿。按第 14 节索引验收，暂缓项和明确排除的能力见第 9.5 节。

## 11. 核心决策

下表保留影响接口设计的选择，具体运行行为与验收条件见对应章节。

| 主题 | Revision 50 决策 | 章节 |
| --- | --- | --- |
| 控制器入口 | HTTP `__hook` 负责异常与收尾，`__executeAction` 查询注解接口表。无参直接调用。根 DTO 独占签名。形参模式每个字段均有 `Param`，可组合多个嵌套 DTO、标量、数组、列表、单文件和注入对象。`allowMethod` 精确匹配 | 2、7 |
| 扫描缓存 | 每进程按具体控制器、DTO 类分别发布首份成功定义。并发首次访问允许重复构建。已发布的框架配置只读。DTO 按入口检查用途，分发、`AnnotationChecker::check()` 和文档共用生效定义。仅文档按分组筛选 | 2.4、12.2 |
| 扫描职责 | `ControllerScanner` 先提取候选类名，再通过应用自动加载器筛选具体控制器。`FieldScanner` 读取形参和属性，构建 `FieldDefinition`。`DtoSchema` 检查 DTO 结构，`ControllerSchema` 检查 HTTP 用法并保存每个 action 的 `bodySources` | 2.4、3.1、12.2 |
| 扩展对象 | 验证器、跳过条件、`Func`、`PreCall` 和 `preHandler` 可携带状态。同一 Worker 内复用缓存定义中的对象，开发者负责跨请求隔离与并发访问 | 5.5、6.5、7.4、12.2 |
| 请求来源 | `Api` 与 `OnRequest` 各自用 `paramFrom` 指定默认来源，仅 GET、HEAD action 可隐式读 GET，字段 `from` 完整覆盖。`ROUTE` 只读路径捕获值。每个请求最多一种结构化正文解析方式，`RAW_POST` 与 `FILE` 不能同时生效 | 3 |
| 字段预处理 | 命中非 `null` 输入时调用一次 `preHandler`，再匹配 `treatAsMissing` 或 `treatAsNull`。缺键及默认值跳过处理器 | 5.5、6.1、9.1 |
| 绑定异常 | `ParamValidateFail` 按消息键区分原因。同一次绑定共用 `Binding\ValidationMessage`，按第 6.2 节选取文案。处理器失败保留原异常，控制流程及来源自身异常原样传播 | 1.2、6.1、6.2 |
| 请求 DTO | HTTP 按外部键映射，业务数组按 PHP 属性名读取，均不回退。`__construct(array $data = [])` 统一赋值、登记提交状态并初始化。直接 `new` 恢复可信数据 | 3.4、4.1、9.4、12.4 |
| 递归职责 | `ArgumentBinder` 直接递归校验 HTTP 与 `validate()`。`AbstractDto` 直接恢复业务数组。共用字段约束和标量转换，字段定义不持有或回调绑定器 | 4.1、12.1、12.4 |
| 非 HTTP 校验 | `SomeDto::validate($data, messages: $messages)` 复用绑定器和本次消息模板，忽略来源查找和别名，递归校验后返回 DTO。输入失败抛 `ParamValidateFail` | 4.1、6、9.4、12.4、13.7 |
| 默认值与嵌套实例 | 扫描时检查并转换静态默认值。DTO 列表默认值仅允许 `[]` 或可空时的 `null`。业务传入嵌套 DTO 实例时仅复用声明的具体类，保留对象身份及本层记录 | 2.4、4.1、5.2 |
| DTO 导出 | 按映射定义先选字段再读值。`FILTER_PROVIDED` 和 `hasProvided()` 共用提交集合。`FILTER_NOT_NULL` 按当前值筛选。两者可按位或组合。仅对声明的 DTO 结构递归 | 4.2～4.4、9.2、9.4 |
| DTO 字段复用 | 继承与 Trait 产生同层字段。同名属性采用最终声明，未标注时取消映射。形参与属性共用嵌套绑定，子字段禁止显式 `from`。非可空嵌套 DTO 缺键时先校验再按空对象绑定，子 DTO 只记录本层提交键 | 4.4～4.5、5.1、6.1、9.1 |
| 请求结构 | 形参与属性共用 `Param`。附加 `ListItems` 的顶层字段仅从 GET、POST、JSON、XML 读取。`FILE` 每个键只接收单个文件。JSON 超出整数范围的整数字面量按字符串读取 | 3、5 |
| XML | 默认读根的直接子元素，`XmlAttribute`、`XmlText`、`XmlItem` 分别映射属性、文本与包装列表。按请求复用 DOM，按声明提取，不支持的协议用 `RAW_POST` 自行解析 | 3.5、6.2、9.1、12.4 |
| 客户端输入 | 按实际解码值处理，不推断序列化前的值。多来源只标记一次必填性，内部注入值不要求客户端提交 | 3.2、6.4、9.2 |
| 字段准备 | `preparedValue` 保留准备结果，规则通过 `validationValue()` 按需读取校验值，交付成功才写 `deliveredValue`。默认值直接复用，单值及列表元素的标量或枚举转换、当前层容器检查均在本层规则前完成。缺键和 `null` 保留给规则判断，可空类型和默认值均不隐含 `Optional` | 5.2、5.4、6.1 |
| `BackedEnum` | 单值和 `ListItems(type: ...)` 共用底层转换。规则与导出使用底层值，业务接收成员，`Enum` 规则仍只校验 | 5.4、6.6、12.4～12.5 |
| 列表交付 | 本层规则通过后按下标逐项校验并完成交付检查，首个失败即停止。对象列表逐项进入子 DTO | 5.2、6.1、12.4 |
| 必填与非空 | `Required` 及三条条件必填规则触发后统一检查 `hasSet`。`NotEmpty` 单独检查解析值是否非空 | 6.5 |
| 条件校验 | `WhenIn` 看当前值，`WhenFieldIn` 看其他同级字段的值。声明式跨字段规则禁止引用自身。扫描时按组检查唯一性并分类，运行时先按 OR 判断跳过，再依次校验普通规则 | 6.5、12.4 |
| 验证器 | 66 条内置规则各自实现判断，不依赖其他验证器或 `ValueConverter`。`IsBool` 与 `bool` 接受范围一致。`ValidateRequest::containerType()` 只返回当前字段或元素的形态，`value()` 保持原有业务值 | 5.4、6.5、6.6、12.2、12.4 |
| 前置方法继承与排序 | 同名重写必须重新声明 `#[OnRequest]`，省略 `order` 时沿用原顺序，`paramFrom` 不随重写继承。具体控制器有多个前置方法时，最终顺序必须明确且唯一 | 7.2、9.3 |
| 部分豁免 | 控制器先排序，action 再按方法名过滤。按需绑定并执行剩余检查，全部放行后调用一次原生 `onRequest`，再绑定 action | 7.3、7.4、9.3 |
| 控制器属性 | 按最终声明注入 `Di` 或 `Context`，HTTP 方法检查通过后一次严格赋值，不随 Context 变化刷新 | 7.4、7.5、9.3 |
| 中断与共享 | 前置检查返回 `false` 中断后续业务。进入 `__hook` 后由 HTTP 收尾一次，action 返回值忽略。业务显式使用控制器属性共享数据 | 7.4、7.5、9.3 |
| 文档收录与地址 | 扫描目录或单个文件，用 `#[ApiGroup]` 选择控制器，HTML 按点号分层。每个接口展示一个路径，`pathMap` 按具体控制器类名和 action 原名覆盖默认路径，仅影响当前文档 | 2.5、9.4、12.5 |
| 字段文档 | `ParamDoc` 和 `ResponseField` 共用说明、多示例（`description`、`value`、`text`）和弃用标记。请求示例保留原始字段值，响应示例展示输出值，均不参与绑定和类型推断。调试允许填写原始输入及非法枚举值 | 5、8.1、12.5 |
| 响应与情景 | `ApiResponse` 说明响应结构、状态码和头的用途，根 `schema` 与字段 `type` 共用类名解析，列表只写 `items`，`ApiExample` 记录具体报文。各自可重复。仅在文档生成时读取，不限制实际输出 | 1.2、8、9.4、12.5 |
| 文档生成 | 业务描述、规则说明和失败消息各自独立。`scan()` 返回可直接编码为 JSON 的只读 `DocumentDto`，HTML 复用该结构。请求复用生效定义，响应沿当前路径展开，循环处保留字段并停止递归。调试不自动提交示例或默认值 | 2.5、6.4、8、12.5 |

### 11.1 比较与跳过规则的验收边界

| 已确定的行为 | 验收场景 |
| --- | --- |
| 支持 `strict` 的规则默认开启严格比较 | `?int $status = null` 仅声明 `InArray([0, 1])`，显式 `null` 失败。表单 `"0"` 转为整数后通过。仅将该条规则改为 `strict: false` 时，`null` 宽松命中 `0` |
| `SkipIfEmpty` 只判断解析值 | 仅 `null`、`''`、`[]` 命中。缺键补入 `5` 后仍执行 `Min(10)` 并失败 |
| 非可空嵌套 DTO 允许跳过规则 | `Optional`、`SkipIfEmpty` 及自定义跳过条件都只结束本组。缺键仍自动创建并检查子字段，显式 `null` 仍不能交付，非法容器在规则前失败 |

## 12. 代码结构定义

第 2～8 节定义对外行为，第 9 节验收业务场景，第 10～11 节概括范围与决策。本章只约定内部职责、数据结构与调用关系，第 13 节给出完整调用，第 14 节用于查找。业务代码无需依赖内部类。

### 12.1 目录与依赖方向

根命名空间为 `EasySwoole\HttpAnnotation`。`src/` 与 `tests/` 分别对应组件及其测试命名空间。以下列出关键文件，同类规则和属性注解按类名独立存放。

```text
src/
├── AnnotationController.php       HTTP 的执行策略入口
├── AnnotationChecker.php          按目录或单个文件检查运行时声明
├── Attributes/
│   ├── Api.php、ApiGroup.php       接口及文档分组
│   ├── ApiResponse.php            预期响应及响应头说明
│   ├── ResponseField.php          响应属性与内联字段
│   ├── ApiExample.php             一组请求与响应情景
│   ├── OnRequest.php、PreCall.php  实例前置方法及外部回调
│   ├── Param.php、ListItems.php    形参与 DTO 属性绑定、列表元素约束
│   ├── ParamDoc.php                请求字段说明、示例和弃用标记
│   ├── Xml/                        XmlAttribute、XmlText、XmlItem 读取位置声明
│   └── Property/                   Di、Context 等控制器属性注入声明
├── Enum/                           HttpMethod、ParamFrom、ParamType、ContentType、ResponseType
├── Bean/
│   ├── AbstractDto.php             validate 入口、业务数组恢复、统一赋值、提交记录与导出
│   ├── Description/               Text、Markdown 文档说明，文件延迟读取
│   └── Example/
│       ├── ExampleBody.php        共用正文读取、数组编码和媒体类型默认值
│       ├── RequestExample.php、ResponseExample.php   请求和响应的实际报文
│       ├── JsonRequestExample.php、JsonResponseExample.php
│       ├── XmlRequestExample.php、XmlResponseExample.php
│       └── FormRequestExample.php、FormResponseExample.php
├── Schema/
│   ├── ControllerScanner.php      用 PhpToken 发现候选类，按应用自动加载规则筛选具体控制器
│   ├── ControllerSchema.php       扫描并缓存控制器，检查签名、HTTP 来源、使用位置与前置顺序
│   ├── ActionDefinition.php       一个接口的 Api、业务方法、前置列表、正文来源和方法回调
│   ├── MethodDefinition.php       方法名、生效字段和可选的根 DTO 类名
│   ├── DtoSchema.php              按类收集并缓存映射属性，检查同级引用与嵌套循环
│   ├── FieldScanner.php           共用形参及属性反射、声明检查、默认值准备和规则组构建
│   ├── FieldDefinition.php        已检查的字段、XML 键名、来源兼容性、值准备、结构判断和属性读写
│   ├── ValueConverter.php         静态默认值、绑定和直接恢复共用的标量与枚举转换
│   └── ConversionFailure.php      内部传递类型转换的消息键和可选元素下标
├── Binding/
│   ├── RequestInput.php           当前分发的来源读取、JSON 解码与 XmlInput 的延迟创建
│   ├── XmlInput.php               解析并持有本次分发的 DOM，按字段声明提取 XML 结构
│   ├── ArgumentBinder.php         HTTP 与 validate 的同层准备、规则、列表交付、子层递归和字段路径定位
│   ├── ValidationMessage.php      读取与绑定按本次消息配置生成 ParamValidateFail
│   └── FieldValue.php             来源、路径、缺失状态、准备值、按需复用的校验值和交付值
├── Validator/
│   ├── AbstractInterface/         AbstractValidator、SkipConditionInterface
│   ├── ValidateRequest.php        只读查询当前字段与同级解析状态，提供当前字段或元素的容器形态
│   ├── RuleGroup.php              编译各组与分支，检查同级引用，运行时调度规则
│   └── Min.php、WhenIn.php 等      每条规则独立实现
├── Exception/                      Annotation、ParamValidateFail、RequestMethodNotAllow
└── Document/
    ├── Document.php                筛选分组，确定路径，读取情景，生成 DocumentDto 与 HTML
    ├── Bean/                       DocumentDto、GroupDto、ApiDto，只保存文档展示数据
    ├── Config.php                  当前文档的项目信息、服务地址、pathMap 和规则说明模板
    ├── RequestSchema.php           按生效字段读取 ParamDoc，按第 6.4 节确定必填性、调试输入和正文发送方式
    ├── ResponseSchema.php          展开根类型、内联字段和响应类，统一解析列表元素
    ├── RuleDescription.php         读取规则组，生成有层级的约束说明
    ├── FieldFormat.php             请求与响应的字段示例、枚举成员、匹配值及展示文本
    ├── doc.tpl                     HTML 模板
    └── assets/                     展示文档与发起调试请求
tests/
├── Schema/                         类发现、声明扫描、来源复制、正文冲突及标量与枚举转换
├── Binding/                        读取、递归绑定、异常定位、消息模板及调用隔离
├── Bean/                           数组恢复、初始化、提交状态与递归导出
├── Validator/                      单条规则正反例与规则组组合
├── Document/                       目录扫描、路径映射、规则说明、响应类型、报文编码、输出一致性与调试提交
└── Integration/                    HTTP 分发、继承、鉴权豁免和中断顺序
```

`AnnotationController` 依赖 HTTP 的 `Controller`，只调度扫描结果和当前请求的绑定。`Document` 复用生效的接口与请求定义，独立读取文档注解，不实例化控制器、调用业务回调或访问容器。校验器从当前校验上下文取得值，不反查控制器、Request 或其他验证器。HTTP 组件无需加载注解组件。

`Schema` 负责声明与字段类型约束。扫描默认值、请求绑定、业务数组校验和直接恢复都使用 `Schema\ValueConverter`。转换失败由 `Schema\ConversionFailure` 携带消息键和可选下标。字段扫描与类型转换无需依赖 `Binding` 中的请求对象或消息处理。

`Binding` 使用已发布的定义处理本次输入，由 `Binding\ValidationMessage` 构造参数异常。`Validator` 负责规则判定与分支调度，`ValidateRequest` 仍只读访问本次 `FieldValue`。定义对象不持有绑定器、消息回调或请求数据。`Document` 只读已发布的定义，正文发送模式和展示文本只在文档层生成。

#### 类、方法与调用方

下表和第 12.4 节的方法签名用于约定内部调用。下文 PHP 片段按类节选，省略命名空间、导入和已列出的方法。定义类的公开只读属性直接供运行时和文档读取，业务通过注解、`AbstractDto`、`AnnotationChecker` 和 `Document` 使用组件。直接恢复由 DTO 自身处理，无需额外的恢复器、绑定模式枚举或请求级全局对象。

| 类 | 主要方法 | 调用方与结果 |
| --- | --- | --- |
| `Schema\ControllerScanner` | `static classes(string $path): iterable` | 内部 `candidateNames(string $source): iterable` 只读源码。`classes` 筛选后供 `AnnotationChecker` 和 `Document` 共用 |
| `Schema\ControllerSchema` | `static get(string $class): self`、`findApi(?string $action): ?ActionDefinition` | 内部用 `resolveFields` 统一解析 action 与前置方法的顶层来源。控制器按原名查接口。声明检查和文档共用已发布定义 |
| `Schema\DtoSchema` | `static get(string $class): array` | 扫描、绑定、构造、导出和文档按 PHP 属性名读取 `array<string, FieldDefinition>` |
| `Schema\FieldScanner` | `static fromParameter(ReflectionParameter $parameter): FieldDefinition`、`static fromProperty(ReflectionProperty $property): FieldDefinition` | 两个入口共用内部 `build`，由 `ControllerSchema` 和 `DtoSchema` 分别调用 |
| `Schema\FieldDefinition` | `withSources(array $sources): self`、`xmlKey(): string`，其余见第 12.4 节 | 只在 HTTP 顶层需要继承来源时生成生效定义。XML 键由字段声明确定 |
| `Schema\ValueConverter` | `static convert(ParamType $type, mixed $value)`、`static convertEnum(string $class, ParamType $type, mixed $value): BackedEnum` | 单值和列表共用标量转换，枚举再按底层值取成员 |
| `Schema\ConversionFailure` | `__construct(string $messageKey, ?int $index = null, ?Throwable $previous = null)` | 转换层只提供失败信息，各入口按第 12.4 节处理 |
| `Enum\ParamFrom` | `static normalize(self\|array $input, string $location): array`、`allowsMethodDefault()`、`isExclusive()`、`isInjected()`、`isBodySource()` | 规范化及来源自身的固定特征，见第 2.5、3.1 节 |
| `Binding\RequestInput` | `__construct(Request $request, ValidationMessage $messages)`、`read(FieldDefinition $field, string $method): array` | 绑定器只在 HTTP 根层调用。按位置返回 `[$missing, $value, $sources]`。读取错误按第 6.2 节定位 |
| `Binding\XmlInput` | `__construct(string $body, ValidationMessage $messages)`、`read(FieldDefinition $field, string $method): mixed` | `RequestInput` 按需创建。直接返回映射值，缺失返回 `null`，空文本保留 `''`。由本次 `read` 指定所属方法 |
| `Binding\ArgumentBinder` | `arguments(MethodDefinition $method): array`、`static validateDto(string $class, array $data, array $messages): AbstractDto` | 控制器取得位置实参，`AbstractDto::validate()` 取得已校验的实例 |
| `Binding\ValidationMessage` | `__construct(?Closure $templates = null)`、`failure(...)`、`ruleFailure(...)` | 读取与绑定共用一个实例，失败时才解析文案，见第 12.4 节 |
| `Validator\RuleGroup` | `firstFailure(ValidateRequest $request): ?AbstractValidator` | 绑定器取得首个具体失败规则。分支递归只发生在规则组内 |
| `Validator\ValidateRequest` | `__construct(array $values, string $name)`、`value()`、`isMissing()`、`hasSet()`、`containerType()` | 验证器按第 6.5 节查询当前字段和同层值，不取得 HTTP 请求 |
| `Bean\AbstractDto` | `__construct(array $data = [])`、`static validate(array $data, array $messages = []): static`、`hasProvided(string $property): bool`、`toArray(int $filter = 0, ?array $only = null, array $except = []): array` | 直接恢复、校验、提交状态与导出见第 4 节。内部恢复和赋值见第 12.4 节 |

`ActionDefinition`、`MethodDefinition` 用构造器保存扫描结果，见第 12.2 节。`FieldValue` 只在运行时创建。控制器入口及文档类的调用分别见第 12.3、12.5 节。

```text
声明检查 / 文档扫描 → ControllerScanner → ControllerSchema → ActionDefinition
普通形参 → ControllerSchema → FieldScanner::fromParameter ─┐
DTO 属性 → DtoSchema        → FieldScanner::fromProperty  ─┴→ FieldDefinition

HTTP 分发 → AnnotationController → ArgumentBinder::arguments → bindFields
                                                        或 → bindDto → bindFields
业务校验 → AbstractDto::validate → ArgumentBinder::validateDto → bindDto → bindFields
业务恢复 → new DTO($data) → AbstractDto::restoreField → new 子 DTO($data)
```

前两条绑定路径在同层准备和调用规则后，由绑定器直接递归。所有已绑定 DTO 只在该层交付成功后构造。直接恢复不会进入绑定器。三个入口最终都由 `AbstractDto` 写入属性并登记本层提交键。

### 12.2 扫描、缓存与实例所有权

#### 三种定义

`ControllerSchema` 本身就是具体控制器的扫描结果。`DtoSchema` 按 DTO 类返回本层的 `array<string, FieldDefinition>`。这两处直接持有各自的进程内缓存。只为接口、方法和字段保留以下三种定义。

| 类型 | 保存内容 | 复用方式 |
| --- | --- | --- |
| `ActionDefinition` | 一个接口的 `Api`、action 方法、已排序且移除豁免项的前置方法列表、可选的方法级 `PreCall` 和去重后的 `bodySources` | 按 action 声明原名查找。只有接口需要 HTTP 方法限制和前置列表 |
| `MethodDefinition` | 最终生效的方法名、按签名或第 4.5 节反射顺序排列的字段、可选的根 DTO 类名 | action 与 `#[OnRequest]` 共用。多个接口引用同一生效前置方法，不复制其字段或规则组 |
| `FieldDefinition` | PHP 字段名、外部键、有序来源、可选 XML 标记、类型、可空性、已准备的默认值及其存在标记、可选预处理器、两组输入匹配值、字段规则组、嵌套 DTO 类名或列表元素配置及规则组 | 形参与 DTO 属性共用。DTO 自身声明可保留未指定来源，HTTP 方法的顶层字段须已确定来源 |

```php
final readonly class ActionDefinition
{
    /**
     * @param list<MethodDefinition> $onRequests
     * @param list<ParamFrom> $bodySources
     */
    public function __construct(
        public Api $api,
        public MethodDefinition $method,
        public array $onRequests,
        public array $bodySources,
        public ?PreCall $preCall = null,
    ) {}
}

final readonly class MethodDefinition
{
    /** @param array<string, FieldDefinition> $fields */
    public function __construct(
        public string $name,
        public array $fields,
        public ?string $dtoClass = null,
    ) {}
}
```

`fields` 用 PHP 字段名作键。`MethodDefinition::$dtoClass` 只指定根 DTO。形参模式下它始终为 `null`，包括唯一形参为 `#[Param] SettingsDto $settings` 的情况。该字段的 `FieldDefinition::$dtoClass` 才是 `SettingsDto::class`。根 DTO 模式直接保存顶层属性，不额外创建形参字段。下表的 `dtoClass` 列指方法定义。

| 方法 | `fields` 的有序键 | `dtoClass` | 调用实参示例 |
| --- | --- | --- | --- |
| `FormOrders::profile` | `[]` | `null` | `[]` |
| `FormOrders::checkLogin` | `['session']` | `null` | `[$session]` |
| `FormOrders::list` | `['page', 'keyword']` | `null` | `[1, 'book']` |
| `AdminBase::checkTenant` 的继承实现 | `['tenantId']` | `TenantRequest::class` | `[$tenantRequest]` |
| `save(SettingsDto $settings)` | `['language', 'notification']` | `SettingsDto::class` | `[$settings]` |
| `save(#[Param] SettingsDto $settings)` | `['settings']` | `null` | `[$settings]` |
| `calculateFreight` | `['sender', 'receiver', 'weight']` | `null` | `[$sender, $receiver, 500]` |

#### 缓存入口与生命周期

每个 Worker 进程在首次访问某个具体控制器时扫描该类的全部运行时声明。声明检查或文档生成也可以先触发扫描。同一进程后续查同一类直接使用已发布的接口表。独立文档进程按相同规则自行建立定义，Worker 重启后按需重建。无需跨进程同步、过期时间或额外的缓存管理器。

以下只展示 `ControllerSchema` 的缓存和查询部分。`scan` 负责下文两步扫描，返回新实例。`get` 接收已加载的具体控制器声明名。

```php
final class ControllerSchema
{
    /** @var array<class-string, self> */
    private static array $cache = [];

    /** @param array<string, ActionDefinition> $actions */
    private function __construct(
        public readonly string $class,
        public readonly ?PreCall $preCall,
        public readonly array $properties,
        public readonly array $actions,
    ) {}

    public static function get(string $class): self
    {
        if (isset(self::$cache[$class])) {
            return self::$cache[$class];
        }

        $schema = self::scan($class);

        return self::$cache[$class] ??= $schema;
    }

    public function findApi(?string $action): ?ActionDefinition
    {
        return $action === null ? null : ($this->actions[$action] ?? null);
    }
}
```

**首次成功发布后复用。** `scan` 在局部完成构建，返回后再检查缓存并写入。若扫描期间发生协程切换，多个协程可以同时构建。最先成功发布的定义保留，其他成功完成构建的调用也返回该定义。`DtoSchema` 对本层字段声明采用同一约定。无需协程锁或等待队列。扫描抛错时向本次调用方传播异常，不写入失败结果，也不清除其他协程已发布的定义。

所有接口的运行时声明都通过检查后才写入该类的缓存。任一接口的运行时声明错误会使本次整类扫描失败，即使首次请求访问的是另一个接口。缓存命中后，绑定器直接读取方法定义，无需重新反射形参、实例化注解、分类规则、排序或过滤豁免。扫描时，根 DTO、嵌套对象和列表元素 DTO 共用 `DtoSchema`，按第 4 节递归展开。直接交付的注入对象不触发 DTO 扫描。

#### 配置和请求状态

| 数据 | 产生时机与持有者 | 复用范围与禁止项 |
| --- | --- | --- |
| 类反射 | HTTP `ReflectionCache`，传入已加载类的声明名 | 复用反射，不用路由字符串或用户提供的类名作为键 |
| 控制器定义 | `ControllerSchema` 首次扫描具体控制器，或由声明检查、文档生成提前触发 | 类级缓存。只在完整检查成功后发布，按原名查 action。不同子类分别计算，未命中不新增键 |
| 文档专用声明 | 生成文档时按需实例化 `ApiGroup`、`ParamDoc`、`ApiResponse`、`ApiExample` 和 `ResponseField` | HTTP 分发和 `AnnotationChecker` 不实例化这些注解。示例对象、文件内容及格式化结果不写入运行时定义缓存，PHP 类自身的注解元数据仍随类加载 |
| DTO 声明 | `DtoSchema` 按具体类读取本层映射属性 | 只缓存已检查的本层声明。入口来源、嵌套用途、展开路径和外部错误路径不回写 |
| 生效字段与规则组 | `MethodDefinition` 保存生效字段，字段持有已分类的规则组和规则实例 | 框架不把本次输入、注入结果、跳过结果或失败原因写回定义。内置动态时间规则只保存阈值表达式 |
| 预处理和消息 | `FieldDefinition` 缓存已检查的处理器。每次 HTTP 分发或 `validate()` 各自建立 `ValidationMessage` | 控制器闭包、业务模板、当前语言及渲染结果只属于本次调用 |
| `RequestInput` | 在属性注入后创建，传给本次分发的绑定逻辑 | 同次调用按需复用解析结果，`XmlInput` 和 DOM 不进入定义缓存。DI、Context 在各字段绑定时读取，不提前做全量快照 |
| `FieldValue` 和提交集合 | `FieldValue` 及其数组视图只属于当前方法本次绑定或一次业务数组校验。DTO 构造器按第 4.1 节登记本层提交键 | 每个 DTO 独立持有私有集合。已有子实例被复用时保留它自己的记录 |

#### 常驻 Worker 中的扩展对象

**同一 Worker 内，复用同一份缓存定义的请求和协程会共享其中的验证器、跳过条件以及 `Func`、`PreCall`、`preHandler` 引用的对象。** 同一进程内的非 HTTP 校验也可能复用 DTO 字段上的规则和预处理器。不同声明即便使用同一个类，也不保证得到同一个对象。不同 Worker 的进程内状态各自独立，重启后重新建立。

框架允许扩展有状态，不检查对象内部属性，不按请求克隆、重建、加锁或重置。`ActionDefinition` 及其持有的 `Api` 均只读，禁止改写 `allowMethod` 或向 `ignoreOnRequest` 追加元素。`readonly` 不冻结被引用对象的内部状态。框架和文档生成器按只读方式使用已发布的字段定义和规则配置，扩展自身的业务状态由开发者管理。

- 需要跨请求复用的计数或缓存可以保留在实例中。开发者负责并发访问、数据隔离和过期清理，尤其要考虑协程让出后其他请求可能已修改同一对象。
- 当前用户、租户、请求、DTO 和校验上下文等请求级数据建议放在本次调用的局部变量中。若由扩展长期持有，可能导致跨请求污染和内存占用增长。请求结束不会自动清空扩展属性。

例如下面的处理器统计该实例处理过的非 `null` 字符串次数。计数只反映当前实例的调用情况，不能作为全局请求数。

```php
final class CountingTrim
{
    private int $calls = 0;

    public function __invoke(string $value): string
    {
        ++$this->calls;
        return trim($value);
    }

    public function calls(): int
    {
        return $this->calls;
    }
}

class NameInput extends AbstractDto
{
    #[Param(preHandler: new CountingTrim())]
    public ?string $name = null;
}
```

#### 扫描职责与 DTO 使用位置

**单字段扫描。** `FieldScanner::fromParameter()` 与 `fromProperty()` 分别读取形参和属性的类型、名称、默认值及注解，内部 `build` 共用第 2.4、3.5 和 5 节的声明检查。它调用 `RuleGroup` 编译规则，用与实际输入相同的转换逻辑准备静态默认值，返回 `FieldDefinition`。不保留反射对象，不调用处理器或执行规则。

**同级引用在本层字段收齐后检查。** `DtoSchema` 对最终映射属性、`ControllerSchema` 对普通形参分别向 `RuleGroup` 提供当前字段名和本层 PHP 字段名集合。检查覆盖两侧分支，任何目标都必须存在且不能是当前字段自身。`ListItems::$validate` 没有可引用的同级字段。根 DTO 用于某个 HTTP 方法时沿用已检查的引用，不按外部键重新检查。

**控制器按两个步骤扫描。**

1. **按具体控制器。** 检查保留名及注解组合，收集最终注册的 action，逐层检查前置方法声明及重写。每个生效前置方法只建立一份 `MethodDefinition`，按第 7.2 节排序一次。两种方法都在建立定义时独立解析顶层来源。
2. **按 action。** 检查 `ignoreOnRequest` 并按原顺序保留未豁免的方法引用。汇总 `bodySources`，按第 3.2 节检查 HTTP 方法和正文冲突，通过后生成 `ActionDefinition`。

**扫描异常定位。** 若 `Annotation` 消息以当前控制器完整类名和 `::` 开头，直接传播该异常。父类声明和 DTO 字段错误仍在外层注明当前控制器，并通过 `getPrevious()` 保留原异常。例如本类声明显示 `Order::create.price`，子类继承该方法时显示 `ChildOrder: Order::create.price`。

**来源只规范化一次。** `FieldScanner` 对显式 `from`、`ControllerSchema` 对方法 `paramFrom` 分别调用 `ParamFrom::normalize()`。未指定时保留 `null`。`ParamFrom` 只描述来源本身，不访问请求或 DTO。`ControllerSchema` 按当前方法独立解析顶层字段，`$location` 标识具体控制器和方法。

```php
private static function resolveFields(Api|OnRequest $declaration, array $fields, string $location): array
{
    $defaults = null;
    if ($declaration->paramFrom !== null) {
        $defaults = ParamFrom::normalize($declaration->paramFrom, $location);
        foreach ($defaults as $source) {
            if (!$source->allowsMethodDefault()) {
                throw new Annotation("Invalid paramFrom $source->name at $location");
            }
        }
    } elseif ($declaration instanceof Api
        && in_array($declaration->allowMethod, [HttpMethod::GET, HttpMethod::HEAD], true)) {
        $defaults = [ParamFrom::GET];
    }

    foreach ($fields as $name => $field) {
        if ($field->sources !== null) {
            continue;
        }
        if ($defaults === null) {
            throw new Annotation("Missing source for $location parameter $name");
        }
        $fields[$name] = $field->withSources($defaults);
    }
    return $fields;
}
```

`FieldDefinition` 在构造时对非空来源列表执行 `assertSources`，通过 `isExclusive()` 及字段种类、类型、预处理器检查兼容性。`withSources` 用相同的构造检查生成生效定义，复用规则组、处理器和已准备的默认值。显式来源完整覆盖默认来源。`isInjected()` 只识别 DI 和 Context，文件另按 `FILE` 处理。

**`withSources` 的复制契约。** 仅对未声明来源的顶层字段调用。返回新定义，只有 `sources` 替换为已规范化的默认列表。原定义及此前生成的其他入口定义保持不变。复制时传入 `defaultValuePrepared: true`，只跳过默认值的重复准备，仍执行来源检查。该参数不保存为属性。以下为 `tests/Schema` 中对每组合法样本执行的断言，`$field` 是扫描得到的原定义。

```php
$before = get_object_vars($field);
self::assertNull($field->sources);
$effective = $field->withSources($sources);

$expected = $before;
$expected['sources'] = $sources;
self::assertNotSame($field, $effective);
self::assertSame($before, get_object_vars($field));
self::assertSame($expected, get_object_vars($effective));
```

全属性比较只用于测试。严格比较同时检查配置的类型、顺序及对象身份。用多组样本覆盖互斥配置，新增属性有非默认取值时同步补样本。

**正文来源只分析一次。** `ControllerSchema` 先按执行顺序遍历生效前置方法的顶层字段，再遍历 action 的顶层字段，保留首次出现的正文来源。结果仅用于组合检查和文档生成，不改变单字段候选顺序，不触发请求读取。

```php
/** @return list<ParamFrom> */
private static function collectBodySources(array $onRequests, MethodDefinition $method): array
{
    $sources = [];
    foreach ([...$onRequests, $method] as $current) {
        foreach ($current->fields as $field) {
            foreach ($field->sources as $source) {
                if ($source->isBodySource()) {
                    $sources[$source->name] = $source;
                }
            }
        }
    }
    return array_values($sources);
}
```

例如前置方法读 `RAW_POST`，action 两个字段分别读 `[GET, JSON]` 和 `JSON`。生效定义保存 `[RAW_POST, JSON]`，文档选择 `json-raw`。若此接口豁免该前置方法，结果为 `[JSON]` 和 `json`。发送方式按集合判断，不依赖出现顺序。

| 时机 | 检查内容 |
| --- | --- |
| `DtoSchema` 首次读取 DTO | 检查 DTO 类及属性，按第 4.5 节收集最终映射字段，逐个调用 `FieldScanner::fromProperty()`。检查本层引用，沿嵌套 DTO 和 列表元素 DTO 当前路径检查循环，退出后移出路径。兄弟字段可复用同一 DTO |
| `new SomeDto($data)`、`SomeDto::validate($data)` | 直接读取 `DtoSchema`，保留显式来源与单字段声明检查。按属性名取值，不查容器或请求，不做 HTTP 默认来源解析、外部键查重、请求体冲突或嵌套位置检查。直接构造按第 4.1 节恢复，只有 `validate()` 执行预处理、空值匹配及规则 |
| `ControllerSchema` 构建方法 | 按第 2.3 节一次判定签名。全部标注 `Param` 时逐个调用 `FieldScanner::fromParameter()`，即使只有一个 DTO 也按字段处理。仅根 DTO 模式直接取 `DtoSchema` 作为本层字段。两种方法均按上例解析来源。按第 3.4 节检查同层重复映射 |
| `ControllerSchema` 展开 HTTP 嵌套对象或列表元素 DTO | 形参与属性均按 `FieldDefinition` 的嵌套类名或元素类名读取 `DtoSchema`。拒绝子字段显式指定 `from`，检查当前层的读取位置冲突。命中 DTO 缓存也要检查该用法 |
| 组装具体 action | `collectBodySources` 的结果经检查后原样写入 `ActionDefinition::$bodySources`。文档复用该列表，不重新计算豁免或检查正文冲突 |
| `ControllerSchema` 检查 XML 用法 | 仅对有效来源含 XML 的方法字段及其嵌套层，检查文本与子元素互斥、同层文本唯一、按位置查重。若同时有其他候选来源，按各来源分别检查。单字段标记组合的合法性仍由 `FieldScanner` 检查 |

例如 `UserDto` 有 `#[Param(from: ParamFrom::HEADER)] public int $userId;`，单独用作根 DTO 合法。另一个控制器用 `#[Param] public UserDto $user;` 嵌套它时，该用法在 `user.userId` 处失败。此次失败的控制器定义不进入缓存，合法的 `UserDto` 本层声明仍可复用。

**同一列表声明的不同用法。** 以下两个入口分别使用查询串和业务数组。

```php
class SearchIds extends AbstractDto
{
    #[Param]
    #[ListItems(type: ParamType::INT)]
    public array $ids;
}

class SearchController extends AnnotationController
{
    #[Api]
    public function search(SearchIds $request): void
    {
        $this->writeJson(200, $request->ids);
    }
}

$data = ['ids' => ['1', '2']];
$input = SearchIds::validate($data);
$restored = new SearchIds($data);
```

向 `search` 发送查询串 `ids[]=1&ids[]=2`，方法收到的 `$request->ids`、业务校验的 `$input->ids` 和直接恢复的 `$restored->ids` 均为 `[1, 2]`。若仅将接口改为 `#[Api(paramFrom: ParamFrom::COOKIE)]`，列表继承了不允许的来源，只有该 HTTP 用法扫描失败。若在列表字段的 `Param` 上显式指定 `from: ParamFrom::COOKIE`，则字段声明本身非法，三个入口都会在读取定义时抛出 `Annotation`。

**内部调用示例。** 沿用上面的 `SearchController`。在 HTTP 分发内给定查询串为 `ids[]=1&ids[]=2` 的 `Request $request`，以下代码演示已注册接口从扫描到绑定的过程。完整的方法检查和前置顺序见第 12.3 节。

```php
$schema = ControllerSchema::get(SearchController::class);
$action = $schema->findApi('search');
$method = $action->method;
$declared = DtoSchema::get(SearchIds::class)['ids'];
$effective = $method->fields['ids'];

assert($declared->sources === null);
assert($effective->sources === [ParamFrom::GET]);

assert($action->bodySources === []);
$messages = new ValidationMessage();
$binder = new ArgumentBinder(new RequestInput($request, $messages), $messages);
[$dto] = $binder->arguments($method);
assert($dto instanceof SearchIds && $dto->ids === [1, 2]);
assert($dto->hasProvided('ids'));
```

若签名改成 `search(#[Param] #[ListItems(type: ParamType::INT)] array $ids)`，同一调用返回 `[[1, 2]]`，`$method->dtoClass` 为 `null`。`#[OnRequest]` 直接复用 `arguments()`，按该方法自己的字段表取值。

请求 URL、字段值和校验结果都不作为缓存键。HTTP 的 `Dispatcher::initialize()` 负责目录索引及路由，不能据此认定全部注解已经扫描。

#### 主动检查运行时声明

加载应用自动加载器后，可在 CI、部署检查或 Worker 启动时主动调用 `AnnotationChecker::check(string $path): void`。默认分发仍按需扫描。以下两种调用任选其一。

```php
use EasySwoole\HttpAnnotation\AnnotationChecker;

AnnotationChecker::check(EASYSWOOLE_ROOT . '/App/HttpController');
// 只检查一个文件时使用下面的调用
// AnnotationChecker::check(EASYSWOOLE_ROOT . '/App/HttpController/OrderController.php');
```

`Schema\ControllerScanner::classes(string $path): iterable` 供 `AnnotationChecker` 和 `Document` 共用。目录递归遍历 PHP 文件，单文件只检查自身。路径不存在时抛 `Annotation` 并指出路径。正常请求按已选定的控制器类查 `ControllerSchema`，不扫描源码目录。

**先发现候选类名。** 对每个文件的源码使用 `PhpToken::tokenize()`。忽略空白、注释和文档注释，只接受 `class` 后的具名标识符，按当前命名空间拼接完整类名。以下是 `ControllerScanner` 内部方法。

```php
/** @return iterable<string> */
private static function candidateNames(string $source): iterable
{
    $namespace = '';
    $previous = null;
    foreach (\PhpToken::tokenize($source, TOKEN_PARSE) as $token) {
        if ($token->isIgnorable()) {
            continue;
        }
        if ($previous === T_NAMESPACE) {
            $namespace = $token->text === '{' ? '' : $token->text . '\\';
        } elseif ($previous === T_CLASS && $token->id === T_STRING) {
            yield $namespace . $token->text;
        }
        $previous = $token->id;
    }
}
```

**再筛选具体控制器。** 以下是 `classes()` 处理单个文件内容的片段。只对候选名触发应用自动加载，按反射取得声明原名。分组筛选留给文档入口。

```php
foreach (self::candidateNames($source) as $class) {
    if (!is_subclass_of($class, AnnotationController::class)) {
        continue;
    }
    $reflection = new ReflectionClass($class);
    if (!$reflection->isAbstract()) {
        yield $reflection->getName();
    }
}
```

静态提取不执行源码。`is_subclass_of()` 可能触发 Composer 自动加载，候选类所在文件的顶层代码仍可能执行。扫描器不逐文件 `require_once`，不实例化控制器，也不自行解析继承链。业务应保证候选控制器可自动加载。同文件有多个类时，可通过 Composer classmap 提供映射。

```php
final class AnnotationChecker
{
    public static function check(string $path): void
    {
        foreach (ControllerScanner::classes($path) as $class) {
            ControllerSchema::get($class);
        }
    }
}
```

无论是否声明 `#[ApiGroup]`，均检查该路径下的具体控制器及其引用的请求 DTO，复用本节的签名、前置顺序与豁免、字段、来源、XML 映射和规则声明检查。首个声明错误直接抛出，已成功发布的定义仍可复用。检查不实例化控制器，不调用业务处理器或验证规则，不读取请求、DI 或 Context，不检查路由可达性。分组、响应、情景注解的读取以及文件读取留到生成文档时执行。独立进程执行检查不会预热其他 Worker。

#### 缓存验收

用扫描次数、对象身份和方法调用记录验证以下场景。每行独立运行，首次访问指该进程尚未缓存目标类。除并发用例外按顺序执行。比较合法和非法入口时使用不同的具体控制器，避免同一控制器整类扫描失败影响对照。

| 输入或操作 | 预期行为 |
| --- | --- |
| 目录包含已分组的合法控制器和未分组的控制器，后者有一条引用不存在字段的规则 | `Document::scan()` 仅收录前者。`AnnotationChecker::check($dir)` 指出后者的错误。只检查前者的 PHP 文件时通过，检查不存在的路径时指出路径 |
| 仅含注释、字符串中的 `class Fake`、`Foo::class`、匿名类和顶层计数语句的文件 | 候选名为空，不触发候选类自动加载，计数不变。目录和单文件入口都验证 |
| 通过 classmap 加载同一文件内的普通类、抽象控制器和两个具体注解控制器，仅一个带 `ApiGroup` | 静态提取四个完整类名，不执行文件。筛选时允许自动加载执行顶层代码。`classes()` 只返回两个具体控制器，`check()` 检查两个，文档只收录已分组的一个 |
| 分别扫描分号式命名空间、多个括号式命名空间和 `namespace { ... }`，在 `class` 与类名间加入注释 | 按声明顺序取得完整类名，保留大小写，全局命名空间不沿用前一段前缀。忽略接口、Trait 和枚举 |
| 对合法目录先执行 `check` 再分发，同一进程另测说明文件缺失或响应类无映射属性 | 运行时声明检查通过，首次请求复用已发布的定义。检查期间构造控制器、查询容器、执行规则和调用前置方法的次数均为 0。两种文档错误仅在生成对应文档时报告 |
| 在已分组接口的 `ApiExample` 中使用带构造计数的 `RequestExample` 子类和文件正文，依次执行 `check`、分发、两次 `scan()`，两次间修改文件 | 前两步实例化次数为 0，不读文件。两次文档各创建一次示例，各自保留当时的内容。已发布的运行时定义保持同一实例 |
| 同一控制器两个 POST 接口分别保留和豁免读取 `RAW_POST` 的前置方法，均读取多个 JSON 字段 | 按本节示例核对 `bodySources` 和文档 `bodyMode`。先后生成两份文档，扫描结果不变，均未解析正文。另测 `POST` 与 `FILE` 得到 `multipart`，只有查询串和请求头时得到 `none` |
| 读取已缓存的 `ActionDefinition`，分别尝试改写 `api->allowMethod` 和追加 `api->ignoreOnRequest[]` | 两次均由 PHP 抛出 `Error`，后续分发仍使用原配置。有状态扩展仍按本节复用 |
| 首次访问 `FormOrders::info`，再访问 `list`、`profile` 并生成文档。另在新进程先生成文档，再发请求 | 每个进程各构建该类的运行时定义一次，得到四个接口。重复 `get` 返回同一实例，两个顺序的接口描述一致。扫描请求 DTO 的次数为 0 |
| `SearchIds` 分别用于默认 GET、默认 COOKIE 和非 HTTP 校验，交换首次访问顺序 | GET 和业务数组均成功。继承 COOKIE 的控制器扫描失败，不影响其他入口。缓存中的 `ids` 仍未指定来源，GET 生效字段与原声明共用规则和处理器（若有） |
| 第 3 节的 `X-Filter` 请求头，实际发送 `x-filter: {"token":"A","Token":"B","ids":["1","2"]}` | 两个子键分别交付 `A` 和 `B`，`ids` 交付整数列表 `[1, 2]`。文档按原键展示同级引用，缓存中的子字段仍无来源 |
| 对未指定来源的整数列表字段执行 `withSources([XML])`，配置 `XmlItem`、元素规则、字段规则和可转换的列表默认值 | 按本节全属性断言核对 `xml`、`itemGroup`、`group` 的对象身份及已转换的默认值。元素规则在绑定时仍执行。改传 `[COOKIE]` 时声明检查失败，原定义不变。将同一用例改为枚举列表，另核对 `enumClass`、`scalarType` 和缓存的枚举成员。 |
| 同一枚举列表 DTO 分别绑定 GET 和 JSON，交替提交和省略字段 | 两个入口共用规则组及已转换的默认成员，各取自己的来源。修改一次交付的列表不影响后续默认值，缺键时始终未提交 |
| 对同一可空标量配置非默认外部键、实例 `preHandler`、`treatAsMissing: [null]`、`treatAsNull: ['']`，分别继承 GET 和 JSON | 全属性断言只允许 `sources` 改变。两份定义共用原处理器，后生成的定义不改写前者。另以嵌套对象和 DTO 列表覆盖 `dtoClass` 与 `itemClass` |
| `SearchIds` 的列表显式指定 GET，方法默认 COOKIE | 只使用 GET，复用原字段定义。换为前置方法结果相同。移除字段来源后两者均因列表继承 COOKIE 被拒绝 |
| 分别声明 `#[Param(from: ParamFrom::FILE)] #[ListItems]`、`Param(from: [ParamFrom::GET, ParamFrom::DI])`、`Param(from: ParamFrom::DI, preHandler: 'trim')` | 直接构造、业务数组校验和 HTTP 扫描均在单字段检查时抛 `Annotation`。不读取来源、不执行处理器。三种声明改用普通形参也在扫描时拒绝 |
| 普通形参与 DTO 属性各声明一组同级比较，引用排列在后的字段。另将目标改成不存在的名字并放进未命中的 `else` | 前者两种模式均通过，后者均在扫描时指出当前字段、分支和错误目标，不依赖运行时输入 |
| 对普通形参和 DTO 属性 `amount` 分别声明 `GreaterThanField('amount')`、`OptionalIfFieldUnset('amount')`、`RequiredWith(['mode', 'amount'])`，其中 `mode` 已声明 | 三种声明均在扫描时抛 `Annotation`，放入未命中的分支也一样。改用 `WhenIn` 或在 `Func` 中读取当前值不受此限制 |
| 上例的 `UserDto` 作为子对象，显式声明 `from: ParamFrom::HEADER`。先校验业务数组，再扫描 HTTP 嵌套入口，交换顺序复测 | 数组按 `user.userId` 读取成功，HTTP 嵌套入口在同一路径拒绝显式来源。单独作为 HTTP 根 DTO 仍按请求头读取，三次复用同一份 `UserDto` 声明 |
| 两个协程首次取得同一控制器，在首次扫描中让出执行权，第二个协程先发布 | 允许两次构建。两次成功返回值和后续 `get` 按 `===` 比较均相同。再次访问不增加扫描次数 |
| 同样交错执行，后完成的构建在发布前抛错 | 该次调用收到原异常。先发布的定义仍可直接使用。对 DTO 声明缓存重复两种并发测试，核对返回数组内的字段对象身份 |
| 对照 `FormOrders` 四个接口的 `onRequests` | `info`、`list`、`profile` 的首项指向同一个 `checkLogin` 定义，`login` 的列表为空。调用一次 `login` 不影响后续鉴权 |
| 同一控制器的第二个接口引用未知前置方法，首次访问第一个合法接口 | 抛出 `Annotation`，没有可见的半成品接口表。再取该类仍需扫描 |
| 先扫描第 7.3 节 `Auth`，再扫描第 7.2 节 `OrderController`，随后交换顺序复测 | 对照两者的 `checkLogin`，前者仍用 Cookie 和 `session`，后者只用请求头和 `token`。两者继承的顺序均为 20，字段互不覆盖 |
| 按第 4.5 节依次扫描 `PassageInfo`、`PassageDetail`、`FormPassageDetail`、`ContentOnly`，换序重测并生成文档 | 各类的字段、来源、外部键及规则保持独立。子类重写或取消编号映射不改变父类的 `GET.passageId` 和 `Min(1)`，再次读取同一类时字段顺序不变 |
| 同一 DTO 的字段未指定来源，分别用作 GET、POST 表单、POST JSON 的根 DTO，交换扫描顺序 | 三份接口的字段分别读取 `GET`、`POST`、`JSON`，原声明仍未指定来源 |
| 同一未指定来源的 DTO 分别用作 GET action 和 `#[OnRequest]` 的根 DTO，两个顺序各测一次 | 前者成功，后者因字段和方法均无来源而失败。不能借用另一个方法的生效来源 |
| 同一 DTO 用作 GET action 及 `#[OnRequest(paramFrom: ParamFrom::COOKIE)]` 的根 DTO，各有一个未指定来源的字符串属性 | 两种扫描顺序下分别读 GET 和 COOKIE。重复请求和文档扫描结果相同，`DtoSchema` 的属性来源仍为 `null` |
| 含请求头字段的 `UserDto` 先作为根，再分别作为 `#[Param] UserDto $user` 形参、同名属性和列表元素，逆序再测 | 两个顺序下根用法均成功，嵌套和元素用法均失败。错误指向对应的字段路径 |
| 两次请求复用含无状态自定义规则的同一字段定义，第一次失败，第二次通过，另测交错执行 | 复用规则实例。每次只读取各自的校验上下文，失败信息不进入另一次调用。生成文档不触发规则 |
| 同一进程先后调用 `NameInput::validate(['name' => ' A '])`、`NameInput::validate(['name' => null])`、`NameInput::validate(['name' => ' B '])` | 交付 `'A'`、`null`、`'B'`。同一缓存字段的 `CountingTrim` 实例计数依次为 1、1、2。直接 `new NameInput(...)` 和生成文档均不增加计数 |
| 分别给自定义验证器、跳过条件、`Func`、`PreCall` 和实例方法形式的 `preHandler` 加实例计数，连续两次请求均到达同一声明 | 每个回调每次请求各执行一次时，第二次请求后同一实例累计两次。框架不因扩展有可变属性而拒绝扫描，两个请求的输入和失败信息由框架各自保存 |
| 父类 action 被两个子类继承，只有其中一个新增前置方法 | 分别生成两个控制器定义，前置列表与文档各自一致 |
| 连续访问同一类下大量不存在的 action | 复用已有接口表，不为每个未知名称保存失败记录 |
| 同一接口并发接收不同订单，前置检查结果不同 | 复用定义及其中的扩展对象。解析结果、控制器属性、错误和提交集合独立。一个请求被拒绝不改变另一个请求的前置列表 |
| 同一 action 的多个请求在首个 JSON 字段预处理时让出协程，再依次恢复并读取 Context 和金额 | 成功请求各自得到对应订单、租户和金额。失败请求按各自租户生成错误消息，均定位到 JSON 金额字段，不进入 action |

### 12.3 控制器执行入口

下例为内部调用示意。`findApi` 接受可空名称。`runClassPreCall` 和 `runMethodPreCall` 仅在回调严格返回 `false` 时中断。`arguments` 返回从下标 0 开始的参数列表，DTO 模式也只返回一个位置。

```php
abstract class AnnotationController extends Controller
{
    protected function validationMessages(): array
    {
        return [];
    }

    protected function __executeAction(?string $action): void
    {
        $schema = ControllerSchema::get(static::class);
        $definition = $schema->findApi($action);
        if ($definition === null) {
            $this->actionNotFound($action);
            return;
        }

        if (!$this->runClassPreCall($schema, $action)) {
            return;
        }
        $this->checkRequestMethod($definition->api->allowMethod);
        $this->injectProperties($schema);

        $messages = new ValidationMessage($this->validationMessages(...));
        $binder = new ArgumentBinder(new RequestInput($this->request(), $messages), $messages);
        foreach ($definition->onRequests as $method) {
            $args = $binder->arguments($method);
            if ($this->{$method->name}(...$args) === false) {
                return;
            }
        }
        if ($this->onRequest($action) === false) {
            return;
        }

        $method = $definition->method;
        $args = $binder->arguments($method);
        if (!$this->runMethodPreCall($definition)) {
            return;
        }
        $this->{$method->name}(...$args);
    }
}
```

`__hook`、异常分发和 `afterAction` 沿用 HTTP 实现。回调签名和中断顺序见第 7.4 节。传给 `ValidationMessage` 的是控制器方法的闭包，成功路径不查询消息表。

### 12.4 绑定器、规则组与 DTO

`ArgumentBinder::arguments(MethodDefinition $method): array` 只绑定即将执行的方法。一次分发共用一个 `RequestInput`，每次调用都在局部建立独立的同级字段状态。

`SomeDto::validate()` 将业务数组和消息表传给 `ArgumentBinder::validateDto()`。绑定器只持有本次消息对象和可选的 HTTP 输入。两个校验入口在 `bindDto` 汇合，递归沿用当前实例。以下为 `ArgumentBinder` 节选。

```php
public function __construct(
    private readonly ?RequestInput $requestInput,
    private readonly ValidationMessage $messages,
) {}

/** @internal */
public static function validateDto(string $class, array $data, array $messages): AbstractDto
{
    $templates = $messages === [] ? null : static fn(): array => $messages;
    $binder = new self(null, new ValidationMessage($templates));
    return $binder->bindDto($class, DtoSchema::get($class), 'validate', $data);
}

public function arguments(MethodDefinition $method): array
{
    if ($method->fields === []) {
        return [];
    }

    if ($method->dtoClass === null) {
        $arguments = [];
        foreach ($this->bindFields($method->fields, $method->name) as $field) {
            $arguments[] = $field->deliveredValue;
        }
        return $arguments;
    }

    return [$this->bindDto($method->dtoClass, $method->fields, $method->name)];
}

private function bindDto(
    string $class,
    array $fields,
    string $method,
    array|stdClass|null $input = null,
    array $sources = [],
    string $prefix = '',
): AbstractDto {
    $data = $this->bindFields($fields, $method, $input, $sources, $prefix);
    return new $class($data);
}
```

| 签名 | 绑定与交付 |
| --- | --- |
| 无参数 | 直接返回 `[]`。调用方照常执行该方法，其他方法的绑定与调用不受影响 |
| 普通形参 | 按声明顺序传参，不创建根 DTO 或根提交集合。单个嵌套对象和每个 DTO 列表元素在交付阶段分别调用 `bindDto`，各自保留提交集合。单文件、DI 和 Context 对象沿用来源提供的实例 |
| HTTP 根 DTO | 将本层全部字段状态按 PHP 属性名交给构造器，`arguments()` 返回 `[$dto]` |
| 非 HTTP 校验 | 传入业务数组，`validateDto()` 直接返回 `$dto`。各层只保留属性路径，来源始终为 `null` |

`bindFields` 按第 6.1 节返回 `array<string, FieldValue>`，包含本层所有字段，即使缺键也保留对应项。没有规则的字段仍要准备值供同级引用并完成交付检查，无需为其创建校验上下文。递归时传入当前子数据、来源列表和字段路径前缀。

#### 统一生成绑定异常

每次分发只创建一个 `Binding\ValidationMessage`，由 `RequestInput`、按需创建的 `XmlInput` 和 `ArgumentBinder` 共用。业务数组校验每次独立创建一个。它持有可选的模板提供函数，按第 6.2 节的优先级返回 `ParamValidateFail`，由调用处立即抛出。只有默认模板表 `MAP` 是静态配置。

| `ValidationMessage` 方法 | 调用约定 |
| --- | --- |
| `__construct(?Closure $templates = null)` | HTTP 传入控制器方法闭包，业务校验可用静态闭包返回本次消息表 |
| `failure(string $method, array $sources, ?string $path, string $key, ?Throwable $previous = null): ParamValidateFail` | 解析、上传、预处理、转换、结构检查和交付失败，规则名为空。调用方保留出错位置与原始异常 |
| `ruleFailure(string $method, FieldValue $state, AbstractValidator $failed): ParamValidateFail` | 按实际失败规则的 `ruleName()` 和 `errorMsg` 生成异常，显式文案直接使用 |

读取阶段失败时还没有 `FieldValue`。例如 `RequestInput` 先取得正文，再只捕获 JSON 解码本身的异常。

```php
$body = (string) $this->request->getBody();
try {
    $root = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
} catch (\JsonException $error) {
    throw $this->messages->failure($method, [ParamFrom::JSON], null, 'parse.json', $error);
}
if (!$root instanceof \stdClass) {
    throw $this->messages->failure($method, [ParamFrom::JSON], null, 'parse.json');
}
```

上传失败由 `RequestInput` 定位到实际上传键。读取 XML 时，`RequestInput` 把同一个消息对象传给 `XmlInput` 构造器，每次调用 `read` 都传当前方法名。XML 在第一次 `read` 时解析，结构错误按第 6.2 节传入 `[ParamFrom::XML]` 和对应路径。解析树可复用，不能把第一次读 XML 的方法名保存为后续字段的错误位置。正文流、容器和业务自身的异常仍按第 1.2 节处理。

#### 同层绑定的三个阶段

`prepareField` 按绑定器是否持有 `RequestInput` 区分 HTTP 和业务数组校验。只有 HTTP 根层从请求按候选来源读取。递归传入的 `[]` 是合法子层数据，不能据此回到请求根层。

| 入口 | 数据和字段路径 |
| --- | --- |
| HTTP 根层 | `$input === null`，从 `RequestInput` 按来源及外部键读取 |
| HTTP 子层 | 只读当前有效对象中按来源确定的位置（含 XML 属性及文本）。继承根字段本次的来源列表，不在子层重选来源 |
| 业务数组根层与子层 | 只读当前数据中的 PHP 属性名，路径各段使用属性名并保留下标。无命中来源，不应用 HTTP 注入值的专用转换限制 |

每层独立建立字段状态，同层的准备、规则和交付共用每个字段的 `FieldValue`。自动创建时，`bindDto` 的 `$fields` 仍取子 DTO 的完整定义，`$input` 传 `[]`，路径前缀和来源沿用当前字段。`$input === null` 仅用于读取 HTTP 根层，误传会让子字段读到请求顶层的同名键。按第 6.6 节识别的空对象保留对象形态供结构规则和递归使用，普通规则仍读取解析值 `[]`。

**来源列表的传递。** `FieldDefinition::$sources` 是声明或入口解析出的候选顺序。`FieldValue::$sources` 是本次读取用于定位的列表，递归参数 `$sources` 传递后者。`RequestInput::read()` 在第一个来源命中时立即返回。即使命中的值为 `null` 或后续匹配为缺失，也不改变该列表。解析、映射或上传当场失败时用正在读取的单个来源定位。

| 根字段的读取结果 | 传给子层及列表元素的 `sources` | `getSource()` | 默认诊断 |
| --- | --- | --- | --- |
| GET 缺键，JSON 命中 | `[JSON]` | `JSON` | 只标 JSON |
| 仅 XML，字段缺失 | `[XML]` | `XML` | 保留子字段的 XML 位置 |
| GET、JSON 都缺键 | `[GET, JSON]` | `null` | 按声明顺序列出候选，子字段用普通外部键 |
| `validate()` | `[]` | `null` | 仅有 PHP 属性路径，无 HTTP 来源 |

`FieldValue::source()` 给出与 `getSource()` 一致的单来源视图。构造默认消息时直接使用列表，不能先降为单个可空来源再向下传递。业务指定的 `errorMsg` 原样返回。

#### XML 的请求级读取

`RequestInput` 按第 3.2 节延迟创建 `XmlInput`。每次分发只保留一份 DOM，按当前方法的生效字段提取，业务回调只能取得映射后的输入。

- 用 DOM 解析完整正文。空正文直接报 `parse.xml`。禁用网络访问，不启用实体替换选项、外部 DTD 加载或 XInclude，按实际文档节点拒绝 DTD 和命名空间。不在原文中搜索关键字判定结构。
- 不修改 libxml 的错误收集模式。若解析前 `libxml_get_last_error() === false`，在 `finally` 中调用 `libxml_clear_errors()`，关闭内部收集时也清理最后一次错误。若已有错误，不清空调用方的记录。此时解析可能覆盖最后一次错误，开启收集时还可能追加记录。同一 Worker 内的协程可能共享这些状态，组件不提供隔离。调用方应在自己的解析范围内读取并清理错误、恢复模式，避免在此期间切换协程。
- 只遍历当前元素的直接子节点，按文档顺序读取文本、CDATA 和子元素，忽略注释及处理指令。用 `hasAttribute()` 区分属性不存在和空串。不得将整棵 DOM 经 JSON 往返转换或用后代节点搜索代替逐层读取。
- 第 6.1 节第 1 步，`XmlInput` 按字段声明提取字符串、对象或列表。为对象保留 `stdClass` 形态，按 XML 外部位置组织成员，例如 `amount` 对应 `{"@currency":"CNY","#text":"19.90"}`。外层列表只用 `products`，不额外包一层 `product`。提取当前字段时按第 3.5 节检查其内部节点结构，失败立即按第 6.2 节定位。此时不转换标量、不运行子字段处理器或规则，也不创建 DTO。
- `ArgumentBinder` 随后按正常顺序对当前字段执行一次预处理、匹配与绑定。子层按当前有效容器中的 XML 位置读取，处理器返回新容器后以该返回值为准。自动创建时传入完整子字段定义和空输入 `[]`，不凭空补 `#text`。元素及子字段的转换、规则和最终交付仍在第 6.1 节规定的阶段执行。

```php
private function bindFields(
    array $fields,
    string $method,
    array|stdClass|null $input = null,
    array $sources = [],
    string $prefix = '',
): array {
    $values = [];
    foreach ($fields as $name => $field) {
        $values[$name] = $this->prepareField($field, $method, $input, $sources, $prefix);
    }

    foreach ($fields as $name => $field) {
        if ($field->group === null) {
            continue;
        }
        $failed = $field->group->firstFailure(new ValidateRequest($values, $name));
        if ($failed !== null) {
            throw $this->messages->ruleFailure($method, $values[$name], $failed);
        }
    }

    foreach ($fields as $name => $field) {
        $state = $values[$name];
        $state->deliveredValue = $this->deliverField($field, $state, $method);
    }
    return $values;
}
```

`prepareField` 和 `deliverField` 分别对应第 6.1 节的步骤 1～5 和步骤 7。步骤 6 直接向 `ValidationMessage::ruleFailure` 传入失败规则。以下节选 `prepareField` 的返回部分。`$direct` 表示该值经过 HTTP 直接注入检查。枚举始终先提取底层值。默认值、直接注入值和已转换的标量或标量列表可直接复用。其余输入容器由 `FieldValue` 按需提供数组，绑定器无需预判哪些规则会读取它。

```php
$validationValue = match (true) {
    $field->enumClass !== null => $field->enumValues($preparedValue),
    $missing || $direct || $field->scalarType !== null => $preparedValue,
    $field->type === 'array' || $field->dtoClass !== null => null,
    default => $preparedValue,
};
return new FieldValue($sources, $path, $missing, $preparedValue, $validationValue);
```

| `ArgumentBinder` 私有方法 | 返回值与职责 |
| --- | --- |
| `prepareField(FieldDefinition $field, string $method, array\|stdClass\|null $input, array $sources, string $prefix): FieldValue` | 读取、预处理、空值匹配、准备当前字段，保留形态和路径 |
| `deliverField(FieldDefinition $field, FieldValue $state, string $method): mixed` | 选择自动创建、空值交付、子 DTO、列表或普通值 |
| `bindChildDto(string $class, array\|stdClass $input, string $method, array $sources, string $path): AbstractDto` | 读取子类的完整定义并调用 `bindDto`。单个子对象和列表元素共用 |
| `deliverList(FieldDefinition $field, FieldValue $state, string $method): array` | 按原下标检查元素规则与交付类型，或逐个绑定元素 DTO |

```php
private function deliverField(FieldDefinition $field, FieldValue $state, string $method): mixed
{
    if ($field->shouldAutoCreate($state->fieldMissing)) {
        return $this->bindChildDto($field->dtoClass, [], $method, $state->sources, $state->path);
    }
    if ($state->preparedValue === null) {
        if (!$field->nullable) {
            $key = $state->fieldMissing ? 'field.missing' : 'field.null';
            throw $this->messages->failure($method, $state->sources, $state->path, $key);
        }
        return null;
    }
    if ($field->dtoClass !== null) {
        return $this->bindChildDto(
            $field->dtoClass, $state->preparedValue, $method, $state->sources, $state->path,
        );
    }
    if ($field->isList) {
        return $this->deliverList($field, $state, $method);
    }
    return $field->enumClass !== null ? $state->preparedValue : $state->validationValue();
}

private function bindChildDto(
    string $class,
    array|stdClass $input,
    string $method,
    array $sources,
    string $path,
): AbstractDto {
    return $this->bindDto($class, DtoSchema::get($class), $method, $input, $sources, $path);
}
```

`deliverList` 只按第 5.2 节确定的元素声明选择以下路径。列表字段本身的规则已经执行，不因元素绑定而重跑。

- 普通列表仅在需要元素规则或交付数组时调用 `$state->validationValue()`，校验值与准备值按相同下标读取。声明元素规则时，以该项的准备值和校验值建立独立上下文，`fieldMissing` 固定为 `false`。规则通过或跳过后，仍检查有类型元素的非空要求。标量和枚举列表交付 `preparedValue`，未指定元素类型的列表交付 `validationValue()` 的结果。普通列表均复用已有数组，不逐项复制到新数组。未声明元素规则时仅在报错时拼接元素路径。
- DTO 元素到达该下标时才从 `preparedValue[$index]` 取对象数据，按第 6.6 节解释业务空数组，调用字段的 `assertObject`，再调用 `bindChildDto`，路径带下标。前一项成功才进入下一项。仅 DTO 列表需要逐项构建新的对象数组。不要在准备阶段提前遍历校验所有 DTO 元素。

两条路径沿用当前方法、来源和消息对象，首个失败立即停止。子层直接调用 `bindChildDto`，不经公共 `validate()`。例如 `items[1].product-id` 输入 `"7"` 时，子层 `$values['productId']->validationValue()` 为整数 `7`，错误路径仍使用外部键。

`FieldValue` 只记录本次绑定状态。`preparedValue` 在准备结束时确定，`validationValue()` 对内提供规则和同级引用读取的值。校验数组可以延迟生成，标量转换、枚举匹配和当前层结构检查仍在第 5 步完成。`bindFields` 仅在 `deliverField` 成功后写入一次 `deliveredValue`。DTO 构造器读取交付值和缺失标记后不保留字段状态。普通形参只取交付值。

| 字段及输入 | `preparedValue` | `validationValue()`（读取时） | `deliveredValue`（交付通过后） |
| --- | --- | --- | --- |
| `int` 收到 `'1'` | `1` | `1` | `1` |
| `OrderStatus` 收到 `'1'` | `OrderStatus::Paid` | `1` | 同一成员 |
| 状态列表收到 `['0', 1]` | `[OrderStatus::Pending, OrderStatus::Paid]` | `[0, 1]` | 准备好的成员列表 |
| 普通 `array` 收到 JSON `{}` | 空 `stdClass` | `[]` | `[]` |
| 普通 `array` 收到 JSON `[]` | `[]` | `[]` | `[]` |
| `SettingsDto` 收到 JSON `{"language":"en"}` | 保留形态的对象 | `['language' => 'en']` | 绑定后的 `SettingsDto` |
| 缺键且自动创建的 `SettingsDto` | `null` | `null` | 以空输入绑定的独立实例 |
| 可空字段显式提交 `null`，无输入策略 | `null` | `null` | `null` |
| 直接注入服务 | 服务实例 | 同一实例 | 同一实例 |

```php
/** @internal */
final class FieldValue
{
    public mixed $deliveredValue; // 交付成功后由 bindFields 写入一次

    /** @param list<ParamFrom> $sources */
    public function __construct(
        public readonly array $sources,
        public readonly string $path,
        public readonly bool $fieldMissing,
        public readonly mixed $preparedValue,
        private mixed $validationValue,
    ) {}

    public function source(): ?ParamFrom
    {
        return count($this->sources) === 1 ? $this->sources[0] : null;
    }

    public function hasSet(): bool
    {
        return !$this->fieldMissing && $this->preparedValue !== null;
    }

    public function validationValue(): mixed
    {
        if ($this->preparedValue === null) {
            return null;
        }

        return $this->validationValue ??= self::normalizeArray($this->preparedValue);
    }

    private static function normalizeArray(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        return is_array($value) ? array_map(self::normalizeArray(...), $value) : $value;
    }

    /** @return 'object'|'list'|null */
    public function containerType(): ?string
    {
        if (is_array($this->preparedValue)) {
            return array_is_list($this->preparedValue) ? 'list' : 'object';
        }
        if ($this->preparedValue instanceof \stdClass) {
            // 直接交付的服务实例始终原样保留，输入对象的校验值只能是 null 或数组。
            return $this->validationValue === $this->preparedValue ? null : 'object';
        }
        return null;
    }
}
```

**空值与未生成的数组。** `preparedValue === null` 时校验值就是 `null`，包括缺键后将要自动创建的子 DTO。准备值非空时，只有尚未数组化的输入容器会以 `null` 初始化私有校验值。首次读取将其替换为数组，后续读取直接复用。`[]`、`false`、`0` 和空串均为已有结果。私有属性允许本次实例内部写入，调用方只能通过方法读取。

**读取范围。** `isMissing()`、`hasSet()`、`containerType()` 只判断当前状态和形态，不触发递归转换。JSON `{}` 和 `{"0":"a"}`、XML 对象、处理器返回的 `stdClass` 以及第 6.6 节规定的业务空对象，在读取校验值前后均为对象。`normalizeArray` 保留键和下标，不修改共享解析树，不调用业务序列化。直接注入的服务和文件保持对象身份。

普通数组与无类型列表最迟在交付时取得数组。嵌套 DTO 和 DTO 列表始终从 `preparedValue` 递归绑定，只有实际读取校验值时才生成父层数组。父层读取遵循第 6.5 节的键名约定，不运行子层处理器或规则。每个字段只复用自己的结果，不跨字段、方法、请求或协程共享。

`ValidateRequest` 只持有本层字段表和当前 PHP 名。`value()` 按第 6.5 节定位字段后调用其 `validationValue()`。形态查询直接转发给当前字段，不读取 `deliveredValue`，不直接暴露 `preparedValue` 或字段状态。

```php
/** @return 'object'|'list'|null */
public function containerType(): ?string
{
    return $this->values[$this->name]->containerType();
}
```

#### 规则组的执行

扫描时将分支的两组子规则分别编译为 `RuleGroup`，空分支对应空组。下例 `select` 表示分支按第 6.5 节从当前上下文选择已编译的组。普通规则只返回布尔结果。组向调用者返回首个失败的具体规则，成功或跳过都返回 `null`。

```php
final readonly class RuleGroup
{
    public function __construct(public array $skipRules, public array $rules) {}

    public function firstFailure(ValidateRequest $request): ?AbstractValidator
    {
        foreach ($this->skipRules as $skip) {
            if ($skip->shouldSkip($request)) {
                return null;
            }
        }
        foreach ($this->rules as $rule) {
            if ($rule instanceof WhenIn || $rule instanceof WhenFieldIn) {
                $failed = $rule->select($request)->firstFailure($request);
                if ($failed !== null) {
                    return $failed;
                }
                continue;
            }
            if (!$rule->validate($request)) {
                return $rule;
            }
        }
        return null;
    }
}
```

子组跳过后外层从 `continue` 继续。复用第 6.5 节 `RateLimitRequest` 验收，命中分支后仍受外层 `Max(1000)` 限制。绑定器将失败结果交给 `ValidationMessage`，内置规则和分支不保存本次结果。`RuleGroup` 是内部只读类。`WhenIn` 和 `WhenFieldIn` 通过只读属性公开条件配置及编译后的 `then`、`else` 子组，供文档按原结构遍历。

#### 字段准备与恢复的职责

| 位置 | 三个入口如何复用 |
| --- | --- |
| `DtoSchema` | 提供同一份按 PHP 名索引的属性定义。直接构造无需控制器、`RequestInput` 或虚构的来源 |
| `Schema\ValueConverter` | 实现第 5.4 节的四种标量转换和基于整数、字符串的枚举转换，供普通形参、DTO 属性和 标量或枚举列表元素共用。无状态，不生成 HTTP 消息 |
| `FieldDefinition` | 单字段默认值、单值及列表元素转换、容器检查、可空性及自动创建条件。读写已扫描的公开属性。无子层遍历、绑定回调、业务规则或 HTTP 消息 |
| `ArgumentBinder` | HTTP 和 `validate()` 共用 `bindFields`。选择来源与输入约定，准备字段，调用规则，直接递归绑定并定位错误 |
| `AbstractDto` | 构造器识别已交付的 `FieldValue`，直接取值和缺失标记。业务数组走私有 `restoreField`。两个分支统一写入、登记和初始化 |

**复用的边界。** 自动创建条件、标量与枚举转换和结构约束各有一份实现。绑定器与直接恢复各自遍历子对象和列表。前者要逐层执行规则并保留错误位置，后者只恢复值，允许传入同类实例。字段定义不接受这两种遍历方式的回调。直接 `new` 无需创建绑定器、`FieldValue` 或验证上下文。

| 准备步骤 | 责任与结果 |
| --- | --- |
| 缺键或已匹配为缺失 | `prepare` 取缓存默认值或 `null`。扫描默认值时复用类型和结构检查，失败报 `Annotation`。运行时不重新转换默认值 |
| HTTP 直接注入 | `ArgumentBinder` 只对实际取到的非空 `FILE`、`DI`、`CONTEXT` 值调用 `FieldDefinition::checkDirectValue`，按第 5.4 节检查并返回兼容值，不再调用普通标量转换。缺失走上行 |
| 普通标量与列表 | `prepare` 转换标量或当前列表中的非空标量元素，保留原下标。业务校验与直接恢复的标量不受显式注入来源的限制。直接交付的服务、文件对象仍检查实例兼容性 |
| 枚举单值与列表 | `prepare` 返回成员或成员列表。`prepareField` 使用 `enumValues` 取得供规则读取的底层值，同时把准备结果存入本次 `FieldValue::$preparedValue`。默认值与同类实例走相同的取值逻辑。直接 `new` 使用准备结果本身 |
| 单个嵌套 DTO | 对 HTTP 和 `validate()`，绑定器先完成预处理和匹配。仅 `validate()` 将此位置的 `[]` 当作空 `stdClass`。随后 `prepare` 调用 `assertObject` 检查一次，保留有效容器。直接恢复的显式对象数据走 `restoreObject`，见下文 |
| DTO 列表 | `prepare` 只检查外层列表。交付时每项按单个对象处理，`validate()` 的空对象约定只作用于元素，整个 `[]` 仍为空列表 |
| 规则与递归读取 | 对象和列表的规则通过 `validationValue()` 按需读取数组，子层从 `preparedValue` 取当前对象或列表元素。禁止在规则前改写共享解析树、提前构造子对象或重复转换已准备的值 |

只在单字段的转换或结构检查处将对应错误转为 `ParamValidateFail`。子层业务代码及 `initialize()` 的异常原样传播。调用边界见第 6.2 节。

例如 `primary` 缺键时，HTTP 同级规则看到 `validationValue() === null`，交付时 `deliveredValue` 是已初始化的 `ChannelConfig`，`fieldMissing` 仍为 `true`。如果只把交付值组成普通数组，构造器就会把自动创建的 `primary` 误记为已提交。

用第 7.1 节的 `FormOrders` 验收普通形参分支。鉴权放行时，`profile` 只有前置方法调用 `bindFields`，`info` 和 `list` 各自连同前置方法调用两次。`login` 只为自身调用一次。四个接口的 `bindDto` 调用次数与提交集合创建次数均为 0。第 13 节的 `update` 只为 `OrderChange` 构造一次 DTO 并记录本层提交集合，前置拒绝时两项均为 0。

用第 9.1 节的 `calculateFreight` 验收嵌套形参。合法请求调用一次方法层 `bindFields` 和两次子层 `bindDto`，两个地址共用 `AddressDto` 的定义，各自保留提交集合。缺少 `receiver` 时外层 `Required` 先失败，两个子对象都不构造。

#### 类型转换的共用入口

`ValueConverter` 只转换非 `null` 候选值。下面列出枚举入口和布尔分支，其余三种标量按第 5.4 节实现。

```php
final class ValueConverter
{
    public static function convert(ParamType $type, mixed $value): string|int|float|bool
    {
        return match ($type) {
            ParamType::STRING => self::stringValue($value),
            ParamType::INT => self::intValue($value),
            ParamType::FLOAT => self::floatValue($value),
            ParamType::BOOL => match (is_string($value) ? strtolower($value) : $value) {
                false, 0, '0', 'false' => false,
                true, 1, '1', 'true' => true,
                default => throw new ConversionFailure('type.bool'),
            },
        };
    }

    /** @param class-string<BackedEnum> $class */
    public static function convertEnum(string $class, ParamType $type, mixed $value): BackedEnum
    {
        if ($value instanceof $class) {
            return $value;
        }
        if ($value instanceof \UnitEnum) {
            throw new ConversionFailure('type.enum');
        }
        $scalar = self::convert($type, $value);
        return $class::tryFrom($scalar) ?? throw new ConversionFailure('type.enum');
    }
}
```

`FieldScanner` 在普通形参和属性共用的扫描逻辑中识别具体枚举。确认 `enum_exists($class)` 和 `is_a($class, BackedEnum::class, true)` 后，从 `ReflectionEnum::getBackingType()` 取得 `int` 或 `string`。对 `ListItems::$type` 只在扫描时分类，见本节的字段定义表。`ParamType` 和具体枚举设置 `scalarType`，具体请求 DTO 只设置 `itemClass`，省略类型时两者均为空。字段定义缓存结果，绑定时不反射、不遍历 `cases()`，也不另建枚举缓存。

`FieldDefinition::prepareInput` 对标量或枚举单值调用一次 `convertOne`，对 `scalarType !== null` 的列表按下标调用同一方法。扫描默认值使用相同的转换逻辑。普通数组中的标量不转换，`null`、嵌套对象及 HTTP 直接注入另按前文处理。

标量和枚举转换失败均抛出内部的 `Schema\ConversionFailure`。单值失败的 `index` 为 `null`。`FieldDefinition::prepareInput` 在标量或枚举列表循环中仅包住单项转换，保留下标，不解析异常文本。

```php
/** @internal */
final class ConversionFailure extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $messageKey,
        public readonly ?int $index = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($index === null ? $messageKey : $messageKey . '[' . $index . ']', 0, $previous);
    }
}
```

```php
// FieldDefinition::prepareInput 中已检查列表结构。
foreach ($values as $index => $item) {
    if ($item === null) {
        continue;
    }
    try {
        $values[$index] = $this->convertOne($item);
    } catch (ConversionFailure $failure) {
        throw new ConversionFailure($failure->messageKey, $index, $failure);
    }
}
```

| 入口 | 整数列表 `['1', 'bad']` 的处理 |
| --- | --- |
| 声明默认值 | 扫描时抛 `Annotation`，指出属性和下标 1 |
| HTTP，外部键为 `ids` | `ParamValidateFail`，路径 `ids[1]`，保留所属方法与来源 |
| `validate()`，PHP 属性名为 `roleIds` | `ParamValidateFail`，路径 `roleIds[1]`，无 HTTP 来源 |
| 业务直接 `new`，以 `MerchantConfig` 为例 | 抛 `InvalidArgumentException`，消息为 `MerchantConfig::class . '.roleIds[1] (type.int)'`，保留原转换异常 |

`FieldScanner` 把静态默认值的转换失败包装为 `Annotation`。`ArgumentBinder` 在对应的转换调用处处理 `ConversionFailure`，仅当 `index !== null` 时追加下标，再由 `Binding\ValidationMessage` 生成 `ParamValidateFail`。两者都保留 `previous`。直接构造沿用 `InvalidArgumentException` 契约。上述两个校验入口均报 `type.int`，规则名为 `null`，本层规则调用 0 次。首项为 `'bad'` 时定位到 `[0]`。不要捕获整段递归或业务回调，`null` 元素仍按第 6.1 节处理。

#### 处理器调用边界

`ArgumentBinder` 只在已读到字段时进入下列方法。业务数组校验的 `$sources` 为 `[]`。只在处理器调用处捕获异常，后续匹配、转换和规则执行均在 `try` 之外。

```php
declare(strict_types=1);

private function preprocess(
    FieldDefinition $field,
    mixed $value,
    string $method,
    array $sources,
    string $path,
): mixed {
    $handler = $field->preHandler;
    if ($handler === null || $value === null) {
        return $value;
    }

    try {
        return $handler($value);
    } catch (\Swoole\Coroutine\CanceledException | \Swoole\Coroutine\TimeoutException | \Swoole\ExitException $e) {
        throw $e;
    } catch (\Throwable $e) {
        throw $this->messages->failure($method, $sources, $path, 'input.preHandler', previous: $e);
    }
}
```

#### 按映射定义读写 DTO

`DtoSchema::get($class)` 返回按 PHP 属性名索引的本层映射定义。普通形参与属性共用声明及结构判断，只有 DTO 使用 `writeTo` 和 `readFrom`。以下为 `FieldDefinition` 的方法约定和节选，`FieldScanner` 负责反射构建，来源检查与标量转换见前文。

| 方法 | 单字段约束 |
| --- | --- |
| `xmlKey(): string` | 属性返回 `@` 加外部键，文本返回 `#text`，其余返回原外部键。扫描查重、XML 提取、绑定和文档共用。来源选择仍由调用处负责，见第 3.4 节 |
| `prepare(mixed $value, bool $missing): mixed` | 先判断缺失。其余值按声明准备，`null` 保留到交付阶段。对象保留形态，不构造 DTO |
| `checkDirectValue(mixed $value): mixed` | 对 HTTP 直接提供的非空值检查声明类型，返回第 5.4 节约定的值 |
| `assertList(mixed $value): void` | 只允许连续列表。普通 `array` 不调用此方法 |
| `assertObject(mixed $value): void` | 允许 `stdClass` 或非列表的 PHP 数组，拒绝列表、标量、`null` 及已有 DTO。空对象按入口在调用前确定 |
| `assertItem(mixed $value): void` | 标量或枚举元素完成规则后检查交付要求，禁止向有元素类型的列表交付 `null`。无类型列表保留元素值，不重复转换 |
| `shouldAutoCreate(bool $missing): bool` | 只依据有效缺失、可空性和需构造的 DTO 类判断。直接注入对象的 `dtoClass` 为 `null` |

`name` 为 PHP 名，`key` 为按第 3.4 节确定的外部键，`FieldDefinition::$type` 为声明的 PHP 类型名（列表始终是 `array`），可空性单独记录。`dtoClass` 与 `itemClass` 分别指定需要组件构造的子类和列表元素类。扫描时设置 `isList` 表示存在 `ListItems` 声明，包含没有指定元素类型的情况。`scalarType` 保存单值或列表元素的 `ParamType`，枚举保存对应的 `INT` 或 `STRING`，另用 `enumClass` 保存目标类。`isList` 区分两种位置。枚举不设置 `dtoClass` 或 `itemClass`。

以下各行分别用普通形参和 DTO 映射属性验收。`type` 保留 PHP 声明名，`nullable` 单独记录。表中 `—` 表示 `null`，`INT`、`STRING` 为 `ParamType` 成员。请求定义的 `itemClass` 只用于递归绑定 DTO 列表。

| 声明（省略 `#[Param]`） | `isList` | `scalarType` | `enumClass` | `dtoClass` | `itemClass` |
| --- | --- | --- | --- | --- | --- |
| `int $id` | false | INT | — | — | — |
| `OrderStatus $status` | false | INT | OrderStatus | — | — |
| `?PayChannel $channel` | false | STRING | PayChannel | — | — |
| `SettingsDto $settings` | false | — | — | SettingsDto | — |
| `array $extra` | false | — | — | — | — |
| `#[ListItems] array $values` | true | — | — | — | — |
| `#[ListItems(ParamType::INT)] array $ids` | true | INT | — | — | — |
| `#[ListItems(OrderStatus::class)] array $statuses` | true | INT | OrderStatus | — | — |
| `#[ListItems(SettingsDto::class)] array $profiles` | true | — | — | — | SettingsDto |

```php
declare(strict_types=1);

final readonly class FieldDefinition
{
    public function __construct(
        public string $name,
        public string $key,
        public string $type,
        public bool $nullable,
        public bool $isList,
        public ?ParamType $scalarType = null,
        public ?string $enumClass = null,
        public ?string $dtoClass = null,
        public ?string $itemClass = null,
        public string|array|object|null $preHandler = null,
        public array $treatAsMissing = [],
        public array $treatAsNull = [],
        public bool $hasDefault = false,
        public mixed $defaultValue = null,
        public ?RuleGroup $group = null,
        public ?RuleGroup $itemGroup = null,
        public ?array $sources = null,
        public XmlAttribute|XmlText|XmlItem|null $xml = null,
    ) {
        if ($this->sources !== null) {
            $this->assertSources($this->sources);
        }
    }

    public function prepare(mixed $value, bool $missing): mixed
    {
        return $missing ? $this->defaultValue : $this->prepareInput($value);
    }

    private function convertOne(mixed $value): string|int|float|bool|BackedEnum
    {
        return $this->enumClass === null
            ? ValueConverter::convert($this->scalarType, $value)
            : ValueConverter::convertEnum($this->enumClass, $this->scalarType, $value);
    }

    // 仅枚举字段调用。准备规则输入时，列表中的 null 还要留给元素规则。
    public function enumValues(mixed $value): int|string|array|null
    {
        if (!$this->isList || $value === null) {
            return $value?->value;
        }
        return array_map(static fn(?BackedEnum $item) => $item?->value, $value);
    }

    public function shouldAutoCreate(bool $missing): bool
    {
        return $missing && !$this->nullable && $this->dtoClass !== null;
    }

    public function writeTo(AbstractDto $dto, mixed $value): void
    {
        $dto->{$this->name} = $value;
    }

    public function readFrom(AbstractDto $dto): mixed
    {
        return $dto->{$this->name};
    }
}
```

`prepareInput` 对显式 `null` 保留原值，交付时再检查可空性。`defaultValue` 保存扫描后的值，未声明时为 `null`。文档和声明检查用 `hasDefault` 区分未声明和显式默认 `null`。是否提交始终由 `$missing` 判断。

读写发生在 `FieldDefinition` 的作用域，只访问已扫描的公开业务属性。即使子类映射了 `public string $provided`，基类内部的 `private readonly array $provided` 仍独立保存提交记录。无需保留特殊属性名。`writeTo` 只赋值，正常请求中的非法输入应在到达这里之前由绑定器拒绝。

#### 构造与导出

直接恢复时，`prepare`、`assertItem` 和 `assertObject` 的类型或结构错误使用已有的 `ConversionFailure`。只在各自调用处捕获，按第 4.1 节补充当前位置并保留 `previous`。转换阶段的列表下标取自异常，逐项检查时取自当前循环。只在失败时拼接消息，不包裹子 DTO 构造、属性写入或 `initialize()`。

```php
abstract class AbstractDto implements \JsonSerializable
{
    public const FILTER_PROVIDED = 1;
    public const FILTER_NOT_NULL = 2;

    /** @var array<string, true> */
    private readonly array $provided;

    final public static function validate(array $data, array $messages = []): static
    {
        return ArgumentBinder::validateDto(static::class, $data, $messages);
    }

    final public function __construct(array $data = [])
    {
        $provided = [];
        foreach (DtoSchema::get(static::class) as $name => $field) {
            $value = $data[$name] ?? null;
            if ($value instanceof FieldValue) {
                $missing = $value->fieldMissing;
                $value = $value->deliveredValue;
            } else {
                $missing = !array_key_exists($name, $data);
                $value = $this->restoreField($field, $value, $missing);
            }

            $field->writeTo($this, $value);
            if (!$missing) {
                $provided[$name] = true;
            }
        }

        $this->provided = $provided;
        $this->initialize();
    }

    private function restoreField(FieldDefinition $field, mixed $value, bool $missing): mixed
    {
        if ($field->shouldAutoCreate($missing)) {
            $class = $field->dtoClass;
            return new $class([]);
        }
        if ($field->dtoClass !== null && !$missing && $value !== null) {
            return $this->restoreObject($field, $field->dtoClass, $value);
        }

        try {
            $value = $field->prepare($value, $missing);
        } catch (ConversionFailure $e) {
            throw $this->restoreError($field, $e->messageKey, $e->index, $e);
        }
        if ($value === null && !$field->nullable) {
            throw $this->restoreError($field, $missing ? 'field.missing' : 'field.null');
        }
        if ($value === null || !$field->isList) {
            return $value;
        }
        foreach ($value as $index => $item) {
            if ($field->itemClass !== null) {
                $value[$index] = $this->restoreObject($field, $field->itemClass, $item, $index);
            } else {
                try {
                    $field->assertItem($item);
                } catch (ConversionFailure $e) {
                    throw $this->restoreError($field, $e->messageKey, $index, $e);
                }
            }
        }
        return $value;
    }

    private function restoreObject(
        FieldDefinition $field,
        string $class,
        mixed $data,
        ?int $index = null,
    ): AbstractDto {
        if (is_object($data) && $data::class === $class) {
            return $data;
        }
        if (!is_array($data)) {
            throw $this->restoreError($field, 'type.object', $index);
        }
        if ($data !== []) {
            try {
                $field->assertObject($data);
            } catch (ConversionFailure $e) {
                throw $this->restoreError($field, $e->messageKey, $index, $e);
            }
        }
        return new $class($data);
    }

    private function restoreError(
        FieldDefinition $field,
        string $key,
        ?int $index = null,
        ?ConversionFailure $previous = null,
    ): InvalidArgumentException {
        $location = static::class . '.' . $field->name;
        if ($index !== null) {
            $location .= "[$index]";
        }
        return new InvalidArgumentException("$location ($key)", previous: $previous);
    }

    protected function initialize(): void {}

    final public function hasProvided(string $property): bool
    {
        return isset($this->provided[$property]);
    }

    /**
     * @param list<string>|null $only
     * @param list<string> $except
     */
    final public function toArray(
        int $filter = 0,
        ?array $only = null,
        array $except = [],
    ): array {
        if (($filter & ~(self::FILTER_PROVIDED | self::FILTER_NOT_NULL)) !== 0) {
            throw new \ValueError('Unknown DTO filter');
        }

        $fields = DtoSchema::get(static::class);
        if (($filter & self::FILTER_PROVIDED) !== 0) {
            $fields = array_intersect_key($fields, $this->provided);
        }
        if ($only !== null) {
            $fields = array_intersect_key($fields, array_flip($only));
        }
        if ($except !== []) {
            $fields = array_diff_key($fields, array_flip($except));
        }

        $result = [];
        foreach ($fields as $name => $field) {
            $value = $field->readFrom($this);
            if ($value === null) {
                if (($filter & self::FILTER_NOT_NULL) === 0) {
                    $result[$name] = null;
                }
                continue;
            }
            $result[$name] = match (true) {
                $field->dtoClass !== null => $value->toArray(),
                $field->enumClass !== null => $field->enumValues($value),
                $field->itemClass !== null => array_map(
                    static fn(self $item): array => $item->toArray(),
                    $value,
                ),
                default => $value,
            };
        }
        return $result;
    }

    final public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
```

`$fields` 的筛选结果只属于本次调用，不修改缓存。实例只保留提交集合和自身业务属性。框架不额外保存 `FieldValue`、原始报文副本或校验上下文。显式映射的 `RAW_POST` 仍按普通业务属性交付。

#### 用同一个 DTO 对照三个入口

```php
final class DeliveryAddress extends AbstractDto
{
    #[Param(key: 'zip_code', preHandler: 'trim', validate: [new MinLength(2)])]
    public string $zipCode = '00';
}

final class DeliveryRequest extends AbstractDto
{
    #[Param]
    public DeliveryAddress $address;
}

$checked = DeliveryRequest::validate(['address' => ['zipCode' => ' 01 ']]);
$restored = new DeliveryRequest(['address' => ['zipCode' => ' 01 ']]);
assert($checked->address->zipCode === '01');
assert($restored->address->zipCode === ' 01 ');
assert($checked->address->hasProvided('zipCode'));

$empty = new DeliveryRequest();
assert($empty->address->zipCode === '00');
assert(!$empty->hasProvided('address') && !$empty->address->hasProvided('zipCode'));
assert($empty->toArray(AbstractDto::FILTER_PROVIDED) === []);
```

HTTP 使用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]` 的 `save(DeliveryRequest $request)`。下表对同一声明验收，`address` 的提交状态在父 DTO 上查询。

| 入口与输入 | 结果 |
| --- | --- |
| HTTP `{"address":{"zip_code":" 01 "}}` | `zipCode === '01'`，父子字段都已提交。构造器消费绑定结果，`trim` 只执行一次 |
| 在 `address` 上加一个返回 `true` 的 `Func`，分别用上行 HTTP 输入和示例中的 `validate()` 输入 | 父层回调的 `value()` 分别返回 `['zip_code' => ' 01 ']` 和 `['zipCode' => ' 01 ']`。此时 `trim` 尚未执行。进入子层后各执行一次，两个入口交付的 `DeliveryAddress::$zipCode` 均为 `'01'` |
| HTTP `{}`、`validate([])`、`new DeliveryRequest()` | 都自动创建地址并交付 `'00'`，父子字段都未提交。前两者执行子字段规则，直接恢复不执行 |
| HTTP `{"address":[]}`，另用 `validate` 和 `new` 传 `['address' => []]` | HTTP 在 `address` 报 `type.object`。两个业务入口得到 `'00'`，父层已提交，子层未提交 |
| `['address' => $checked->address]` | `new` 原样复用该实例，`validate` 在 `address` 报 `type.object` |
| 三个入口均显式提交 `address = null` | 均不自动创建。两个校验入口报 `field.null`，直接构造抛 `InvalidArgumentException` |

### 12.5 文档生成与验收入口

#### 文档类与方法

| 类 | 方法签名 | 使用位置 |
| --- | --- | --- |
| `Document` | `getConfig(): Config`、`scan(): DocumentDto`、`scan2Html(): string` | 业务指定扫描路径后配置当前实例，消费文档数据或输出 HTML |
| `Config` | `setPathMap(array $pathMap)`、`setRuleDescriptions(array $templates)` | 分别控制展示路径和规则文案，项目名、服务地址和说明见下文 |
| `RequestSchema` | `build(ControllerSchema $controller, ActionDefinition $action): array` | 读取前置方法及 action 的有效字段，按 `bodySources` 选择发送方式，生成 `ApiDto::$request` |
| `RuleDescription` | `describe(?RuleGroup $group, array $fields, ?array $parentSources = null): array` | `RequestSchema` 传入当前组和同级字段定义。嵌套层另传父级来源以展示同级引用和分支，不为子字段调用 `withSources()` |
| `ResponseSchema` | `build(ApiResponse $response): array` | 逐条展开响应。内部 `resolveClass(string $class, array $path): array` 处理枚举和响应 DTO，`resolveItems(ResponseType\|string $items, array $path): array` 处理列表元素并复用类名解析 |
| `FieldFormat` | `static normalizeExamples(array\|string\|int\|float\|bool\|null $examples): array`、`static text(mixed $value): string`、`static matchValue(mixed $value): array`、`static enumCases(string $class): array` | 请求、响应字段共用示例格式，公开的匹配配置一次生成结构化值和展示文本 |
| `Bean\Example\ExampleBody` | `getContentType(): ContentType\|string\|null`、`getBody(): ?string` | 请求和响应示例复用此 Trait，生成最终头和正文 |

以下是 `Document` 处理一个已入选 action 的片段，`$requestSchema` 使用当前配置创建的 `RuleDescription`，`$reflection` 是具体控制器的反射。

```php
$request = $requestSchema->build($controller, $action);
$method = $reflection->getMethod($action->method->name);
$responses = [];
foreach ($method->getAttributes(ApiResponse::class) as $attribute) {
    $responses[] = $responseSchema->build($attribute->newInstance());
}
```

#### 扫描目录或单个文件

加载应用的自动加载器后，直接指定控制器目录，无需逐个注册控制器。以下示例相互独立。

```php
use EasySwoole\HttpAnnotation\Document\Document;

$document = new Document(EASYSWOOLE_ROOT . '/App/HttpController');
$result = $document->scan(); // DocumentDto
echo $document->scan2Html();
```

`Document::__construct(string $directory, string $controllerNameSpace = 'App\HttpController')` 的第一个参数也接受单个 PHP 文件。第二个参数是控制器根命名空间，与 HTTP 的 `namespacePrefix` 对齐。只扫描子目录时仍使用完整的根命名空间。

```php
$document = new Document(
    directory: EASYSWOOLE_ROOT . '/Application/Controller/Api/Admin',
    controllerNameSpace: 'Application\Controller',
);
$result = $document->scan();
```

1. 复用第 12.2 节的 `ControllerScanner::classes()` 发现指定目录或文件内的具体注解控制器。文档入口不再自行加载目录中的文件。
2. 仅对自身声明 `#[ApiGroup]` 的控制器调用 `ControllerSchema::get()`。按第 2 节收录该类最终生效的 `#[Api]`，无需额外遍历父类。入选控制器的声明错误直接抛出。
3. 从 `ControllerSchema::get($class)->actions` 读取每个接口的 `onRequests` 和 `method`，依次展开各方法的 `fields`，嵌套结构复用 `DtoSchema`。`RequestSchema` 只对文档可见的字段按 PHP 名定位最终方法的 `ReflectionParameter` 或所属 DTO 的 `ReflectionProperty`，按需实例化 `ParamDoc`。继承未重写时沿用原声明，重写后只读新声明。豁免方法与 `DI`、`CONTEXT` 字段不读取字段文档。无需重新解析绑定规则或计算豁免。生成文档不实例化控制器，不触发 `__hook`，也不初始化 Router。
4. 通过具体控制器的反射按 action 原名取得最终方法，分别遍历 `getAttributes(ApiResponse::class)` 与 `getAttributes(ApiExample::class)`，在文档生成时调用 `newInstance()`。用 `ResponseSchema` 展开结构，用示例自身的方法读取正文。只处理入选接口，失败时指出控制器、方法和对应的声明或字段位置，保留原始异常。

例如第 7.1 节 `FormOrders::list` 展示会话 `admin_session`、页码 `page` 和关键字 `q`，不展示 PHP 形参名 `session`、`keyword` 或控制器属性 `who`。

#### 默认路径

`Document::buildRequestPath()` 从**具体控制器**的完整类名去掉匹配的根命名空间。前缀不匹配时保留完整命名空间。随后省略末尾的 `Index` 控制器名，将剩余各段首字母转为小写，以 `/` 连接并加前导 `/`。最后追加 action 声明原名，只有小写 `index` 省略方法名并保留末尾 `/`。扫描位置和方法声明所在的父类都不参与计算。

| 相对根命名空间的控制器 | action | 默认路径 |
| --- | --- | --- |
| `Index` | `index` | `/` |
| `Passage` | `index` | `/passage/` |
| `Passage` 或 `Passage\Index` | `detail` | `/passage/detail` |
| `Admin\UserProfile` | `getInfo` | `/admin/userProfile/getInfo` |
| `Admin\UserProfile` | `Index` | `/admin/userProfile/Index` |
| `Api\Admin\User` | `info` | `/api/admin/user/info` |

默认路径是文档约定，可能重名，也可能在全局路由模式下不可访问。接口按具体控制器和 action 区分，不按路径合并。实际匹配由 HTTP 决定。

#### 用 pathMap 指定对外路径

`Config::setPathMap(array $pathMap)` 接受 `array<class-string, array<string, string>>`。第一层用具体控制器的完整类名，第二层用区分大小写的 action 声明名。每个接口只展示一个路径，有多个业务路由时选一个推荐地址。生成每项时只查一次映射。

```php
$path = $pathMap[$class][$action] ?? $this->buildRequestPath($class, $action);
```

未命中时使用默认路径。未用到的条目忽略，便于局部扫描共用一份配置。映射不会收录额外接口，也不改写 HTTP 路由、参数来源或 `ControllerSchema`。文档不反查 Router、不探测地址是否可达。

下面是独立的通道详情示例。业务在 `App\HttpController` 下分别定义控制器和 Router，省略导入。HTTP 使用默认的 `pathInfoMode: false`，保留 `.html` 后缀参与匹配。

```php
#[ApiGroup('通道详情')]
final class Passage extends AnnotationController
{
    #[Api]
    public function detail(
        #[Param(from: ParamFrom::ROUTE, key: 'id')] int $passageId,
    ): void {
        $this->writeJson(200, ['id' => $passageId]);
    }
}

final class Router implements RouterInterface
{
    public const PASSAGE_DETAIL = '/passage/detail/{id}.html';

    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get(self::PASSAGE_DETAIL, '/passage/detail');
    }
}
```

生成文档时复用同一常量即可。实际路由仍由业务注册。

```php
use App\HttpController\Passage;
use App\HttpController\Router;
use EasySwoole\HttpAnnotation\Document\Document;

$document = new Document(EASYSWOOLE_ROOT . '/App/HttpController');
$document->getConfig()->setPathMap([
    Passage::class => ['detail' => Router::PASSAGE_DETAIL],
]);
echo $document->scan2Html();
```

调试时填写 `id=123`，发送 `GET /passage/detail/123.html`。`ROUTE.id` 由 HTTP 捕获，绑定后 `$passageId` 为整数 `123`。调试器只识别简单的 `{key}`。例如第 13.1 节 Router 使用 `/orders/{id:\d+}`，文档给 `Order::detail` 和 `Order::update` 都配置 `/orders/{id}`，匹配约束仍由 Router 执行。

#### 文档结果与 HTML

`Document::scan(): DocumentDto` 返回一个只读文档 Bean。以下三个类位于 `EasySwoole\HttpAnnotation\Document\Bean`，直接用构造器接收生成结果。它们独立于请求 `AbstractDto`，不参与参数绑定、校验或提交状态记录。

```php
final readonly class DocumentDto
{
    /** @param list<GroupDto> $groups */
    public function __construct(
        public ?string $projectName,
        public ?string $host,
        public ?string $description,
        public bool $isMarkdown,
        public array $groups,
    ) {}
}

final readonly class GroupDto
{
    /** @param list<ApiDto> $apis */
    public function __construct(
        public string $controller,
        public string $groupName,
        public ?string $description,
        public bool $isMarkdown,
        public array $apis,
    ) {}
}

final readonly class ApiDto
{
    /**
     * @param array{bodyMode: string, fields: list<array>} $request
     * @param list<array{statusCode: ?int, contentType: ?string, headers: array,
     *     description: ?string, isMarkdown: bool, type: ?string,
     *     enum?: list<array{name: string, value: int|string}>,
     *     fields: list<array>, items: null|array{type: string, fields: list<array>,
     *         enum?: list<array{name: string, value: int|string}>}}> $responses
     * @param list<array{title: ?string, description: ?string, isMarkdown: bool,
     *     request: ?array, response: ?array}> $examples
     */
    public function __construct(
        public string $action,
        public string $method,
        public string $path,
        public ?string $description,
        public bool $isMarkdown,
        public bool $deprecated,
        public array $request,
        public array $responses,
        public array $examples,
    ) {}
}
```

每个入选的具体控制器对应一组，`controller` 为完整类名，`action` 为声明原名，`method` 为 HTTP 方法字符串（如 `'GET'`）。分组和接口均按列表保存，同名分组、同名方法或相同路径不会互相覆盖。没有入选控制器时 `groups` 为空列表。每次生成独立结果，不持有扫描定义、回调或可变的 `Config`。

**分组导航。** `scan()` 保留平铺列表和完整 `groupName`。仅在生成 HTML 导航时按 `.` 分层。例如 `Admin` 可有自己的接口，同时包含 `Admin.PayChannel.Wechat` 和 `Admin.PayChannel.Alipay` 两个后代。相同分组下按控制器和 action 区分接口，不能用名称或路径覆盖其他项。

**项目配置。** `Config::setProjectName(string $name)`、`setHost(string $host)` 和 `setDescription(string|Text|Markdown $description)` 分别设置项目名、调试服务地址和公共说明。未配置时对应属性为 `null`。项目说明与分组、接口说明沿用第 2.5 节的规则。`host` 只在调试时作为服务地址前缀，与 `path` 之间保留一个斜杠。未设置时按页面同源地址请求。`pathMap` 仍只决定 `path`，不写入服务地址。

`description` 为按第 2.5 节读取后的内容，未声明时为 `null`。仅 Markdown 说明的 `isMarkdown` 为 `true`。请求和响应字段沿用各自的结构化数组。

**JSON 导出。** 生成结果时将结构化数据中的框架枚举转换为文档字符串，例如 `ParamFrom::JSON` 写作 `'JSON'`。字段和规则的展示数据只保留可编码的值，不带反射对象、运行时定义、验证器实例或回调。普通比较值、默认值和字段示例值保留其数据类型。`ContentType` 和 `ResponseType` 使用枚举的 `value`，例如 `'application/json'` 和 `'bool'`。整份示例正文保留生成后的字符串或 `null`。文档 Bean 通过公开属性直接编码，无需额外的转换方法。

下例只扫描第 8 节的 `OrderController.php`。假设业务已将 GET 和 POST 的 `/orders` 分别路由到 `list` 和 `create`。

```php
use App\HttpController\OrderController;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Document\Document;

$document = new Document(EASYSWOOLE_ROOT . '/App/HttpController/OrderController.php');
$document->getConfig()->setProjectName('订单服务');
$document->getConfig()->setHost('https://api.example.com');
$document->getConfig()->setDescription(new Markdown(__DIR__ . '/docs/introduction.md'));
$document->getConfig()->setRuleDescriptions([
    'Min' => '至少为 {min}',
    'MerchantAccount' => '商户账号应为 {prefix} 加六位数字',
]);
$document->getConfig()->setPathMap([
    OrderController::class => [
        'list' => '/orders',
        'create' => '/orders',
    ],
]);

$result = $document->scan();
$json = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
foreach ($result->groups as $group) {
    foreach ($group->apis as $api) {
        echo $group->groupName, ' ', $api->method, ' ', $api->path, PHP_EOL;
    }
}
file_put_contents(__DIR__ . '/orders.html', $document->scan2Html());
```

#### 响应与示例的文档结果

`ApiDto::$responses` 和 `ApiDto::$examples` 各自为有序列表，未声明时为 `[]`。各层 `description` 和 `isMarkdown` 按前述规则处理。以下字段均是供展示和 JSON 导出的数据，不保留注解对象。

| 位置 | 内容 |
| --- | --- |
| `responses[]` | `statusCode`、`contentType`、`headers` 说明、响应描述、根 `type`、可选 `enum`、`fields` 和 `items`。没有结构声明时 `type` 为 `null`。标量及未展开的结构均用空字段列表。按第 8.1 节保留字段名、类型、可空性、说明、示例和弃用标记，列表使用 `items.type`，枚举另有 `items.enum`，对象用 `items.fields` 展开，根列表路径从 `[]` 开始 |
| `examples[]` | `title`、情景说明、`request` 和 `response`。未提供的一侧为 `null` |
| 示例的请求或响应 | 各自的说明、实际 `headers` 和 `body`。请求另有 `route`、`query`，响应另有 `statusCode`。`Content-Type` 只保存在 `headers` 中，取值顺序见第 8.2 节 |

`Document` 只在生成当前文档时读取报文。在示例的 `headers` 中查找 `Content-Type` 时忽略大小写。仅当该头缺失且 `getContentType()` 返回非 `null` 时才补入。使用 `getBody()` 取得正文。HTML 把正文作为文本展示，保留换行并转义 HTML 特殊字符，不将示例中的 HTML 当成页面标记执行。

```php
trait ExampleBody
{
    public function getContentType(): ContentType|string|null
    {
        return $this->contentType ?? static::DEFAULT_CONTENT_TYPE;
    }

    public function getBody(): ?string
    {
        return match (true) {
            $this->body === null => null,
            is_string($this->body) => $this->body,
            $this->body instanceof Text => $this->body->toString(),
            default => $this->encodeArray($this->body),
        };
    }

    protected function encodeArray(array $data): string
    {
        return match (static::DEFAULT_CONTENT_TYPE) {
            ContentType::JSON => json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR,
            ),
            ContentType::FORM_URLENCODED => http_build_query($data, '', '&'),
            default => throw new Annotation('当前示例类型不支持数组正文'),
        };
    }
}
```

`Text::toString()` 复用第 2.5 节的文本读取约定。数组编码只读取类常量，不解析传入的媒体类型。自定义格式可使用基础类直接传原文，或继承基础类重写 `encodeArray()`。无需在文档生成器中逐个识别示例子类。

#### 字段示例的统一输出

`RequestSchema` 和 `ResponseSchema` 共用 `Document\FieldFormat`。字段的 `examples` 为有序列表，每项只含 `description`、`value` 和 `text`。没有字段文档时说明为 `null`、示例为 `[]`、弃用标记为 `false`。有声明时直接传入 `$doc->examples`，不能用 `?? []` 丢失显式 `null`。

```php
final class FieldFormat
{
    public static function normalizeExamples(array|string|int|float|bool|null $examples): array
    {
        $result = [];
        foreach (is_array($examples) ? $examples : [$examples] as $key => $value) {
            $result[] = [
                'description' => is_string($key) ? $key : null,
                'value' => $value,
                'text' => self::text($value),
            ];
        }
        return $result;
    }

    /** @param class-string<BackedEnum> $class */
    public static function enumCases(string $class): array
    {
        return array_map(
            static fn(BackedEnum $case) => ['name' => $case->name, 'value' => $case->value],
            $class::cases(),
        );
    }

    /** @return array{value: mixed, text: string} */
    public static function matchValue(mixed $value): array
    {
        if ($value instanceof \BackedEnum) {
            return [
                'value' => $value->value,
                'text' => (new \ReflectionClass($value))->getShortName() . '::' . $value->name,
            ];
        }
        if (is_object($value)) {
            throw new Annotation('匹配值中的对象只支持有值枚举');
        }
        if (!is_array($value)) {
            return ['value' => $value, 'text' => self::text($value)];
        }

        $list = array_is_list($value);
        $values = $parts = [];
        foreach ($value as $key => $item) {
            $entry = self::matchValue($item);
            $values[$key] = $entry['value'];
            $parts[] = ($list ? '' : self::text((string) $key) . ': ') . $entry['text'];
        }
        $body = implode(', ', $parts);
        return ['value' => $values, 'text' => $list ? "[$body]" : '{' . $body . '}'];
    }

    public static function text(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }
}
```

**匹配配置的展示。** 对可公开的规则比较值和输入匹配值调用一次 `FieldFormat::matchValue()`。`value` 用于结构化数据，`text` 用于模板和页面。递归保留数组的键、顺序和层次。枚举直接读取底层值和成员名，不调用 `jsonSerialize()`，不从导出的 JSON 反推展示文本。仅在生成文档时处理，运行时仍使用原配置比较。

```php
$match = FieldFormat::matchValue([OrderStatus::Paid, 1, '1', 'OrderStatus::Paid']);
$match['value']; // [1, 1, '1', 'OrderStatus::Paid']
$match['text'];  // [OrderStatus::Paid, 1, "1", "OrderStatus::Paid"]
```

`examples: ['忽略更新' => null, '原样保留' => '0']` 生成以下字段数据。`ApiDto::$examples` 仍表示接口报文情景，沿用第 8.2 节的独立结构。

```json
[
  {"description":"忽略更新","value":null,"text":"null"},
  {"description":"原样保留","value":"0","text":"\"0\""}
]
```

#### 请求字段与在线调试

`RequestSchema` 按第 6.4 节从 `$action->bodySources` 确定 `bodyMode`。前置方法和 action 的字段仍分别展开，以保留各自的约束。示例中的查询串、请求头和正文不覆盖这些配置。

| 请求字段信息 | 结构化内容 |
| --- | --- |
| 标识与说明 | 外部键、按读取顺序排列的有效来源、`description`、`deprecated` 和 `examples` |
| 类型与输入处理 | PHP 类型、可空性、默认值及其存在标记、`treatAsMissing` 与 `treatAsNull` 各自的 `value` 和 `text`。只标记是否配置 `preHandler`，不输出函数名或回调 |
| 必填与校验 | 必填性及触发条件、跳过条件、普通约束与分支子组。按来源、逐层外部键及 XML 位置识别同一输入，按所属方法分别保留约束。展示路径不作为合并依据 |
| 嵌套结构 | 根 DTO 直接展开顶层属性。嵌套对象保留外部键、缺键时的自动创建行为及子字段。列表单列元素类型、元素规则或元素 DTO 的字段，保留列表自身的约束。XML 额外区分属性、文本、直接子元素及可选包装内元素名 |

`scan2Html(): string` 调用 `scan()`，将返回的 `DocumentDto` 交给模板。前端只展示结果和组织调试请求，不自行推断必填或重新解释规则。

在项目说明文件可读时，本例得到“订单管理”下的 `GET /orders` 和 `POST /orders`，调试地址均为 `https://api.example.com/orders`。创建接口读取 Markdown，`items[].quantity` 的下界说明变为“至少为 1”，字段描述和运行时错误消息保持不变。同一配置也可为第 6.5 节的 `MerchantAccount` 提供业务说明。

#### 文档数据的读取示例

下面给出一个完整的 `ApiDto` 导出值，供自定义页面和测试读取。假设 `Catalog::list` 无前置字段，唯一形参是 `#[Param(validate: [new Min(1)])] int $page`，另有 `#[ApiResponse(ResponseType::BOOL, statusCode: 200, contentType: ContentType::JSON)]`。业务仍自行写入响应。

```json
{
  "action": "list", "method": "GET", "path": "/catalog/list",
  "description": null, "isMarkdown": false, "deprecated": false,
  "request": {
    "bodyMode": "none",
    "fields": [
      {
        "method": "list", "key": "page", "sources": ["GET"],
        "description": null, "examples": [], "deprecated": false,
        "type": "int", "nullable": false, "hasDefault": false, "default": null,
        "preHandler": false, "treatAsMissing": [], "treatAsNull": [],
        "required": "required", "autoCreate": false, "xml": null,
        "skipRules": [],
        "rules": [{"name": "Min", "description": "最小值为 1", "params": {"min": 1}}],
        "fields": [], "items": null
      }
    ]
  },
  "responses": [
    {
      "statusCode": 200, "contentType": "application/json", "headers": [],
      "description": null, "isMarkdown": false, "type": "bool", "fields": [], "items": null
    }
  ],
  "examples": []
}
```

- `bodyMode` 对应第 6.4 节的正文发送方式。`none`、`form`、`multipart`、`json`、`json-raw`、`xml`、`raw` 依次表示无正文、表单、含文件字段、JSON、JSON 与原文共用、XML、仅原文。
- `request.fields` 按方法执行顺序和字段顺序展开。`method` 是所属 PHP 方法名，`key` 是外部键，`sources` 为按第 3.2 节解析后的有序候选，包含从当前方法继承的来源。嵌套对象使用 `fields`，列表的 `items` 保存元素 `type`、`skipRules`、`rules` 与 `fields`，没有元素类型时 `type` 为 `null`。`xml` 有标记时记录 `kind`（`attribute`、`text`、`item`），包装列表另有 `name`。同一输入允许多组方法约束，调试界面仍只提交一次。
- 显式声明或推断出的枚举（含根响应）使用底层 `type`，附带 `enum` 成员列表，按 `cases()` 的声明顺序输出 `name` 和 `value`。请求和响应列表将两者写在 `items` 中。请求与响应复用 `FieldFormat::enumCases`，普通字段省略 `enum`。请求枚举默认值按 `FieldDefinition::enumValues` 导出。成员表示类型允许的全集，接口的 `InArray` 等限制另列在规则中，调试按第 6.4 节发送实际填写的原始值。
- `required` 取 `required`、`optional`、`conditional` 或 `constrained`，分别对应必填、可省略、条件必填、受规则限制。自动创建单列。规则项保留 `name`、`description` 和可公开的 `params`，分支的 `then`、`else` 各含 `skipRules`、`rules`。按第 6.4 节隐藏服务端条件，不导出不可见字段名或内部比较值。
- 响应字段按 `name`、`type`、`nullable`、`description`、`examples`、`deprecated`、`fields` 和 `items` 读取。根和字段的列表外层均为 `type: array`、`fields: []`。非列表的 `items` 为 `null`。字段示例和整份报文示例仍各自读取 `examples`。

`ResponseSchema::resolveClass` 供根 `schema`、字段 `type`、PHP 类类型推断和列表元素共用。具体 `BackedEnum` 直接返回底层 `type`、`enum` 和空 `fields`，不检查 `ResponseField`。响应 DTO 按第 8.1 节展开，只沿当前分支的 `$path` 检查重复类。`resolveItems` 遇到类名时传递同一展开路径，遇到 `ResponseType` 时只接受四种标量。这里只描述一层元素，元素 DTO 内的列表字段继续按各自声明处理。

| `items` 声明 | 生成的 `items` 数据 |
| --- | --- |
| 普通数组，省略 `items` | `null`，无需调用 `resolveItems` |
| `ResponseType::INT` | `{"type":"int","fields":[]}`，其他三种标量同理，取 `ResponseType` 的 `value` |
| `PayChannel::class` | `{"type":"string","fields":[],"enum":[{"name":"Alipay","value":"alipay"},{"name":"Wechat","value":"wechat"}]}` |
| `CreateOrderResponse::class` | `type` 为 `object`，`fields` 包含 `id`、`orderNo` 两个响应字段 |

```php
foreach ($api->request['fields'] as $field) {
    echo $field['method'], ' ', implode('/', $field['sources']), ' ', $field['key'], PHP_EOL;
    foreach ($field['rules'] as $rule) {
        echo $rule['description'], PHP_EOL;
    }
}
```

对上例断言输出依次为 `list GET page`、`最小值为 1`，响应根类型是 `bool`，没有自动添加 `code`、`result` 或 `msg`。将 `Min` 的运行时错误文案改为自定义文本，以上结果保持不变。

#### 规则说明模板

`RuleDescription::MAP` 按 `ruleName()` 保存内置说明，例如 `Min` 对应“最小值为 {min}”。内置规则按默认模板的占位符确定可公开的 `params`。对内置规则，`Config::setRuleDescriptions(array $templates)` 只替换当前文档的展示文案，省略占位符仍保留对应参数，新增占位符也不扩大公开范围。自定义规则按用户配置的模板提取参数，无需实现文档接口。

只读取上述占位符引用的 `public readonly` 配置，不访问私有属性。`errorMsg`、回调和子组不作为模板参数。动态时间阈值保留声明的表达式。同级引用按第 6.4 节展示，先隐藏服务端条件再提取参数或生成说明。

字段示例沿用 `normalizeExamples()` 和 `text()`。公开的规则比较值、`treatAsMissing` 和 `treatAsNull` 使用 `matchValue()`。`params` 保留结构化值，模板插入对应的展示文本。HTML 直接使用生成的文本，避免前端把 `0.0` 显示为 `0`。

文档模板与运行时消息可以复用占位符替换逻辑，各自选择文案。验证器保持第 6.5 节的接口。生成结果不写回扫描缓存，文档层不另建请求定义缓存。验收见第 9.4 节“文档生成与调试验收”。

#### 分层验收

| 检查层级 | 输入 | 应断言的结果 |
| --- | --- | --- |
| 单元测试 | 第 5、6 节逐项正反例 | 原始值、预处理结果、解析值、提交状态、失败阶段、可空的规则名、消息键、消息和字段路径，覆盖首项和后续项转换失败 |
| Schema 单元测试 | 第 12.2 节静态类名提取和 `withSources` 的合法样本，第 12.4 节标量、枚举与列表转换 | 分别核对候选名、字段复制前后所有公开属性、`ConversionFailure` 的消息键及下标。无需 HTTP 请求 |
| Binding 消息测试 | 第 9.4 节读取失败、模板隔离及第 12.4 节的转换失败 | 同次读取与绑定共用消息配置，跨调用不共享。解析和转换错误没有规则名，规则失败保留实际规则名 |
| DTO 单元测试 | 第 4.1、9.4 节的直接构造、业务数组校验和对应 HTTP 绑定结果 | 比较值、类型、每层提交记录、规则及初始化次数、异常路径和实例复用。业务数组用例无需启动 HTTP 或容器 |
| 组件测试 | 同一字段分别声明为方法形参和 DTO 属性 | 交付类型与错误相同，DTO 额外核对导出记录 |
| 缓存与文档测试 | 第 12.2 节的顺序及并发扫描、第 9.3 节的 `FormOrders` 与 `AgentOrder` | 检查文档注解延迟实例化、报文原文与编码、未分组控制器的声明、首次成功发布、DTO 用途、请求隔离及生效字段。文档生成不调用前置方法、action 或绑定器 |
| 分发测试 | 第 9.4 节 Router 与真实 Dispatcher | 方法名、顺序、参数、异常和收尾次数，HTTP 结果与注解结果分别断言 |
| 端到端 | 第 13 节的原生请求和 Service 示例 | 路由、状态码、响应体和业务动作。只有实际输出的内容可以作为响应断言 |

## 13. 实际调用示例与预期结果

本例演示订单查询和局部更新。查询用形参，更新用 DTO。两者先检查请求头，再检查各自的业务参数。示例将待写入字段直接返回，便于核对，不连接数据库。示例令牌只用于测试。401、422 与错误正文是该业务控制器的选择，不属于注解组件的统一响应格式。

以下文件放在独立示例项目中，假定已安装实现本 RFC 的 `easyswoole/http-annotation` 5.x，并通过 Composer 将 `App\` 映射到 `app/`。第 3、7、8 节的同名示例互相独立，无需一起加载。

### 13.1 注册路由 · `app/HttpController/Router.php`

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
        $routes->get('/orders/{id:\d+}', '/order/detail');
        $routes->post('/orders/{id:\d+}', '/order/update');
    }
}
```

两个路由共用路径模板。`id` 来自路径。`\d+` 允许 `0`，业务要求正整数由 `Min(1)` 处理，以便区分路由未命中和字段校验失败。

### 13.2 更新 DTO · `app/Dto/OrderChange.php`

```php
<?php
namespace App\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\InArray;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\Optional;

final class OrderChange extends AbstractDto
{
    #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
    public int $orderId;

    #[Param(treatAsNull: [''])]
    public ?string $remark = null;

    #[Param(
        treatAsMissing: [null],
        validate: [new Optional(), new InArray([0, 1], strict: true)],
    )]
    public ?int $status = null;
}
```

`orderId` 只定位订单。`remark` 缺键时不更新，显式 `null` 或空串表示清空。`status` 的原始 `null` 表示不更新，整数 `0` 或字符串 `"0"` 表示关闭。两个字段都继承 action 的 JSON 来源。

### 13.3 控制器 · `app/HttpController/Order.php`

```php
<?php
namespace App\HttpController;

use App\Dto\OrderChange;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\OnRequest;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Exception\RequestMethodNotAllow;
use EasySwoole\HttpAnnotation\Validator\Min;

#[ApiGroup('订单查询与更新')]
final class Order extends AnnotationController
{
    #[OnRequest]
    protected function checkSession(
        #[Param(from: ParamFrom::HEADER, key: 'X-Demo-Session')]
        ?string $token = null,
    ): bool {
        if ($token === 'demo') {
            return true;
        }
        $this->writeJson(401, null, 'login required');
        return false;
    }

    #[Api]
    public function detail(
        #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
        int $orderId,
        #[Param(key: 'id')] ?int $queryId = null,
    ): void {
        $this->writeJson(200, ['id' => $orderId, 'queryId' => $queryId]);
    }

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(OrderChange $request): void
    {
        $changes = $request->toArray(
            AbstractDto::FILTER_PROVIDED,
            only: ['remark', 'status'],
        );
        $this->writeJson(200, ['id' => $request->orderId, 'changes' => $changes]);
    }

    protected function onException(\Throwable $throwable): void
    {
        if ($throwable instanceof RequestMethodNotAllow) {
            $this->response()->withStatus(405)->withHeader('Allow', 'GET, POST');
            return;
        }
        if ($throwable instanceof ParamValidateFail) {
            $this->writeJson(422, null, 'invalid input');
            return;
        }
        throw $throwable;
    }
}
```

`checkSession` 只负责放行或中断，不提前绑定订单参数。未登录时由它写入 401。示例将 `ParamValidateFail` 映射为 422，这是本控制器的业务选择。即使将来增加 `DI` 或 `CONTEXT` 参数，绑定失败仍进入同一分支。来源读取本身抛出的异常按原类型传播。

### 13.4 接入原生 Swoole · `server.php`

示例使用全局路由模式，只公开已匹配的路径。已有 HTTP 服务入口的项目可直接复用其 Dispatcher 和响应提交逻辑，省略本文件。

```php
<?php
use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;

require __DIR__ . '/vendor/autoload.php';

$dispatcher = new Dispatcher(new DispatcherConfig(
    namespacePrefix: 'App\\HttpController',
    globalMode: true,
    controllerDir: __DIR__ . '/app/HttpController',
));

$server = new Swoole\Http\Server('127.0.0.1', 9501);
$server->on('request', static function (
    Swoole\Http\Request $incoming,
    Swoole\Http\Response $outgoing,
) use ($dispatcher): void {
    try {
        $request = new Request($incoming);
        $response = new Response($outgoing);
        $dispatcher->dispatch($request, $response);
        if (!$response->__response()) {
            error_log('Response submission failed');
        }
    } catch (Throwable $error) {
        error_log((string) $error);
    }
});
$server->start();
```

每个请求独立创建 Request、Response 和控制器，复用 Dispatcher。示例在首次分发时初始化路由。只有 `dispatch()` 正常返回后才尝试一次提交。未处理异常在入口记录，不由注解层猜测响应能否重写，也不保证此时一定能发出 500。

### 13.5 请求与预期结果

完成 5.x 实现后，在示例项目执行 `php server.php`，再在另一终端发起以下请求。

```sh
base=http://127.0.0.1:9501
session='X-Demo-Session: demo'
json='Content-Type: application/json'

curl -i -H "$session" "$base/orders/42?id=9"
curl -i -H "$session" "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"remark":"","status":"0","id":99}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"status":null}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"remark":null}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"isAdmin":true}' "$base/orders/42"
curl -i -H "$json" -d '{' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"status":2}' "$base/orders/42"
curl -i -H "$session" -H "$json" -d '{"status":false}' "$base/orders/42"
curl -i -H "$session" "$base/orders/0"
curl -i -H "$session" "$base/orders/abc"
curl -i -H "$session" "$base/order/detail?id=42"
curl -I "$base/orders/42"
curl -i -X DELETE "$base/orders/42"
```

下表按命令顺序列出结果。成功响应只列 `result` 或其子字段，空的 `changes` 序列化为 `[]`。HTTP 请求只能核对状态、响应头和正文。`hasProvided()`、失败规则、路径、调用和解析次数由第 12.5 节的组件或分发测试另行断言。

| 场景 | 请求与输入 | 可观察结果 |
| --- | --- | --- |
| 同名键 | `GET /orders/42?id=9` | 200，`{"id":42,"queryId":9}`。只访问路径时 `queryId` 为 `null` |
| 显式清空与零值 | `POST /orders/42`，`{"remark":"","status":"0","id":99}` | 200，`{"id":42,"changes":{"remark":null,"status":0}}`。正文的 `id` 不参与定位或更新 |
| 提交状态 | 同一路径，`{"status":null}` 或 `{}` | 200，`changes=[]`。`hasProvided('status')` 为 `false` |
| 显式 null | 同一路径，`{"remark":null}` | 200，`changes={"remark":null}`。`hasProvided('remark')` 为 `true` |
| 声明外字段 | 同一路径，`{"isAdmin":true}` | 200，`changes=[]`，无额外写入字段 |
| 前置拒绝 | `POST /orders/42`，不带会话头，正文为 `{` | 401，`msg` 为 `login required`。不解析 JSON，不构造 DTO |
| 正文解析失败 | 同一非法正文，带有效会话头 | 422，`msg` 为 `invalid input`。不调用 `update` |
| 枚举或类型失败 | `POST /orders/42`，分别传 `{"status":2}`、`{"status":false}` | 均为 422，定位到 `JSON.status`。前者失败规则是 `InArray`，后者在转换时失败，规则名为 `null`。响应仍只显示 `invalid input` |
| 参数规则失败 | `GET /orders/0` | 路由命中，`ROUTE.id` 的 `Min(1)` 失败，返回 422 |
| 路由未命中 | `GET /orders/abc` 或 `GET /order/detail?id=42` | 全局路由模式返回 404，不创建控制器 |
| HEAD 回退 | `HEAD /orders/42` | 匹配 GET 路由，实际方法仍为 HEAD。注解拒绝，示例处理器设置 405，无正文，收尾一次 |
| 路由层拒绝 | `DELETE /orders/42` | HTTP 默认返回 405，`Allow` 包含 GET、POST，不调用控制器 |

显式清空备注并将状态设为零时，完整响应如下。

```json
{"code":200,"result":{"id":42,"changes":{"remark":null,"status":0}},"msg":null}
```

验收时另记录调用次数。正常更新只构造一个 `OrderChange`，同一层字段只转换一次。前置拒绝和正文失败都不进入 `update`，已进入 `__hook` 的请求均收尾一次。两次请求之间只共享类定义及路由配置。

### 13.6 后台登录与部分豁免

在第 13.1 节的 `Router::initialize` 中追加以下路由。后两节共用第 13.4 节的服务入口和第 13.5 节的 `base`、`json`。示例只在本地使用固定账号、会话和租户。按类名拆分文件，控制器放入 `App\HttpController`，DTO 放入 `App\Dto`，业务类放入 `App\Service`，按短名导入。

```php
$routes->post('/admin/login', '/demoAdmin/login');
$routes->get('/admin/info', '/demoAdmin/info');
$routes->post('/admin/update', '/demoAdmin/update');
$routes->post('/merchant/config', '/merchant/save');
```

复用第 7.1 节的 `HasTenant`、`TenantRequest`、`AdminBase`，第 7.3 节的 `Auth` 和第 4.3 节的 `UpdateProfileRequest`。`DemoAdmin` 声明自己的文档分组并补齐业务方法，保留继承的三个 action、前置顺序和豁免列表。

```php
final class AdminUser
{
    public function __construct(public int $adminId) {}
}

#[ApiGroup('后台管理')]
class DemoAdmin extends Auth
{
    protected function selectTenant(int $id): bool
    {
        return $id === 7;
    }

    protected function loginForTenant(int $tenantId, string $account, string $password): void
    {
        if ($account !== 'demo' || $password !== str_repeat('p', 32)) {
            $this->writeJson(401);
            return;
        }
        $this->writeJson(200, ['tenantId' => $tenantId, 'session' => str_repeat('s', 32)]);
    }

    protected function findActiveAdmin(int $tenantId, string $session): ?AdminUser
    {
        return match ($session) {
            str_repeat('s', 32) => new AdminUser(8),
            str_repeat('r', 32) => new AdminUser(9),
            default => null,
        };
    }

    protected function canAccess(AdminUser $user, string $class, string $action): bool
    {
        return $user->adminId === 8;
    }

    protected function allowAction(?string $action, ?AdminUser $user): bool { return true; }
    protected function recordAccess(?string $action, ?int $tenantId, ?int $adminId): void {}

    protected function onException(Throwable $error): void
    {
        if ($error instanceof ParamValidateFail) {
            $this->writeJson(422, null, $error->getFieldPath());
            return;
        }
        throw $error;
    }
}
```

```sh
tenant='x-tenant-id: 7'
admin='admin_session=ssssssssssssssssssssssssssssssss'
reader='admin_session=rrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrr'
curl -i -H "$tenant" -d 'account=demo&password=pppppppppppppppppppppppppppppppp' "$base/admin/login"
curl -i -H "$tenant" -b "$reader" "$base/admin/info"
curl -i -H "$tenant" -b "$reader" -H "$json" -d '{' "$base/admin/update"
curl -i -H "$tenant" -b "$admin" -H "$json" -d '{"id":8}' "$base/admin/update"
```

| 请求 | 注解前置方法及结果 |
| --- | --- |
| 登录，无会话 | 只执行 `checkTenant`。200，租户 7，返回 32 个 `s` 组成的演示会话 |
| 只读管理员查询资料 | 依次执行租户、登录检查，豁免权限检查。200，`{"tenantId":7,"adminId":9}` |
| 只读管理员更新，正文损坏 | 权限检查拒绝，403。未解析 JSON，未调用原生 `onRequest` |
| 管理员更新 | 三项检查依次通过，原生 `onRequest` 放行后绑定 DTO，200，`{"id":8}` |

### 13.7 商户配置与 Service 复用

复用第 4.1 节的 `MerchantConfig` 和 `ChannelConfig`。控制器通过 `#[Di]` 取得 Service，并从父类 `checkTenant` 保存的 `$tenantRequest` 读取租户编号。两者都不进入配置 DTO。启动示例服务前，在 `server.php` 加载 Composer 后注册 `\EasySwoole\Component\Di::getInstance()->set('merchantService', new \App\Service\MerchantService());`。示例的 `save` 返回待写入的整份配置以便核对，不连接数据库。局部更新另按第 4.4 节处理。

```php
#[ApiGroup('商户管理')]
final class Merchant extends DemoAdmin
{
    #[Di('merchantService')]
    protected MerchantService $merchantService;

    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function save(MerchantConfig $input): void
    {
        $result = $this->merchantService->save($this->tenantRequest->tenantId, $input);
        $this->writeJson(200, $result);
    }
}

final class MerchantService
{
    public function save(int $tenantId, MerchantConfig $config): array
    {
        if ($tenantId !== 7 || $config->merchantId !== 42) {
            throw new DomainException('商户不属于当前租户');
        }
        return $config->toArray(only: ['merchantId', 'remark', 'primary', 'backups', 'roleIds']);
    }
}
```

```sh
curl -i -H "$tenant" -b "$admin" -H "$json" -d '{"merchant_id":"42","tenantId":99,"remark":"  A  ","primary":{"enabled":"false"},"backups":[{"weight":"0.25"}]}' "$base/merchant/config"
curl -i -H "$tenant" -b "$admin" -H "$json" -d '{"merchant_id":42,"backups":[{"weight":-1}]}' "$base/merchant/config"
```

按第 7.4 节先注入 `merchantService`，再执行前置检查。`checkTenant` 验证请求头中的租户编号 `7` 并保存请求 DTO。第一条请求中正文的 `tenantId: 99` 被忽略，Service 收到租户编号 `7`。`$input->toArray()` 和 `$input->toArray(AbstractDto::FILTER_PROVIDED)` 均不含 `tenantId` 或服务实例。该请求返回 200，`result` 如下（属性 `weight` 的浮点默认值 `1.0` 在 HTTP 默认 JSON 编码中写为 `1`）。第二条请求中备用通道的 `enabled` 默认 `true`，命中 `WhenFieldIn`，`Min` 失败，返回 422，`msg` 为 `backups[0].weight`，不调用 `MerchantService::save`。

```json
{"merchantId":42,"remark":"A","primary":{"enabled":false,"weight":1},"backups":[{"enabled":true,"weight":0.25}],"roleIds":[1,2]}
```

从数据库恢复可信数据时可调用同一方法。下面用一行数据模拟读取，业务负责列名映射及 JSON 解码。所有入口共用的租户与商户关系检查留在 Service。

```php
$row = ['merchant_id' => '42', 'remark' => 'A', 'primary' => '{"enabled":false}',
        'backups' => '[{"weight":0.25}]'];
$config = new MerchantConfig([
    'merchantId' => $row['merchant_id'],
    'remark' => $row['remark'],
    'primary' => json_decode($row['primary'], true, flags: JSON_THROW_ON_ERROR),
    'backups' => json_decode($row['backups'], true, flags: JSON_THROW_ON_ERROR),
]);
$result = (new MerchantService())->save(7, $config);
```

这里的映射值与第一条请求相同，`roleIds` 均未提交。把数据库备注改为 `'  A  '` 时会保留两侧空格。直接构造不执行 `trim` 或验证规则。

#### 队列消费与逐行导入

同一 Service 也可接收由业务数组校验生成的 DTO。下面是独立调用示例，假设消息已解码为按 PHP 属性名组织的数组，租户编号由消费端提供。导入任务只覆盖 `rule.Min` 的提示，其他失败使用原有文案。

```php
use App\Dto\MerchantConfig;
use App\Service\MerchantService;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;

$service = new MerchantService();
$rows = [
    ['merchantId' => '42', 'remark' => '  A  ', 'primary' => ['enabled' => 'false'],
     'backups' => [['weight' => '0.25']]],
    ['merchantId' => 42, 'backups' => [['weight' => -1]]],
];
$messages = ['rule.Min' => '{field} must be at least {min}'];
$results = $errors = [];
foreach ($rows as $index => $data) {
    try {
        $config = MerchantConfig::validate($data, messages: $messages);
    } catch (ParamValidateFail $e) {
        $errors[$index] = [$e->getFieldPath(), $e->getMessageKey(), $e->getMessage()];
        continue;
    }
    $results[$index] = $service->save(7, $config);
}
```

`$results[0]` 与第一条 HTTP 请求的配置导出结果一致，`remark` 为 `'A'`。`$errors[1]` 为 `['backups[0].weight', 'rule.Min', 'backups[0].weight must be at least 0']`。第二行不调用 Service。业务保存失败与输入校验失败各自处理。

#### 整批校验后再保存

如果任一行有误就要阻止整批写入，沿用上例的 `$rows`、`$messages` 和 `$service`，将逐行校验循环替换为以下代码。导入任务用一个列表字段声明每批允许 1 至 100 条商户配置。

```php
class MerchantBatch extends AbstractDto
{
    /** @var MerchantConfig[] */
    #[Param(validate: [new MinLength(1), new MaxLength(100)])]
    #[ListItems(MerchantConfig::class)]
    public array $items;
}

$batch = MerchantBatch::validate(['items' => $rows], messages: $messages);
foreach ($batch->items as $config) {
    $service->save(7, $config);
}
```

第二行的权重 `-1` 使 `validate()` 抛出 `ParamValidateFail`，路径为 `items[1].backups[0].weight`，规则为 `rule.Min`。此时第一行也未保存。改为 `0.5` 后，两行都通过才进入保存循环。空批次和 101 条配置分别在 `items` 上触发 `MinLength` 和 `MaxLength`。保存过程需要回滚时，由业务层管理事务。

#### 直接提供 Context 字段和 DI 服务

下面的调用独立于控制器。即使原 HTTP 声明使用 Context 和 DI，业务数组也只查属性名。服务和租户由调用方提供。

```php
final class MerchantTask extends AbstractDto
{
    #[Param(from: ParamFrom::CONTEXT, key: 'tenant', validate: [new Min(1)])]
    public int $tenantId;

    #[Param(from: ParamFrom::DI, key: 'merchantService')]
    public MerchantService $service;
}

$service = new MerchantService();
$task = MerchantTask::validate(['tenantId' => '7', 'service' => $service]);
$task->tenantId;              // 7
$task->service === $service;  // true
```

## 14. 功能与验收场景索引

第 12.1 节列出类目录、主要方法和调用方，第 12.2～12.5 节依次给出扫描、控制器、绑定与恢复、文档生成的调用示例。表中数字均为本文节号，最后一列列出应核对的结果。第 13 节用于观察外部行为，执行次数、内部状态和异常对象由第 12.5 节对应层级断言。

| 功能 | 声明与实现 | 示例或输入 | 验收位置与关键结果 |
| --- | --- | --- | --- |
| 接口注册、方法限制、路由 | 2.1～2.2、2.5、12.3 | 3.3、13.1 | 9.4、13.5 区分未注册、未匹配及两种 405 |
| 普通形参、根 DTO、无参 | 2.3～2.4、12.4 | 7.1、13.2～13.3 | 9.1、9.3、12.2 根 DTO 独占签名，按位置交付，保留缺省参数位置 |
| 形参与属性的嵌套对象 | 3.3、4.4、5.1、6.1 | 2.3、4.4、7.1、9.1 | 9.1、9.3、9.4、12.4 同类型多实例、缺键自动创建、扁平误传、子层提交、鉴权与文档路径 |
| 形参与属性的列表声明 | 3.1、5.2、6.1 | 5.2、5.5、8.3 | 9.1、9.3、12.2 容器与元素分组、前置来源、元素 DTO 独立绑定及提交状态 |
| 原生 `BackedEnum` | 2.4、5.2、5.4、6.1、8.1 | 5.4、6.6 | 9.4、12.2、12.4～12.5 单值、列表、默认值、规则、成员交付与导出 |
| 来源优先级、外部键与同名字段 | 3.1～3.4、6.4 | 3.4、7.1、13.5 | 9.1、9.3、9.4、12.2 方法默认来源隔离、字段覆盖、首项命中即停止，直接构造只读属性名，按来源与层级区分同名字段和字面键 |
| 表单、上传、原文及正文复用 | 2.3、3.2～3.3、5.3、6.4 | 3.3、7.1 | 9.1、9.3、9.4 空串与空元素、表单原文保留、单文件形参与 DTO 的必填判断、上传失败中断，前置拒绝不预读正文 |
| XML 映射与业务解析 | 3.4～3.5、6.2、6.4、12.2、12.4 | 3.5、9.1 | 9.1、9.3、9.4 空节点、包装属性、列表元素、提交状态、同名位置引用、错误路径、原文复用与文档调试 |
| DTO 继承、Trait、嵌套对象及列表 | 4.1、4.5、5.1～5.2 | 4.1、8、13.7 | 9.1、9.4、12.2 最终映射、独立实例与复用边界 |
| 非 HTTP DTO 校验 | 3.4、4.1、6.1～6.2、6.6、12.4 | 13.7 逐行导入与整批校验 | 9.4、12.2 属性名取值、空对象、递归校验、对象交付、失败路径、调用级消息模板及 HTTP 缓存隔离 |
| 提交记录、清空及更新 | 4.2、6.1、6.3 | 4.3～4.4、13.5 | 9.2、9.4 缺键与显式清空分离，父层过滤不下传 |
| 三个入口的调用与职责 | 4.1、12.1、12.4 | 12.2 的 `SearchIds`、12.4 的 `DeliveryRequest` | 9.4、12.4 导出后恢复与再次校验、父层读取的子键，子层不重选来源，初始化按实例执行 |
| 默认值、预处理、转换、交付 | 2.4、5.4～5.5、6.1～6.2 | 5.5、9.1、13.7 | 9.4、12.4 按需读取、重复访问与转换次数，结构错误先于同层规则，列表按下标逐项交付及定位转换错误 |
| 规则、分支、扩展与消息 | 6.2、6.5～6.6、12.4 | 6.5、6.6、9.2 | 6.6、9.4 整数比较精度、自定义规则构造约定、来源解析及规则消息、同组互斥、跳过范围与实际失败规则 |
| 容器形态查询 | 6.5～6.6、12.4 | 6.5 的 `PreferencesController` | 6.6、9.4 空对象、数字键、默认值与元素形态，准备值、规则读取值和交付结果的区别 |
| 前置顺序、继承、豁免及外部回调 | 7.1～7.4、12.3 | 7.3～7.4、13.6 | 9.3、9.4 中断后不再绑定，进入 `__hook` 后收尾一次 |
| DI、Context、控制器共享及 Service | 2.3、3.2、5.1、7.5 | 3.3、9.2、13.6～13.7 | 9.1～9.3、13.7 注入时机、已校验租户、字段白名单和业务数组恢复 |
| 全量声明检查、缓存与并发隔离 | 12.1～12.2 | 5.5、7.1、9.3、12.2 | 12.2 静态提取与自动加载边界、无分组检查、单文件与目录、首次发布、换序扫描、配置只读、框架请求状态隔离、扩展对象跨请求复用 |
| 字段声明与 HTTP 入口检查 | 2.4、3.1～3.2、12.2 | 12.2 的 `SearchIds` | 12.2 `FieldScanner` 共用声明检查、`withSources` 全属性保留与原定义隔离、显式与继承来源、普通形参与 DTO 同级引用、失败入口隔离 |
| 字段文档与示例 | 5、6.4、8.1、12.5 | 5.5、7.1、8.3、9.1 | 9.4 原始输入与交付类型、显式空值、字段示例三项输出和弃用、继承与豁免、文档与绑定隔离 |
| 描述、响应声明与类型推断 | 2.5、5、8.1、12.5 | 8.1、8.3 | 9.4 状态码与响应头、枚举单值、普通数组、动态键对象、按权限区分的同状态码响应、标量列表、枚举列表和 DTO 列表、包装响应、继承与重写、循环截断及同层重名 |
| 请求与响应情景 | 1.2、8.2、12.5 | 8.2～8.3 | 9.4、12.2 单侧与多组示例、多值头、正文编码、原文保留及运行时缓存隔离 |
| 文档扫描、默认路径与 `pathMap` | 2.5、12.1、12.5 | 3.3、12.5、13.1、13.6～13.7 | 9.4、12.2 候选类筛选、目录与单文件收录、多级导航、项目说明和地址、继承、路径重名、实例隔离及 `ROUTE` 占位符替换与路径解码 |
| 文档 DTO、规则说明与在线调试 | 6.4、12.4、12.5 | 6.2、6.5、12.5 | 9.4 文档 DTO 与 HTML 一致，文案覆盖不改变内置规则参数或错误消息，比较值保留类型，JSON 导出、同一输入的多组约束、复用 `bodySources` 决定 `bodyMode`、正文构造与原文保留、Cookie 及字段省略 |
| HTTP 服务入口与提交 | 7.4、8 | 13.4 | 13.5 业务负责写入，服务入口统一提交 |

本阶段验收范围见第 10 节，具体排除项见第 9.5 节。
