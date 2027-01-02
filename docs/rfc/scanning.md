# 声明检查、缓存与隔离

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

运行时、主动检查与文档扫描共用声明定义。本文列出检查时机和可观察结果，缓存的发布过程见[设计说明](../../design.md#isolation)。

[检查入口与类发现](#discovery) · [声明检查时机](#checks) · [缓存与实例归属](#ownership) · [失败与调用方责任](#failures) · [验收 · 并发与缓存](#cache) · [验收 · 跨模块行为](#integration) · [项目集成边界](#business)

<a id="discovery"></a>
## 检查入口与类发现

加载应用自动加载器后，可在 CI、部署检查或 Worker 启动时主动调用 `AnnotationChecker::check(string $path): int`。默认分发仍按需扫描。以下两种调用任选其一。

```php
use EasySwoole\HttpAnnotation\AnnotationChecker;

$count = AnnotationChecker::check(EASYSWOOLE_ROOT . '/App/HttpController');
// 只检查一个文件时使用下面的调用
// $count = AnnotationChecker::check(EASYSWOOLE_ROOT . '/App/HttpController/OrderController.php');
```

`Schema\ControllerScanner::classes(string $path): iterable` 供 `AnnotationChecker` 和 `Document` 共用。目录递归遍历 PHP 文件，单文件只检查自身。路径不存在时抛 `Annotation` 并指出路径。正常请求按已选定的控制器类查 `ControllerSchema`，不扫描源码目录。

**先发现候选类名。** 对每个文件的源码使用 `PhpToken::tokenize()`。忽略空白、注释和文档注释，只接受 `class` 后的具名标识符，按当前命名空间拼接完整类名。

按候选类名触发自动加载。反射确认声明文件与当前文件一致，保留具体的注解控制器，按类原名去重。文件发现与类筛选见 [ControllerScanner](../../src/Schema/ControllerScanner.php)。

静态提取不执行源码。`is_subclass_of()` 可能触发 Composer 自动加载，候选类所在文件的顶层代码仍可能执行。扫描器不逐文件 `require_once`，不实例化控制器，也不自行解析继承链。业务应保证候选控制器可自动加载。同文件有多个类时，可通过 Composer classmap 提供映射。

`check()` 对发现的每个具体注解控制器调用 `ControllerSchema::get($class)`，检查签名、前置顺序与豁免、字段、来源、XML 映射、规则声明及引用的请求 DTO。全部通过后返回控制器数量。未声明 `#[ApiGroup]` 或没有生效 action 的控制器也各计一次。空目录和只有普通 HTTP 控制器的目录均返回 `0`。首个声明错误直接抛出，不返回部分计数，已成功发布的定义仍可复用。

检查不实例化控制器，不调用业务处理器或验证规则，不读取请求，不检查路由可达性。分组、响应、情景注解及说明文件留到文档扫描时读取。独立进程执行检查不会预热其他 Worker。

<a id="checks"></a>
## 声明检查时机

**单字段扫描。** `FieldScanner::fromParameter()` 与 `fromProperty()` 分别读取形参和属性的类型、名称、默认值及注解，内部 `build` 共用[形参默认值](controller.md#defaults)、[XML 映射](sources.md#xml)和[字段声明](binding.md#attributes)的检查。它调用 `RuleGroup` 编译规则，用与实际输入相同的转换逻辑准备静态默认值，返回 `FieldDefinition`。不保留反射对象，不调用处理器或执行规则。

**同级引用在本层字段收齐后检查。** `DtoSchema` 对最终映射属性、`ControllerSchema` 对普通形参分别向 `RuleGroup` 提供当前字段名和本层 PHP 字段名集合。检查覆盖两侧分支，任何目标都必须存在且不能是当前字段自身。`ListItems::$validate` 没有可引用的同级字段。根 DTO 用于某个 HTTP 方法时沿用已检查的引用，不按外部键重新检查。

**控制器按两个步骤扫描。**

1. **按具体控制器。** 检查保留名及注解组合，收集最终注册的 action，逐层检查前置方法声明及重写。每个生效前置方法只建立一份 `MethodDefinition`，按[前置方法继承](controller.md#inheritance)排序一次。两种方法都在建立定义时独立解析顶层来源。
2. **按 action。** 检查 `ignoreOnRequest` 并按原顺序保留未豁免的方法引用。汇总 `bodySources`，按[来源优先级](sources.md#priority)检查 HTTP 方法和正文冲突，通过后生成 `ActionDefinition`。

**扫描异常定位。** 若 `Annotation` 消息以当前控制器完整类名和 `::` 开头，直接传播该异常。父类声明和 DTO 字段错误仍在外层注明当前控制器，并通过 `getPrevious()` 保留原异常。例如本类声明显示 `Order::create.price`，子类继承该方法时显示 `ChildOrder: Order::create.price`。形参缺少配套的 `Param`、使用引用或变长参数时也须指出具体声明。字段继承方法默认来源后发生冲突，错误定位到使用它的方法和字段，保留原异常。例如 根 DTO 形参 `#[Param] Search $request` 的列表字段 `ids` 在 `Orders::read` 继承 `COOKIE` 时，报告 `Orders::read.request.ids: Invalid list source COOKIE`。

**来源只规范化一次。** `FieldScanner::param()` 读取每个形参或属性的 `Param`。`ControllerSchema::defaultSources()` 处理方法 `paramFrom` 和根 DTO 形参的 `from`，`FieldScanner` 处理实际字段的 `from`。两处都用 `ParamFrom::normalize()`，未指定时保留 `null`。

**补齐顶层字段来源。** 仅为没有显式来源的字段调用 `withSources()`。根 DTO 形参的默认来源只作用于自己的属性，优先于方法默认来源。新定义复用已准备的默认值、规则组和处理器，仍须通过来源检查。`DtoSchema` 的缓存和其他形参已解析的定义保持不变。

**正文来源只分析一次。** `ControllerSchema` 先按执行顺序遍历生效前置方法的顶层字段，再遍历 action 的顶层字段，保留首次出现的正文来源。结果仅用于组合检查和文档生成，不改变单字段候选顺序，不触发请求读取。

例如前置方法读 `RAW_POST`，action 两个字段分别读 `[GET, JSON]` 和 `JSON`。生效定义保存 `[RAW_POST, JSON]`，文档选择 `json-raw`。若此接口豁免该前置方法，结果为 `[JSON]` 和 `json`。发送方式按集合判断，不依赖出现顺序。

| 时机 | 检查内容 |
| --- | --- |
| `DtoSchema` 首次读取 DTO | 检查 DTO 类及属性，按[DTO 继承](dto.md#inheritance)收集最终映射字段，逐个调用 `FieldScanner::fromProperty()`。检查本层引用，沿嵌套 DTO 和 列表元素 DTO 当前路径检查循环，退出后移出路径。兄弟字段可复用同一 DTO |
| `new SomeDto($data)`、`SomeDto::validate($data)` | 直接读取 `DtoSchema`，保留显式来源与单字段声明检查。按属性名取值，不读取请求，不做 HTTP 默认来源解析、外部键查重、请求体冲突或嵌套位置检查。直接构造按[DTO 构造](dto.md#construction)恢复，只有 `validate()` 执行预处理、空值匹配及规则 |
| `ControllerSchema` 构建方法 | 按[方法签名](controller.md#signature)逐个检查 `Param`。在补字段名之前，若 DTO 形参的 `key === null`，由 `DtoSchema` 取得属性并解析其来源，构建 `RootDtoDefinition`。其余形参经 `FieldScanner::fromParameter()` 生成字段。`MethodDefinition::$parameters` 保留签名顺序，`$fields` 只含一起校验的普通形参。`requestFields()` 展开所有顶层字段，供[外部键查重](sources.md#keys)和正文来源汇总使用 |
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
    public function search(#[Param] SearchIds $request): void
    {
        $this->writeJson(200, $request->ids);
    }
}

$data = ['ids' => ['1', '2']];
$input = SearchIds::validate($data);
$restored = new SearchIds($data);
```

向 `search` 发送查询串 `ids[]=1&ids[]=2`，方法收到的 `$request->ids`、业务校验的 `$input->ids` 和直接恢复的 `$restored->ids` 均为 `[1, 2]`。若仅将接口改为 `#[Api(paramFrom: ParamFrom::COOKIE)]`，列表继承了不允许的来源，只有该 HTTP 用法扫描失败。若在列表字段的 `Param` 上显式指定 `from: ParamFrom::COOKIE`，则字段声明本身非法，三个入口都会在读取定义时抛出 `Annotation`。

**内部调用示例。** 沿用上面的 `SearchController`。在 HTTP 分发内给定查询串为 `ids[]=1&ids[]=2` 的 `Request $request`，以下代码演示已注册接口从扫描到绑定的过程。完整的方法检查和前置顺序见[分发流程](../../design.md#controller)。

```php
$schema = ControllerSchema::get(SearchController::class);
$action = $schema->findApi('search');
$method = $action->method;
$declared = DtoSchema::get(SearchIds::class)['ids'];
$effective = $method->parameters['request']->fields['ids'];

assert($declared->sources === null);
assert($effective->sources === [ParamFrom::GET]);

assert($action->bodySources === []);
$binder = new ArgumentBinder(new RequestInput($request));
[$dto] = $binder->arguments($method);
assert($dto instanceof SearchIds && $dto->ids === [1, 2]);
assert($dto->hasProvided('ids'));
```

若签名改成 `search(#[Param] #[ListItems(type: ParamType::INT)] array $ids)`，同一调用返回 `[[1, 2]]`，字段直接取自 `$method->fields['ids']`。`#[OnRequest]` 直接复用 `arguments()`，按该方法自己的字段表取值。

请求 URL、字段值和校验结果都不作为缓存键。HTTP 的 `Dispatcher::initialize()` 负责目录索引及路由，不能据此认定全部注解已经扫描。

<a id="ownership"></a>
## 缓存与实例归属

每个 Worker 进程在首次访问某个具体控制器时扫描该类的全部运行时声明。声明检查或文档生成也可以先触发扫描。同一进程后续查同一类直接使用已发布的接口表。独立文档进程按相同规则自行建立定义，Worker 重启后按需重建。无需跨进程同步、过期时间或额外的缓存管理器。

**首次成功发布后复用。** `scan` 在局部完成构建，返回后再检查缓存并写入。若扫描期间发生协程切换，多个协程可以同时构建。最先成功发布的定义保留，其他成功完成构建的调用也返回该定义。`DtoSchema` 对本层字段声明采用同一约定。无需协程锁或等待队列。扫描抛错时向本次调用方传播异常，不写入失败结果，也不清除其他协程已发布的定义。

所有接口的运行时声明都通过检查后才写入该类的缓存。任一接口的运行时声明错误会使本次整类扫描失败，即使首次请求访问的是另一个接口。缓存命中后，绑定器直接读取方法定义，无需重新反射形参、实例化注解、分类规则、排序或过滤豁免。扫描时，根 DTO、嵌套对象和列表元素 DTO 共用 `DtoSchema`，按[DTO](dto.md#fields)递归展开。

### 配置和请求状态

| 数据 | 产生时机与持有者 | 复用范围与禁止项 |
| --- | --- | --- |
| 控制器反射 | `ControllerScanner`、`ControllerSchema` 和 `Document` 通过 HTTP 的 `ReflectionCache` 读取 | 按已加载类的声明名复用反射，不用路由字符串或用户提供的类名作为键 |
| 控制器定义 | `ControllerSchema` 首次扫描具体控制器，或由声明检查、文档生成提前触发 | 类级缓存。只在完整检查成功后发布，按原名查 action。不同子类分别计算，未命中不新增键 |
| 文档专用声明 | 生成文档时按需实例化 `ApiGroup`、`ParamDoc`、`ApiResponse`、`ApiExample` 和 `ResponseField` | HTTP 分发和 `AnnotationChecker` 不实例化这些注解。示例对象、文件内容及格式化结果不写入运行时定义缓存，PHP 类自身的注解元数据仍随类加载 |
| DTO 声明 | `DtoSchema` 首次扫描时反射具体类的本层映射属性 | 只缓存已检查的字段定义。入口来源、嵌套用途、展开路径和外部错误路径不回写 |
| 生效字段与规则组 | `MethodDefinition` 保存生效字段，字段持有已分类的规则组和规则实例 | 框架不把本次输入、跳过结果或失败原因写回定义。内置动态时间规则只保存阈值表达式 |
| 预处理和消息 | `FieldDefinition` 缓存已检查的处理器。失败时 `ParamValidateFail` 记录位置、原因和规则配置 | 调用方捕获后按需选择语言，消息表和格式化结果不写入定义 |
| `RequestInput` 和 `ArgumentBinder` | HTTP 方法检查通过后为本次分发创建 | 前置方法与 action 绑定期间按需复用 JSON 和 XML 解析结果。action 参数绑定完成后、方法级 `PreCall` 前释放绑定器，解析结果不进入定义缓存 |
| `FieldValue` 和提交集合 | `FieldValue` 及其数组视图只属于当前方法本次绑定或一次业务数组校验。DTO 构造器按[DTO 构造](dto.md#construction)登记本层提交键 | 每个 DTO 独立持有私有集合。已有子实例被复用时保留它自己的记录 |

生成请求和响应字段文档时，`RequestSchema` 和 `ResponseSchema` 按需反射 DTO。规则校验失败时，`ParamValidateFail` 按需反射失败规则的公开配置。这些临时反射对象不写入 HTTP 的 `ReflectionCache`。

前置方法返回后，框架不再保留该次调用的临时实参。业务主动保存到控制器实例属性的对象仍可使用。见[参数生命周期测试](../../tests/Binding/ArgumentLifetimeTest.php)。

### 常驻 Worker 中的扩展对象

**同一 Worker 内，复用同一份缓存定义的请求和协程会共享其中的验证器、跳过条件以及 `Func`、`PreCall`、`preHandler` 引用的对象。** 同一进程内的非 HTTP 校验也可能复用 DTO 字段上的规则和预处理器。不同声明即便使用同一个类，也不保证得到同一个对象。不同 Worker 的进程内状态各自独立，重启后重新建立。

框架允许扩展有状态，不检查对象内部属性，不按请求克隆、重建、加锁或重置。`ActionDefinition` 及其持有的 `Api` 均只读，禁止改写 `allowMethod` 或向 `ignoreOnRequest` 追加元素。`readonly` 不冻结被引用对象的内部状态。框架和文档生成器按只读方式使用已发布的字段定义和规则配置，扩展自身的业务状态由开发者管理。

- 需要跨请求复用的计数或缓存可以保留在实例中。开发者负责并发访问、数据隔离和过期清理，尤其要考虑协程让出后其他请求可能已修改同一对象。
- 当前用户、租户、请求、DTO 和校验上下文等请求级数据建议放在本次调用的局部变量或控制器实例属性中。若由扩展长期持有，可能导致跨请求污染和内存占用增长。请求结束不会自动清空扩展属性。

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

<a id="failures"></a>
## 失败与调用方责任

框架只执行显式声明的来源、默认值、输入处理、类型转换和规则。**运行时声明错误在扫描时报告，仅用于文档的结构和资源在生成文档时检查。参数绑定失败统一抛出 `ParamValidateFail`，来源自身抛出的异常原样传播。** 调用方负责 PHP 调用、回调签名、服务配置和资源状态。

| 场景 | 输入或调用 | 组件行为 | 调用方责任 |
| --- | --- | --- | --- |
| 错误声明 | 形参缺少 `#[Param]`、互斥来源、未知同级引用 | 可由扫描识别的契约错误抛 `Annotation`，指出声明位置，失败的定义不进入缓存 | 修正声明。PHP 本身拒绝的语法、签名、属性实参由 PHP 报错 |
| 外部参数 | `int $page = 1` 缺键、传 `"abc"`、传 `null` | 缺键补 1，后两者在没有额外输入处理时抛 `ParamValidateFail`。不转成 0、不采用默认值 | 选择是否声明 `treatAsMissing`、`treatAsNull` 和业务规则 |
| 额外输入 | 请求多传未声明的 `isAdmin` 或 `tenantId` | 只绑定声明的来源和字段，未映射键不进入 DTO 或形参。原始请求保持可读 | 鉴权、字段写入白名单及原文签名范围 |
| 解析失败 | JSON 或 XML 损坏、单文件收到数组、上传中断 | 读取到该来源时按参数错误拒绝，不尝试其他格式，不跳过失败节点 | 决定面向客户端的错误内容和状态码 |
| 字段预处理失败 | `preHandler` 参数类型不匹配、内部抛错或违反返回类型 | 在当前字段抛 `ParamValidateFail`，保留异常链。协程取消、超时及退出等控制流程按[绑定顺序](binding.md#order)原样传播 | 选择能处理预期输入的函数，保证不修改共享输入，按需记录原始异常 |
| 依赖或业务失败 | 服务工厂、`initialize()`、前置回调或自定义规则抛出异常 | 保留异常，按调用位置传播，不当作缺键或校验通过，不重试。`Func` 返回 `false` 才表示该规则校验失败 | 保证服务存在、类型正确、回调可调用并处理业务异常 |
| 有状态扩展 | 验证器、跳过条件、`Func`、`PreCall` 或 `preHandler` 持有可变状态 | 同一缓存定义复用其中的对象，框架不按请求克隆、重置或加锁 | 开发者负责隔离请求数据、处理并发访问和释放引用，见[声明检查](#discovery) |
| 非 HTTP 校验 | `SomeDto::validate($data)` | 按属性名执行[字段绑定](binding.md#order)的输入处理和校验，失败抛 `ParamValidateFail`，不执行控制器流程 | 解码报文、映射字段、核验身份并执行授权 |
| 直接调用 | 绕过 Dispatcher 调用控制器方法，或用 `new SomeDto($data)` 恢复业务数据 | 不触发 HTTP 绑定和校验。构造 DTO 时仍按[DTO 构造](dto.md#construction)转换类型、恢复嵌套结构并初始化 | 传入按 PHP 属性名组织的业务数据。不同入口都须满足的业务约束和授权由业务层检查 |
| 响应与资源 | 回调已写响应仍放行、流已关闭、文件已保存、跨协程共享对象 | 不探测业务意图，不回滚、重建、重复提交或自动关闭调用方资源 | 选择单一输出方，写入后按需中断，管理对象生命周期 |

注解层不修改应用的错误报告配置，不接管应用的错误处理器。仅在 [`Regex` 构造检查](validation.md#configuration)中使用 `@preg_match($pattern, '')` 局部抑制 PHP 警告。返回 `0` 或 `1` 均通过检查，返回 `false` 时抛出 `Annotation`。应用自定义的错误处理器仍可能收到警告，组件不干预其处理方式。

请求参数校验和业务执行期间不使用 `@` 隐藏错误。除已定义的参数解析、预处理、校验和声明错误外，不把 PHP、HTTP 或业务异常统一包装成客户端参数错误。在 `__hook` 内发生的错误遵循[执行顺序](controller.md#dispatch)。在命令行生成文档或手动预扫描时，错误直接抛给调用方。

<a id="cache"></a>
## 验收 · 并发与缓存

用扫描次数、对象身份和方法调用记录验证以下场景。每行独立运行，首次访问指该进程尚未缓存目标类。除并发用例外按顺序执行。比较合法和非法入口时使用不同的具体控制器，避免同一控制器整类扫描失败影响对照。

| 输入或操作 | 预期行为 |
| --- | --- |
| 分别检查空目录、只有普通 HTTP 控制器的目录和不存在的目录 | 前两者均返回 `0`，最后一项抛 `Annotation` 并指出路径 |
| 同一目录依次加入普通控制器、抽象注解控制器、未分组的具体控制器、已分组但没有生效 action 的控制器和已分组且有生效 action 的控制器 | 每加入一个文件后检查目录，依次返回 `0`、`0`、`1`、`2`、`3`。随后再次检查仍返回 `3`，命中定义缓存的控制器照常计数。文档只收录最后一个控制器 |
| 目录包含一个已分组的合法控制器和一个未分组的控制器，后者的 `#[Api]` 方法缺少参数注解或规则引用不存在的字段 | `Document::scan()` 得到一个分组。`AnnotationChecker::check($dir)` 指出后者的错误。单独检查前者的 PHP 文件时返回 `1` |
| 仅含注释、字符串中的 `class Fake`、`Foo::class`、匿名类和顶层计数语句的文件 | 候选名为空，不触发候选类自动加载，计数不变。目录和单文件入口都验证 |
| 通过 classmap 加载同一文件内的普通类、抽象控制器和两个具体注解控制器，仅一个带 `ApiGroup` | 静态提取四个完整类名，不执行文件。筛选时允许自动加载执行顶层代码。`classes()` 只返回两个具体控制器，`check()` 返回 `2`，文档只收录已分组的一个 |
| 分别扫描分号式命名空间、多个括号式命名空间和 `namespace { ... }`，在 `class` 与类名间加入注释 | 按声明顺序取得完整类名，保留大小写，全局命名空间不沿用前一段前缀。忽略接口、Trait 和枚举 |
| 对合法目录先执行 `check` 再分发，同一进程另测说明文件缺失或响应类无映射属性 | 运行时声明检查通过，首次请求复用已发布的定义。检查期间构造控制器、执行规则和调用前置方法的次数均为 0。两种文档错误仅在生成对应文档时报告 |
| 在已分组接口的 `ApiExample` 中使用带构造计数的 `RequestExample` 子类和文件正文，依次执行 `check`、分发、两次 `scan()`，两次间修改文件 | 前两步实例化次数为 0，不读文件。两次文档各创建一次示例，各自保留当时的内容。已发布的运行时定义保持同一实例 |
| 同一控制器两个 POST 接口分别保留和豁免读取 `RAW_POST` 的前置方法，均读取多个 JSON 字段 | 按本节示例核对 `bodySources` 和文档 `bodyMode`。先后生成两份文档，扫描结果不变，均未解析正文。另测 `POST` 与 `FILE` 得到 `multipart`，只有查询串和请求头时得到 `none` |
| 读取已缓存的 `ActionDefinition`，分别尝试改写 `api->allowMethod` 和追加 `api->ignoreOnRequest[]` | 两次均由 PHP 抛出 `Error`，后续分发仍使用原配置。有状态扩展仍按本节复用 |
| 首次访问 `FormOrders::info`，再访问 `list`、`profile` 并生成文档。另在新进程先生成文档，再发请求 | 每个进程各构建该类的运行时定义一次，得到四个接口。重复 `get` 返回同一实例，两个顺序的接口描述一致。扫描请求 DTO 的次数为 0 |
| `SearchIds` 分别用于默认 GET、默认 COOKIE 和非 HTTP 校验，交换首次访问顺序 | GET 和业务数组均成功。继承 COOKIE 的控制器扫描失败，不影响其他入口。缓存中的 `ids` 仍未指定来源，GET 生效字段与原声明共用规则和处理器（若有） |
| [请求来源](sources.md#defaults)的 `X-Filter` 请求头，实际发送 `x-filter: {"token":"A","Token":"B","ids":["1","2"]}` | 两个子键分别交付 `A` 和 `B`，`ids` 交付整数列表 `[1, 2]`。文档按原键展示同级引用，缓存中的子字段仍无来源 |
| 对未指定来源的整数列表字段执行 `withSources([XML])`，配置 `XmlItem`、元素规则、字段规则和可转换的列表默认值 | 按本节全属性断言核对 `xml`、`itemGroup`、`group` 的对象身份及已转换的默认值。元素规则在绑定时仍执行。改传 `[COOKIE]` 时声明检查失败，原定义不变。将同一用例改为枚举列表，另核对 `enumClass`、`scalarType` 和缓存的枚举成员。 |
| 同一枚举列表 DTO 分别绑定 GET 和 JSON，交替提交和省略字段 | 两个入口共用规则组及已转换的默认成员，各取自己的来源。修改一次交付的列表不影响后续默认值，缺键时始终未提交 |
| 对同一可空标量配置非默认外部键、实例 `preHandler`、`treatAsMissing: [null]`、`treatAsNull: ['']`，分别继承 GET 和 JSON | 全属性断言只允许 `sources` 改变。两份定义共用原处理器，后生成的定义不改写前者。另以嵌套对象和 DTO 列表覆盖 `dtoClass` 与 `itemClass` |
| `SearchIds` 的列表显式指定 GET，方法默认 COOKIE | 只使用 GET，复用原字段定义。换为前置方法结果相同。移除字段来源后两者均因列表继承 COOKIE 被拒绝 |
| 分别声明 `#[Param(from: ParamFrom::FILE)] #[ListItems]`、`Param(from: [ParamFrom::GET, ParamFrom::ROUTE])`、`Param(from: ParamFrom::RAW_POST, preHandler: 'trim')` | 直接构造、业务数组校验和 HTTP 扫描均在单字段检查时抛 `Annotation`。不读取来源、不执行处理器。三种声明改用普通形参也在扫描时拒绝 |
| 普通形参与 DTO 属性各声明一组同级比较，引用排列在后的字段。另将目标改成不存在的名字并放进未命中的 `else` | 前者两种声明均通过，后者均在扫描时指出当前字段、分支和错误目标，不依赖运行时输入 |
| 对普通形参和 DTO 属性 `amount` 分别声明 `GreaterThanField('amount')`、`OptionalIfFieldUnset('amount')`、`RequiredWith(['mode', 'amount'])`，其中 `mode` 已声明 | 三种声明均在扫描时抛 `Annotation`，放入未命中的分支也一样。改用 `WhenIn` 或在 `Func` 中读取当前值不受此限制 |
| 上例的 `UserDto` 作为子对象，显式声明 `from: ParamFrom::HEADER`。先校验业务数组，再扫描 HTTP 嵌套入口，交换顺序复测 | 数组按 `user.userId` 读取成功，HTTP 嵌套入口在同一路径拒绝显式来源。单独作为 HTTP 根 DTO 仍按请求头读取，三次复用同一份 `UserDto` 声明 |
| 两个协程首次取得同一控制器，在首次扫描中让出执行权，第二个协程先发布 | 允许两次构建。两次成功返回值和后续 `get` 按 `===` 比较均相同。再次访问不增加扫描次数 |
| 同样交错执行，后完成的构建在发布前抛错 | 该次调用收到原异常。先发布的定义仍可直接使用。对 DTO 声明缓存重复两种并发测试，核对返回数组内的字段对象身份 |
| 对照 `FormOrders` 四个接口的 `onRequests` | `info`、`list`、`profile` 的首项指向同一个 `checkLogin` 定义，`login` 的列表为空。调用一次 `login` 不影响后续鉴权 |
| 同一控制器的第二个接口引用未知前置方法，首次访问第一个合法接口 | 抛出 `Annotation`，没有可见的半成品接口表。再取该类仍需扫描 |
| 先扫描[接口豁免](controller.md#exemptions) `Auth`，再扫描[前置方法继承](controller.md#inheritance) `OrderController`，随后交换顺序复测 | 对照两者的 `checkLogin`，前者仍用 Cookie 和 `session`，后者只用请求头和 `token`。两者继承的顺序均为 20，字段互不覆盖 |
| 按[DTO 继承](dto.md#inheritance)依次扫描 `PassageInfo`、`PassageDetail`、`FormPassageDetail`、`ContentOnly`，换序重测并生成文档 | 各类的字段、来源、外部键及规则保持独立。子类重写或取消编号映射不改变父类的 `GET.passageId` 和 `Min(1)`，再次读取同一类时字段顺序不变 |
| 同一 DTO 的字段未指定来源，分别用作 GET、POST 表单、POST JSON 的根 DTO，交换扫描顺序 | 三份接口的字段分别读取 `GET`、`POST`、`JSON`，原声明仍未指定来源 |
| 同一未指定来源的 DTO 分别用作 GET action 和 `#[OnRequest]` 的根 DTO，两个顺序各测一次 | 前者成功，后者因字段和方法均无来源而失败。不能借用另一个方法的生效来源 |
| 同一 DTO 用作 GET action 及 `#[OnRequest(paramFrom: ParamFrom::COOKIE)]` 的根 DTO，各有一个未指定来源的字符串属性 | 两种扫描顺序下分别读 GET 和 COOKIE。重复请求和文档扫描结果相同，`DtoSchema` 的属性来源仍为 `null` |
| 含请求头字段的 `UserDto` 先作为根，再分别作为 `#[Param(key: 'user')] UserDto $user` 形参、同名属性和列表元素，逆序再测 | 两个顺序下根用法均成功，嵌套和元素用法均失败。错误指向对应的字段路径 |
| 两次请求复用含无状态自定义规则的同一字段定义，第一次失败，第二次通过，另测交错执行 | 复用规则实例。每次只读取各自的校验上下文，失败信息不进入另一次调用。生成文档不触发规则 |
| 同一进程先后调用 `NameInput::validate(['name' => ' A '])`、`NameInput::validate(['name' => null])`、`NameInput::validate(['name' => ' B '])` | 交付 `'A'`、`null`、`'B'`。同一缓存字段的 `CountingTrim` 实例计数依次为 1、1、2。直接 `new NameInput(...)` 和生成文档均不增加计数 |
| 分别给自定义验证器、跳过条件、`Func`、`PreCall` 和实例方法形式的 `preHandler` 加实例计数，连续两次请求均到达同一声明 | 每个回调每次请求各执行一次时，第二次请求后同一实例累计两次。框架不因扩展有可变属性而拒绝扫描，两个请求的输入和失败信息由框架各自保存 |
| 父类 action 被两个子类继承，只有其中一个新增前置方法 | 分别生成两个控制器定义，前置列表与文档各自一致 |
| 连续访问同一类下大量不存在的 action | 复用已有接口表，不为每个未知名称保存失败记录 |
| 同一接口并发接收不同订单，前置检查结果不同 | 复用定义及其中的扩展对象。解析结果、控制器属性、错误和提交集合独立。一个请求被拒绝不改变另一个请求的前置列表 |
| `#[OnRequest]` 将 `X-Tenant` 对应的整数保存到控制器实例。多个并发请求在首个 JSON 字段预处理时让出协程，再恢复并读取金额 | 成功请求各自得到对应订单、租户和金额。失败请求在 `onException()` 按本次租户格式化提示，均定位到 JSON 金额字段，不进入 action |

<a id="integration"></a>
## 验收 · 跨模块行为

[各专题](../../RFC.md#index)各表的正反例直接作为对应模块的验收输入。集成测试再检查以下组合，避免单独测试通过后在分发、缓存或文档阶段改变语义。

| 组合 | 操作与断言 |
| --- | --- |
| 入口与文档 | 覆盖[接口准入与重写](controller.md#api)、[前置方法继承](controller.md#inheritance)、[接口豁免](controller.md#exemptions)、[鉴权验收](controller.md#cases)的继承、重写、同序冲突和豁免。分发与文档使用同一份生效定义。带必填形参的合法 action 能调用，未注册方法不能进入业务流程 |
| 动态时间阈值 | 按[规则对照表](validation.md#rules)复用同一缓存定义，在不同验证时刻重复提交同一时间戳。覆盖上下界相等、两侧及无效表达式，不依赖真实等待 |
| 来源与错误定位 | 按[绑定错误](binding.md#errors)让鉴权和 action 的同名字段分别失败，断言方法、来源、外部路径和 `ruleClass`。同一来源同一路径只填写一次。另测 `[GET, JSON]` 首项命中 `null` 后被 `treatAsMissing` 忽略，`Required` 失败仍返回 `GET`。嵌套列表中的 `items[1].amount` 失败沿用根字段的 `JSON` |
| 形参与 DTO | 对同一组扁平字段比较缺键、显式 `null`、默认值、类型错误、同级引用和字段别名。调换顺序时遵循 PHP 形参默认值约定。两种声明的字段交付和错误一致，文档按[请求文档](document.md#request)区分类型与规则 |
| 构造与缓存 | 普通数组默认值含对象时扫描失败。枚举列表可缓存目标成员，不能混入其他枚举。合法嵌套数组在一次请求中被修改后，下次缺键仍得到原始值。分别验证根、嵌套和列表元素 DTO 的 `initialize()` 各执行一次，派生字段不进入提交集合 |
| 独立 DTO | [DTO 构造](dto.md#construction)的 `new PageRequest()` 与 `new PageRequest([])` 均得到 `page=1`、`offset=0` 和空提交集合。`new MerchantConfig()` 缺少 `merchantId`，抛 `InvalidArgumentException`。PHP 仍拒绝子类重写构造器。用独立用例覆盖不可公开写入的映射属性，PHP 8.4+ 加测 `get`、`set` 钩子，均在扫描时拒绝 |
| 同名属性与严格赋值 | 子类分别映射 `public string $provided`、`public array $properties`、`public array $convertMap`，按提交值读写并导出。业务 `provided` 缺键但有默认值时，`hasProvided('provided')` 为 `false`。单测直接通过 `writeTo` 向 `int` 属性写入字符串应抛 `TypeError`，HTTP 绑定和业务数组均在写入前转换 |
| 对象复用 | 直接构造与 HTTP 扫描都拒绝[DTO](dto.md#fields)的循环路径，同级复用合法。交换自动创建字段与引用字段的顺序，解析值、最终对象和提交记录保持一致 |
| 列表与分支 | 用[列表与普通数组](binding.md#lists)的混合输入核对列表规则、同级条件和元素规则读取同一转换结果。分支跳过后外层继续。外层跳过仍检查元素，缺失必填子字段时定位到 `users[0].id` |
| 列表首个失败 | HTTP 与 `SomeDto::validate()` 复用[列表与普通数组](binding.md#lists)的 `[null, 0]` 和 `[null, "abc"]`。分别断言 `ids[0]` 的 `field.null`、`ids[1]` 的 `type.int`。前者只检查首项的跳过条件，后者不执行元素规则 |
| 原始值与交付 | 按[绑定顺序](binding.md#order)，预处理后的值只匹配一次空值策略。JSON `{}` 与 `[]` 在业务规则中都可表现为 PHP 空数组，结构判断仍有区别。声明 `treatAsMissing: [['a']]`，输入 `["a"]` 后使用默认值 `['id' => 1]`，此时 `IsObject()` 通过，`IsList()` 失败 |
| 当前字段形态 | [规则组](validation.md#groups) `save` 的三个输入按示例验收。另用 `Func` 和自定义跳过条件逐行核对[规则对照表](validation.md#rules)表中的两个查询，覆盖空对象与数字键对象。命中 `treatAsNull` 后形态为 `null`，改用关联数组默认值后为 `'object'` |
| 输入形态与导出 | 普通 `array` 属性带 `IsObject`，分别提交 `{}` 与 `{"0":"a"}` 作为属性值。均通过，导出后对该值调用 `json_encode` 分别得到 `[]` 和 `["a"]`。原始容器仍供其他方法独立读取 |
| 当前元素形态 | `#[Param] #[ListItems(validate: [new IsObject()])]` 的 `rows` 收到 `[{},{"0":"a"},[]]`。列表本身是 `'list'`，三个元素分别是 `'object'`、`'object'`、`'list'`，首个失败为 `rows[2]` 的 `IsObject` |
| 预处理声明 | [字段预处理](binding.md#handler)的函数、公开静态方法、可调用对象及绑定实例的公开方法均通过。不存在的函数、`'Class::method'` 字符串、用类名引用非静态方法、不可调用对象、非公开或抽象方法、仅靠 `__callStatic` 响应的方法及处理器链均被拒绝。`RAW_POST`、`FILE` 配置处理器同样抛 `Annotation`。扫描不执行处理逻辑 |
| 预处理时机 | 对照[绑定顺序](binding.md#order) `EditNote`，用计数函数分别验证普通形参和 DTO。缺键、显式 `null` 和默认值均不调用。提交非 `null` 后命中缺失策略也不再次处理默认值，不回退来源 |
| 字段隔离 | `#[OnRequest]` 和 action 同读 `JSON.code`，前者显式声明 JSON 来源并裁剪 `" A "`，后者保留原文。分别收到 `'A'` 和 `' A '`，注解只解码一次。两者都声明处理器时各执行一次。前置拒绝时 action 的处理器调用次数为 0 |
| 预处理结果 | 回调返回 `false`、`0`、`''`、`[]` 时，对应类型的字段照常交付。返回 `null` 时分别验证保留提交与 `treatAsMissing: [null]`。处理器把 JSON 对象换成 PHP 列表时按新形态检查 |
| 嵌套容器 | [来源验收](sources.md#cases) `BatchForm` 改用 JSON 来源，提交 `{"items":[{"id":1,"settings":{},"roles":[]}]}`。`settings` 构造为 `SettingsDto` 且子层无提交键，`roles` 交付空列表。两者均在该元素登记为已提交 |
| 普通数组与无类型列表 | [规则对照表](validation.md#rules)的 `permissions` 在 `Func`、交付和 `toArray()` 中均可按下标读到 `true`、整数 `7`。`ListItems(validate: [new IsObject()])` 分别收到 `[{}]`、`[{"0":"a"}]`、`[[]]`，前两者通过，第三种在下标 0 失败。前置方法读取后，action 的处理器仍能取得原始对象形态 |
| 嵌套结构错误 | 分别只将上例 `settings` 改为 `[]`、`roles` 改为 `{}` 或 `{"0":7}`。前者在 `items[0].settings` 报 `type.object`，后两者在 `items[0].roles` 报 `type.list` |
| 嵌套预处理隔离 | 让前置方法和 action 各自用 `paramFrom: ParamFrom::JSON` 绑定 `items`。原报文中 `roles` 为 `{"0":7}`，仅前置方法的元素 DTO 用处理器返回新列表 `[7]`。前置放行后，action 仍在 `items[0].roles` 报 `type.list`。注解只解码一次，不改写共享对象 |
| 预处理异常 | 在 `items[1].name` 对 JSON 整数调用 `trim` 失败，断言所属方法、来源、外部路径、`input.preHandler`、`ruleClass` 为 `null` 和原始 `TypeError`。该元素本层 `Func` 未执行。分别抛出取消、超时和退出异常时，`onException` 收到原实例 |
| 准备与交付 | 对照[字段状态表](binding.md#values)，步骤 5 完成后 `deliveredValue` 尚未初始化。步骤 6 核对规则所见的底层值和容器形态。步骤 7 交付枚举时复用成员，普通 `array` 接收的 JSON 对象交付 PHP 数组。转换或规则失败的字段不写入 `deliveredValue`。自动创建后不改写该字段的 `fieldMissing` 和 `validationValue()` 的结果 |
| 按需读取 | 同层 `merchantId` 有 `Min(1)`，`items` 是 DTO 列表。只检查 `merchantId` 或查询列表的缺失、设置状态和形态时，列表字段不生成校验数组。分别加上 `NotEmpty` 或 `Optional` 配合 `MinLength(1)`，判空和取长度均无需递归展开列表。改用同级 `Func` 连续读取 `items` 两次，只生成一次。父层看到 `"7"`，进入子层后 `int` 字段得到 `7`。用单个嵌套 DTO 重测 |
| 复用边界 | 普通数组与无类型列表分别测试只交付、先校验再交付，当前字段均只生成一次数组。`{}`、`{"0":"a"}`、`[]` 在读取前后形态不变。显式 `null` 不转换。前置方法、action 及两次 `validate()` 各自独立 |
| 标量转换 | 普通形参和 DTO 属性中的整数 `page` 收到 `"abc"`、`false` 或 `[]` 均立即报类型错误。`""` 配合 `SkipIfEmpty` 仍转换失败。改为 `?int $page = null` 且声明 `treatAsMissing: ['']`、`Optional` 后，可交付 `null` |
| 字符串拒绝布尔值 | 对普通 `string` 形参、DTO 的 `string` 属性和 `ListItems(type: ParamType::STRING)` 的列表元素分别提交 JSON 布尔值 `true`、`false`，不配置预处理或空值匹配。均在转换时抛出 `ParamValidateFail`，消息键为 `type.string`。列表 `{"tags":["ok",false]}` 定位到 `tags[1]`，本层规则未执行 |
| 规则输入 | `bool` 字段收到 `"false"` 时 `Func` 收到布尔值 `false`。收到 `"yes"` 时调用次数为 0。将[类型转换](binding.md#conversion)的布尔输入同时用于 `bool` 转换及仅声明 `ListItems(validate: [new IsBool()])` 的列表，接受范围一致，列表保留原值和类型。浮点字段及浮点列表元素遇到 `1e999` 时在规则前失败 |
| 容器与回调 | 按[绑定顺序](binding.md#order)交换非法容器和带 `Func` 字段的顺序，本层 `Func` 调用次数均为 0。已在非法容器之前执行的预处理器不受影响。[规则组](validation.md#groups) `QuantityRequest` 通过 PHP 名访问后声明的字段，改在回调中读 `max_count` 时原样抛出 `InvalidArgumentException`。声明式规则引用同一别名则在扫描时失败 |
| 同级错误顺序 | `int $minAmount` 收到 `"abc"`，`int $maxAmount` 收到 `100`。交换字段顺序后仍定位到 `minAmount`，`GreaterThanField` 调用次数为 0。[绑定顺序](binding.md#order)的 `amount` 与 `page` 同时非法时先报告 `page` 的转换错误 |
| 必填与空值 | 按[规则组](validation.md#groups)分别触发四条必填规则。缺键即使有默认值也失败。显式 `null` 失败。合法的 `''`、`[]`、`0` 和 `false` 均通过必填判断。另测 `UpdatePermissions` 清空权限及 `BankRequest` 空串失败规则 |
| 跳过与交付 | 逐项执行[嵌套对象](binding.md#objects) `SavePreferences` 与[比较与跳过边界](validation.md#strict)的用例。非可空对象允许最外层跳过，仍须校验子字段。补入的 `0`、`false`、`5` 均不命中 `SkipIfEmpty` |
| 比较类型 | 对照[规则对照表](validation.md#rules)用整数、浮点数、字符串、枚举和列表分别验证省略 `strict` 与显式 `true` 等价。单条改为 `false` 不改变其他规则或两组输入匹配 |
| `InArray([0, 0.0, '0'])` 失败，再将选项改为含 `INF` 的数组 | 前者展示 `[0,0.0,"0"]`。后者在模板引用 `{values}` 时显示通用失败消息，消息键仍为 `rule.InArray`。默认诊断编码失败时 `getPrevious()` 为 `JsonException`。显式文案或不引用选项的模板照常使用 |
| 错误消息 | 按[绑定错误](binding.md#errors)的 `PaymentRequest` 核对路径、`ruleClass`、`ruleParams` 和提示。密码或会话失败时默认消息不含原值。分支内报告 `MinLength::class` 等实际失败规则。类型失败时两项分别为 `null`、`[]` |
| PHP 8.4 及以上版本，验证器另有读取时会抛异常的公开计算属性 | 规则返回 `false` 时仍抛 `ParamValidateFail`，保留显式 `errorMsg`。`ruleParams` 只包含公开只读的数据配置，不触发无关的 getter |
| 模板与隔离 | 同一缓存定义并发处理两种语言，消息键相同且提示互不影响。显式 `errorMsg` 中的 `{path}` 原样保留。捕获后用业务表覆盖 `type.int`，未覆盖的 `field.null` 回退英文。多次格式化不改变默认诊断、消息键或异常链。文档规则说明独立配置 |
| 读取阶段的消息 | 分别为 `parse.json`、`parse.xml`、`input.xml` 和 `input.upload` 触发失败，捕获后指定业务模板。核对方法、实际来源、路径、消息键与文案。前置方法已读 XML，action 映射另一字段失败时，错误属于 action。正文流自身抛出的异常原样传播 |
| 自定义规则 | [规则组](validation.md#groups) `MerchantAccount` 使用默认前缀和自定义前缀分别验证。传入显式文案时原样返回，传入 `null` 时按 `rule.MerchantAccount` 查模板 |
| 规则组复用 | 在 `?int` 字段上复用[规则组](validation.md#groups)交错声明的规则组，依次提交 `null`、`0`、`5`、`10`。分别在第一个跳过条件、第二个跳过条件、`Min` 处停止，最后一次通过。每个到达的条件每次最多判断一次，不复用上次结果 |
| Trait 复用 | `OrderLimits` 和 `UpdateMerchantLimits` 分别执行金额区间表。对照同级引用、错误路径和导出字段。改变扫描顺序或并发绑定不同金额，提交记录彼此独立 |
| 导出与更新 | 对照[提交与导出](dto.md#export)、[嵌套对象局部更新](dto.md#partial)检查当前层的 `hasProvided()` 与 `FILTER_PROVIDED`。修改属性不改变提交记录。单独查询状态不触发子对象序列化。嵌套局部更新不写入未提交的默认值 |
| 多字段混合更新 | 按[更新验收](dto.md#updates)验证同一次绑定中属性同为 `null` 的字段可以有不同的 `hasProvided()` 和导出结果。先提交混合更新，再仅提交商户编号，第二次不沿用任何提交键。单字段失败时不调用 action，其他合法字段也不写入 |
| 筛选与序列化 | `only: []` 返回 `[]`，同名排除优先。按[插入与更新](dto.md#write)比较四种过滤结果，未知位 `4` 及负数抛 `ValueError`。`FILTER_NOT_NULL` 保留 `0`、`false` 和 `''`。用未选中的子 DTO 验证只导出其他字段时不读取其属性。随后 JSON 仍按全部映射字段导出 |
| 递归范围 | 子 DTO、DTO 列表递归导出全部子映射字段，父层过滤不下传。普通数组保留原值，上传文件保留原实例 |
| 分发隔离 | 用计数器确认只读 Cookie 的拒绝路径不读取正文，多个方法绑定 JSON 时注解内部仅解码一次。并发请求复用定义及其回调，框架为每次绑定分别保存 DTO、解析结果、错误和提交集合 |

### 分层验收

| 检查层级 | 输入 | 应断言的结果 |
| --- | --- | --- |
| 单元测试 | [字段声明](binding.md#attributes)、[字段绑定](binding.md#order)逐项正反例 | 原始值、预处理结果、解析值、提交状态、失败阶段、失败规则类和配置、消息键、提示和字段路径，覆盖首项和后续项转换失败 |
| Schema 单元测试 | [声明检查](#discovery)静态类名提取和 `withSources` 的合法样本，[标量、枚举与列表转换](binding.md#conversion) | 分别核对候选名、字段复制前后所有公开属性、`ConversionFailure` 的消息键及下标。无需 HTTP 请求 |
| Binding 消息测试 | [集成验收](#integration)读取失败、模板隔离及[类型转换失败](binding.md#errors) | 读取和绑定均使用 `ParamValidateFail`。解析和转换错误的 `ruleClass` 为 `null`，规则失败保留实际规则类和配置快照 |
| DTO 单元测试 | [DTO 构造](dto.md#construction)、[恢复验收](dto.md#recovery)的直接构造、业务数组校验和对应 HTTP 绑定结果 | 比较值、类型、每层提交记录、规则及初始化次数、异常路径和实例复用。业务数组用例无需启动 HTTP |
| 组件测试 | 同一字段分别声明为方法形参和 DTO 属性 | 交付类型与错误相同，DTO 额外核对导出记录 |
| 缓存与文档测试 | [缓存验收](#cache)的顺序及并发扫描、[鉴权验收](controller.md#cases)的 `FormOrders` 与 `AgentOrder` | 检查文档注解延迟实例化、报文原文与编码、未分组控制器的声明、首次成功发布、DTO 用途、请求隔离及生效字段。文档生成不调用前置方法、action 或绑定器 |
| 分发测试 | [HTTP 分发验收](controller.md#integration)中的 Router 与真实 Dispatcher | 方法名、顺序、参数、异常和收尾次数，HTTP 结果与注解结果分别断言 |
| 端到端 | [调用示例](examples.md#router)的原生请求和 Service 示例 | 路由、状态码、响应体和业务动作。只有实际输出的内容可以作为响应断言 |

<a id="business"></a>
## 项目集成边界

样本取自 `pay-api` 的 `App/HttpController`（`904012c`）。254 个直接声明 `#[Api]` 的方法包含 243 个 POST 接口和 11 个 GET 接口，共声明 823 个业务字段。243 个 POST 接口中，190 个至少有一个字段按 GET、POST 顺序读取，涉及 721 个字段。其中 187 个接口的全部业务字段都使用这一顺序。样本中有 51 个字段使用 `NULL_WHILE_EMPTY`，其中 50 个同时声明 `ignorePassArgWhenNotSet: true`。这些数据用于选择高频场景。

业务字段数量不决定绑定方式。样本中有 20 个方法没有业务字段，170 个方法只声明了 1～3 个业务字段。需区分缺键与显式清空时，即使只更新一个字段也适合用 DTO。

以下用例以给出的声明为准，可以用独立控制器和 DTO 验证，无需连接业务数据库。验收关注读取哪个值、是否通过校验、交付和导出哪些字段、调用了哪些方法。示例中的空值策略由具体接口选择。项目当前的取值方式、数据表约束和路由配置不能推导出框架默认行为。

涉及文档的片段和 DTO 用例，放入带 `#[ApiGroup]` 的具体控制器，通过 `#[Api]` 方法验证。单独测试未分组行为时省略 `#[ApiGroup]`。

- **取值一致性。** `Common::alipayUuidAuth` 的注解声明 GET 优先，方法内再次调用 `getRequestParam()` 会按表单优先读取。项目应统一校验和使用的值。框架按声明顺序交付，不能从业务代码的第二次读取推断优先级。
- **写入与授权。** `Alipay::updateMerchantIpAccessRule` 将数据赋给非可空整数属性。输入允许清空而目标不接受 `null` 时，需要项目协调声明与赋值。对敏感字段，业务可在 action 内用 `array_key_exists` 检查导出结果，覆盖显式清空。权限不足时不得写入。授权、关闭限制时同步清零周期等联动和实际写库由业务层测试。
- **路由注册。** `Router::initialize` 中的微信回调用同一路径处理 GET 地址校验和 POST 事件通知。可按 HTTP 方法分别路由到两个已注册的 `#[Api]` action，各自执行[执行顺序](controller.md#dispatch)的流程。也可像现有项目一样由路由直接调用业务方法，此时不经过注解分发，路由和业务自行处理方法、参数和响应。两种方式均无需扩展 `allowMethod`。对 `ThirdPayWayNotify` 等控制器，判断是否遗漏对外入口还需核对路由及业务要求。
