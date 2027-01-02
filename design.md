# HTTP Annotation 5.x 设计说明

**5.x 实现导读**　[使用说明](README.md) · [RFC-0001](RFC.md) · [控制器入口](src/AnnotationController.php) · [订单集成测试](tests/Integration/DispatcherTest.php)

[一次请求](#request) · [扫描与缓存](#schema) · [控制器与鉴权](#controller) · [参数来源](#source) · [绑定与校验](#binding) · [DTO 与更新](#dto) · [协程隔离](#isolation) · [文档生成](#document) · [排查与验证](#verification)

同一个订单更新接口，第一次访问要确定哪些鉴权方法生效、每个字段从哪里取值、执行哪些规则。第二次访问可以复用这些决定，但必须重新读取会话、路由和请求体。离线生成接口文档时，也需要知道这个接口实际会执行哪些鉴权方法。

5.x 以**声明和请求值的生命周期**划分职责。扫描阶段把 PHP 声明整理成可复用的定义，绑定阶段按本次输入生成调用参数，文档阶段从相同定义提取对外契约。

| 要回答的问题 | 负责的代码 | 结果可以复用多久 |
| --- | --- | --- |
| 哪个方法可访问，先执行谁 | [ControllerSchema](src/Schema/ControllerSchema.php) | 当前进程中同一个具体控制器类 |
| 字段有什么类型、默认值和规则 | [DtoSchema](src/Schema/DtoSchema.php) · [FieldScanner](src/Schema/FieldScanner.php) | 当前进程中相同声明 |
| 本次请求从哪个来源读到了什么 | [RequestInput](src/Binding/RequestInput.php) | 同一次控制器执行 |
| 传入方法的参数是什么 | [ArgumentBinder](src/Binding/ArgumentBinder.php) | 当前方法绑定，嵌套字段按层处理 |
| 哪些值应当写入数据库 | [AbstractDto](src/Bean/AbstractDto.php) 与调用方 | 当前 DTO 的提交记录、当前属性值和业务白名单 |
| 接口文档向调用者展示什么 | [Document](src/Document/Document.php) | 一次扫描生成的文档数据 |

HTTP 组件可独立运行，注解控制器依赖 HTTP 提供的生命周期。`Schema` 负责声明检查和类型转换，无需绑定器。共享定义不保存本次请求、绑定结果或语言选择。各验证器独立实现规则，通过 `ValidateRequest` 读取本次校验的值，不反查控制器或请求。

<a id="request"></a>
## 1. 从订单请求到更新字段

[Router](tests/Integration/HttpController/Router.php) 把同一条订单路径上的 GET 和 POST 分发给 [Order](tests/Integration/HttpController/Order.php) 的两个方法。下面跟踪一次 POST，假设请求头 `X-Demo-Session` 的值为 `demo`。

```http
POST /orders/42 HTTP/1.1
X-Demo-Session: demo
Content-Type: application/json

{"status":"0","remark":"","orderId":3}
```

```mermaid
sequenceDiagram
    participant H as HTTP 分发器
    participant C as Order 控制器
    participant S as ControllerSchema
    participant B as ArgumentBinder
    participant D as OrderChange
    H->>C: update，路由 id 为 42
    C->>S: 查找 Order 的 update
    S-->>C: 有效前置方法与 action 定义
    C->>B: 绑定 checkSession 的参数
    B-->>C: 从请求头取得 demo
    C->>C: 鉴权通过，执行 onRequest
    C->>B: 绑定 update 的根 DTO
    B->>B: 取值、转换、校验
    B->>D: 用已绑定字段构造 DTO
    B-->>C: 返回 OrderChange 实例
    C->>D: 导出已提交且允许更新的字段
    D-->>C: remark 为 null，status 为 0
    C-->>H: 写入订单号与变更集
```

| PHP 属性 | 命中的输入 | 交付值 | 为什么这样处理 |
| --- | --- | --- | --- |
| `orderId` | 路由 `id` | `42` | 显式来源优先。请求体中的 `orderId` 无法更换目标订单 |
| `remark` | JSON 空字符串 | `null` | `treatAsNull` 保留提交状态，允许清空备注 |
| `status` | JSON 字符串 `"0"` | `0` | 转成整数后再做严格集合比较，零是有效状态 |

[OrderChange](tests/Integration/Dto/OrderChange.php) 的三个属性都已提交。`update()` 用 `only` 限定可写列，返回 `['id' => 42, 'changes' => ['remark' => null, 'status' => 0]]` 作为响应中的业务结果。示例只展示变更集，不执行数据库更新。

换成 `GET /orders/42?id=7`，`detail()` 直接声明两个普通形参。路由和查询串都使用外部键 `id`，分别交给 `$orderId = 42` 与 `$queryId = 7`。两种签名走同一个绑定器。

<a id="schema"></a>
## 2. 先确定声明，再复用定义

```mermaid
flowchart TD
    HTTP["请求到达具体控制器"] --> CS["ControllerSchema::get"]
    Check["AnnotationChecker::check"] --> Scan["ControllerScanner 发现控制器"]
    Doc["Document::scan"] --> Scan
    Scan -->|主动检查全部具体控制器| CS
    Scan -->|文档生成| Group{"声明 ApiGroup？"}
    Group -->|是| CS
    Group -->|否| Skip["跳过该控制器"]
    CS --> A["每个 action 的 ActionDefinition"]
    A --> M["前置方法与 action 的 MethodDefinition"]
    M -->|普通形参| F["FieldScanner 解析字段"]
    M -->|无 key 的 DTO 形参| DS["DtoSchema::get"]
    Other["直接构造或校验 DTO"] --> DS
    DS --> F
    F --> FD["FieldDefinition 类型、默认值与规则组"]
    FD -->|嵌套对象或对象列表| DS
```

HTTP 已经选定具体控制器，首次使用时扫描该类的全部运行时声明。即使请求只访问 `detail`，同类 `update` 的声明错误也会阻止本次分发。离线检查与文档生成需要先找出控制器。[ControllerScanner](src/Schema/ControllerScanner.php) 接收文件或目录，按确定顺序读取 PHP 文件，通过 `PhpToken` 识别类名，结合自动加载和反射核对声明文件，筛选可实例化的注解控制器。单个文件可以定义多个类。

| 定义 | 扫描时决定的事项 | 运行时的使用者 |
| --- | --- | --- |
| [ControllerSchema](src/Schema/ControllerSchema.php) | 类级 `PreCall`、实际可调用的 API | 控制器按 action 名查找 |
| [ActionDefinition](src/Schema/ActionDefinition.php) | API、有效前置方法、方法级 `PreCall`、合并后的请求体来源 | 分发、来源冲突检查与文档 |
| [MethodDefinition](src/Schema/MethodDefinition.php) | `parameters` 按形参名和签名顺序保存 `FieldDefinition` 或 [RootDtoDefinition](src/Schema/RootDtoDefinition.php)。`fields` 只含普通字段 | 普通字段共享同级引用，根 DTO 各有自己的类名和生效字段 |
| [FieldDefinition](src/Schema/FieldDefinition.php) | PHP 名、外部键、类型、来源、默认值、列表项与规则 | 取值、转换、校验、文档说明 |

**同一份 DTO 如何复用？** 扫描时先识别 `Param` 的原始 `key`，再给普通字段补默认名。仅无 `key` 的 DTO 形参直接展开顶层。按字段 `from`、根 DTO 的 `from`、当前方法 `paramFrom` 的顺序选第一份已指定的配置。只有 GET/HEAD action 最后可默认读 GET。`withSources()` 只替换缺少来源的字段定义，复用已准备的默认值和规则组。`DtoSchema` 保留原声明。即使一个方法两次接收同一 DTO，也可以各自读查询串和 JSON。

`MethodDefinition::requestFields()` 按签名展开实际顶层字段，供来源冲突检查和正文汇总使用。扫描诊断保留形参名，例如 `first.id`、`second.id`。绑定错误和请求文档使用客户端实际键，不添加根 DTO 形参名。

继承和 Trait 参与当前 DTO 的同一层字段发现。子类重声明属性，以最终可见声明为准，去掉 `#[Param]` 会取消该属性的绑定。嵌套 DTO 处在父字段的值内部，HTTP 绑定时不能再为子字段另选请求来源。请求 DTO 的递归声明在扫描时拒绝。

[`AnnotationChecker::check(string $path): int`](src/AnnotationChecker.php) 对 `ControllerScanner::classes($path)` 返回的每个类调用 `ControllerSchema::get($class)`，成功后计数一次。计数器只在本次调用内有效，命中已有定义的类也计入总数。未分组或没有生效 action 的具体注解控制器同样计数。空目录或只有普通 HTTP 控制器时返回 `0`。路径不存在或声明有误时，异常直接传给调用方。

文档扫描先筛选 `ApiGroup`，因此未分组控制器的错误可能只在完整检查时暴露。独立 CLI 检查只填充该进程的缓存，Worker 首次访问仍会建立自己的定义。缓存发布与共享对象的边界见[第 7 节](#isolation)。

<a id="controller"></a>
## 3. 控制器如何执行鉴权和中断

EasySwoole HTTP 4.x 的 `Controller::__hook()` 负责异常处理和收尾。[AnnotationController::__executeAction()](src/AnnotationController.php) 接管其中的 action 执行步骤。下图从已经进入 `__hook()` 开始。

```mermaid
flowchart TD
    A{"找到同名 API？"} -->|否| N["actionNotFound"]
    A -->|是| C["类级 PreCall"]
    C --> M["核对 HTTP 方法"]
    M --> H{"还有有效的 OnRequest？"}
    H -->|有| B["绑定并调用下一项"]
    B -->|通过| H
    H -->|无| R["原生 onRequest"]
    R --> P["绑定 action 参数"]
    P --> F["方法级 PreCall"]
    F --> X["调用 action"]
    C & B & R & F -->|false| Stop["中断后续执行"]
    N & Stop & X --> End["finally 执行 afterAction"]
    E["执行期间抛出异常"] --> O["onException"]
    O --> End
```

类级 `PreCall` 运行时还没有检查 HTTP 方法。需要读取已验证参数的鉴权逻辑可以放在 `#[OnRequest]` 方法。方法级 `PreCall` 运行时 action 参数已准备好，此时中断也已经付出了绑定成本。

只要已经进入 `__hook()`，找不到接口、前置方法中断或 action 抛出异常都会执行 `afterAction()`。收尾本身抛出的异常也交给 `onException()`。

**先绑定谁，决定先看见哪个错误。** 订单接口只用请求头验证会话。如果会话无效，即使请求体只有一个 `{`，`checkSession()` 也会先写入 401 并返回 `false`。如果鉴权方法本身声明了 JSON 字段，解析错误就可能先发生。仅写入响应不会触发上述中断，前置方法需要显式返回 `false`。

### 多个前置方法怎样组合

```mermaid
flowchart LR
    A["遍历继承链"] --> B["合并重写"]
    B --> C["按 order 排序"]
    C --> D["应用接口豁免"]
    D --> E["检查请求体来源"]
```

假设父类的 `checkSession`、`checkTenant` 分别标注 `#[OnRequest(order: 10)]`、`#[OnRequest(order: 20)]`，子类新增 `checkPermission`，顺序为 30。[OnRequest](src/Attributes/OnRequest.php) 方法声明为 `protected`，返回类型为 `bool`。

| 具体声明 | 该 action 的行为 |
| --- | --- |
| 子类直接继承 | 依次检查会话、租户、权限 |
| 子类重写 `checkTenant`，再次标注 `#[OnRequest]`，省略 `order` | 在原位置只执行子类实现 |
| 某接口声明 `ignoreOnRequest: ['checkPermission']` | 只执行前两项，权限方法的参数也不读取 |
| 重写时漏掉标记、多个有效方法顺序缺失或相同、豁免名称不存在 | 扫描失败，避免因声明歧义漏掉鉴权 |

豁免按方法名处理，匹配时忽略大小写。先检查整个继承链上的有效方法，再计算每个接口的豁免。豁免不会取消原生 `onRequest()`。后续方法需要使用已验证的用户或租户时，由前置方法把结果保存在当前控制器的实例属性中。各方法的绑定参数彼此独立。

详见 [RFC · 分发与中断](docs/rfc/controller.md#dispatch) 与 [HTTP 绑定测试](tests/Binding/HttpTest.php)。

<a id="source"></a>
## 4. 参数从哪里来

[Param](src/Attributes/Param.php) 的 `from` 指定字段来源，`Api` 或 `OnRequest` 的 `paramFrom` 提供方法默认值。GET 和 HEAD 的 API 缺省读查询串，其他方法和注解前置方法需要明确来源。HEAD 与 GET 的方法限制分别检查。

```mermaid
flowchart TD
    S["取下一个候选来源"] --> V{"读取结果"}
    V -->|解析或上传出错| E["立即报告参数错误"]
    V -->|没有这个键| More{"还有来源？"}
    More -->|有| S
    More -->|无| M["字段缺失"]
    V -->|命中| Hit["固定来源与字段路径"]
    Hit --> P["预处理、空值策略、转换"]
    P -->|视为缺失| M
    P -->|保留| Ready["使用处理后的值"]
    M --> Default["取声明默认值或保留缺失状态"]
```

多来源解决的是**到哪里找键**。例如 `[JSON, GET]` 中 JSON 已有 `status: null`，查询串里还带着 `status=1`，此时命中 JSON。即便 `treatAsMissing: [null]` 使该值视为缺失，也不会回头读取 GET。若 JSON 损坏，读取时直接失败。

| 输入 | [RequestInput](src/Binding/RequestInput.php) 的处理 | 需要区分的边界 |
| --- | --- | --- |
| GET、POST、COOKIE、ROUTE、JSON | 按外部键检查存在性 | 显式 `null` 也算命中。`key` 中的点按字面读取 |
| HEADER | 按字段的 PHP 类型读取[同名请求头](docs/rfc/sources.md#headers)。`array`、`?array` 取全部值，其他类型取首值 | `[]` 才表示缺失。`preHandler` 一次接收取出的值，列表转换和校验沿用普通字段流程 |
| JSON | 首次读取才解码，保留对象与列表形态 | 顶层必须是对象。`{}` 允许无字段，`[]` 和空报文解析失败 |
| XML | [XmlInput](src/Binding/XmlInput.php) 按字段声明读取节点 | 缺少节点和空文本有不同含义 |
| RAW_POST | 读取完整请求体字符串 | 空报文得到空字符串 |
| FILE | 检查单个 `UploadFile` 的上传结果 | 无文件按缺失处理，其他上传错误报告 `input.upload` |

扫描时，组件合并 action 和未豁免前置方法的请求体来源。GET、HEAD 禁止声明请求体来源。JSON、XML、表单三种解析方式只能选一种，表单允许 POST 与 FILE 共用。RAW_POST 可与 JSON 等一起读取，但不能和 FILE 共用。字段来源能否组合由 [ParamFrom](src/Enum/ParamFrom.php) 规定。

### 为什么需要保留 XML 的字段键

例如 XML 中 `<order id="42"><remark/></order>`，订单号使用 `#[XmlAttribute]`，备注使用普通字符串字段。读取键分别为 `@id` 与 `remark`，结果为 `"42"` 和 `""`。删除 `<remark/>` 后才是备注缺失。

[FieldDefinition::xmlKey()](src/Schema/FieldDefinition.php) 统一 XML 键的计算。若订单号声明 `[XML, GET]`，XML 读 `@id`，查询串仍读 `id`。错误路径和文档跟随来源使用相应的键。嵌套对象继续按子字段映射，列表使用 `XmlItem` 指定项名。复杂 XML 报文可以由业务读取 RAW_POST 自行解析。具体映射见 [RFC · XML 字段映射](docs/rfc/sources.md#xml)。

### 字段路径如何区分字面键和嵌套字段

参数绑定、文件上传、XML 解析和文档规则说明共用 [FieldDefinition::appendKey()](src/Schema/FieldDefinition.php)。调用方确定来源、键和列表下标，`appendKey()` 只把一个字面键接到已有路径上。这样 XML 动态节点也能使用同一规则，输入解析和文档生成无需调用绑定器。取值始终使用原始键。

普通键用点连接，如 `items[0].price`。空键或包含 `.`、`[`、`]` 的键用方括号包住 JSON 字符串，如 `items[0]["price.tax/rate"]`。文档字段表与调试请求共用 [joinPath()](src/Document/assets/try-request.js)，遵循同一约定。路径和异常模板中的 JSON 值保留中文与斜杠，`{fields}` 仍显示为 JSON 数组。详见 [RFC · 字段路径](docs/rfc/sources.md#keys)。

<a id="binding"></a>
## 5. 为什么字段要分三轮处理

`#[Api]` 与 `#[OnRequest]` 共用形参规则。扫描时每个形参都须声明 `#[Param]`。无 `key` 的 DTO 形参交付一个独立的根 DTO。其余参数（含有 `key` 的 DTO、列表和文件）是普通字段。DTO 属性无论类型都只表示本层字段。

[ArgumentBinder](src/Binding/ArgumentBinder.php) 按取值方式分为两个入口，共用 `bindFields()`。

| 入口 | 字段定义和输入 | 交付方式 |
| --- | --- | --- |
| `arguments()` | 按 `MethodDefinition::$parameters` 遍历。首次遇到普通字段时一次绑定全部普通字段，允许跨过 DTO 引用后面的普通字段。遇到根 DTO 时单独绑定其属性 | 按签名顺序取普通字段的 `deliveredValue` 或构造根 DTO，保留 `null`、`false` 和原位置。无参直接得到空列表 |
| `bindDto()` | `validateDto()` 传入业务数组，嵌套对象和 DTO 列表项传入当前对象。统一用 `DtoSchema::get()` 取字段定义 | 本层绑定成功后构造 DTO，嵌套时保留来源和路径前缀 |

`bindDto()` 只将当前层的 `stdClass` 转成数组一次。`bindFields()` 和 `prepareField()` 接收 `?array $input`。`null` 表示从 HTTP 取值，`[]` 表示本层没有键，例如自动创建子对象时。绑定子 DTO 始终使用准备阶段保留的输入，下层对象仍能以原始形态传给 `preHandler` 和容器检查。这样即使父层规则已读取递归展开的数组，子层仍能区分 `{}` 和 `[]`。

`bindFields()` 在每一层做三轮处理。

```mermaid
flowchart TD
    A["第一轮：依次准备同层字段"] --> B["第二轮：按字段执行规则组"]
    A -->|某字段转换失败| E["报告首个错误，当前方法不执行"]
    B -->|规则失败| E
    B --> C["第三轮：依次生成交付值"]
    C -->|标量或枚举| V["核对可空性，保留目标类型"]
    C -->|标量或枚举列表| L["有元素规则时逐项校验，否则批量检查 null"]
    C -->|子对象或对象列表项| D["在子层重复三轮处理"]
    D -->|子层失败| E
    V & L & D --> OK["本层全部成功，组装调用参数或 DTO"]
```

例如下限字段使用上限字段做比较，声明顺序不应决定能否读到转换后的上限。第一轮准备好同层所有值，第二轮才开始比较。因此，后一个字段的整数转换错误会先于前一个字段的范围错误返回。父层规则可以检查容器形态和内容，子 DTO 的默认值与预处理要到第三轮递归时才生效。

### 一个字段为什么需要三个值

[FieldValue](src/Binding/FieldValue.php) 记录本次绑定的来源、路径和缺失状态。同一个字段在各阶段需要的表示可能不同。以整数枚举和嵌套对象为例。

| 阶段 | 整数枚举，输入 `"1"` | JSON 对象，输入 `{"id":"7"}` |
| --- | --- | --- |
| `preparedValue` | 对应的枚举 case | 保留对象形态的 `stdClass` |
| `validationValue()` | 底层整数 `1`，可与规则参数严格比较 | 按需转成 `['id' => '7']`，父层规则可读取 |
| `deliveredValue` | 枚举 case | 子 DTO 实例，子字段按自身声明转换 |

普通形参按位置交付，不额外创建根 DTO 或顶层提交集合。其中的 DTO 字段仍按各自实例登记提交状态。

普通标量通常可以复用同一个值。对象和数组按需生成校验视图。`containerType()` 从准备值判断容器形态，使 JSON 的 `{}` 和 `[]` 转成相同 PHP 空数组后仍能区分。

`FieldValue::normalizeArray()` 递归将 `stdClass` 转为数组，保留原有数组键和标量值。仅当转换结果与原值严格不同时才写回父数组，避免对纯 PHP 数组触发写时复制。[嵌套数组测试](tests/Binding/DtoTest.php) 同时检查转换结果和原始输入的独立性。

枚举列表的 `FieldValue` 引用字段定义，首次读取整列校验值时才调用 `enumValues()`，结果只留在本次绑定。判空和计数只看容器，元素规则直接取当前成员的底层值。交付标量与枚举列表时复用准备值，无元素类型的列表复用校验值。只有 DTO 列表逐项绑定并组装新列表。

没有元素规则时，`FieldDefinition::assertNoNullItems()` 用严格比较查找标量或枚举列表中首个 `null`。扫描默认值、直接构造和绑定交付共用该检查。缓存的默认列表已检查过，缺键时仍须执行声明的业务规则。有元素规则时保留逐项检查，避免后面的 `null` 抢先于前面的规则失败。

### 预处理、跳过和交付是三个决定

```mermaid
flowchart TD
    Read{"已命中输入？"} -->|否| Miss["缺失，读取声明默认值"]
    Read -->|是| H["非 null 时调用已配置的 preHandler"]
    H --> T{"严格匹配处理后的值"}
    T -->|treatAsMissing| Miss
    T -->|treatAsNull| Null["保留提交，值为 null"]
    T -->|其他| Convert["保留 null 或准备目标类型"]
    Miss & Null & Convert --> Rules["执行所在规则组"]
    Rules -->|通过或跳过| D["交付时检查类型和初始化条件"]
```

显式 `null` 跳过 `preHandler`，仍参与两项匹配。匹配顺序为 `treatAsMissing`、`treatAsNull`，转换出的 `null` 不再回到第一项。声明默认值也不重新经过预处理。`"0"` 和 `0` 在这一步不同，类型转换发生在匹配之后。

| 判断 | 读取的状态 | 缺失且默认值为 `10` | 显式 `null` 且保留 | 提交 `0` |
| --- | --- | --- | --- | --- |
| `isMissing()` | 是否缺失 | 是 | 否 | 否 |
| [Required](src/Validator/Required.php) 是否通过 | `hasSet()`，已提交且值非 null | 否 | 否 | 是 |
| [Optional](src/Validator/Optional.php) 是否跳过 | 校验值是否严格为 `null` | 否 | 是 | 否 |
| 成功构造后 `hasProvided()` | 是否已提交 | 否 | 是 | 是 |

表中各判断独立展示。可空类型决定能否接收 `null`，规则决定是否放行，提交状态决定局部更新能否选中这个字段。

### 分支怎样影响外层规则

[RuleGroup](src/Validator/RuleGroup.php) 在扫描时分离跳过条件与普通规则。每次调用 `firstFailure()` 只负责当前组。跳过条件任一命中就结束本组，其余规则按声明顺序执行。

```mermaid
flowchart TD
    A{"当前组有跳过条件命中？"} -->|是| Pass["本组通过，返回调用方"]
    A -->|否| N{"下一条规则"}
    N -->|没有| Pass
    N -->|普通规则| V{"校验通过？"}
    V -->|是| N
    V -->|否| Fail["返回实际失败的规则"]
    N -->|WhenIn 或 WhenFieldIn| B["选择 then 或 else 子组"]
    B -->|子组通过或跳过| N
    B -->|子组失败| Fail
```

[验证上下文](docs/rfc/validation.md#extensions)的 `isEmpty($field)` 只判断解析值是否为 `null`、空串或空数组。`length()` 只取当前数组的顶层元素数，或字符串、整数和浮点数转成字符串后的字节数，其他类型返回 `null`。两者都无需递归展开 DTO 列表。需要完整校验值时仍用 `value()`。

`WhenIn` 检查当前字段，`WhenFieldIn` 通过 [ValidateRequest](src/Validator/ValidateRequest.php) 读取同层 PHP 字段名。假如分支内的 `Optional` 命中，外层排在分支之后的规则仍然执行。外层跳过则整组结束。两种情况都不会撤销提交、跳过类型转换或放宽 PHP 形参要求。具体条件组合见 [RFC · 规则组与分支](docs/rfc/validation.md#groups)。

<a id="dto"></a>
## 6. DTO 如何从请求走到业务层

[AbstractDto](src/Bean/AbstractDto.php) 为三种入口保留同一套属性赋值、提交记录和初始化顺序。入口的区别在于谁负责提供字段值，以及这些值还需要经过哪些处理。

```mermaid
flowchart TD
    A["HTTP 方法参数"] -->|按来源和外部键读取| B["ArgumentBinder"]
    C["Dto::validate"] -->|按 PHP 属性名读取| B
    B -->|已校验的 FieldValue| D["AbstractDto 构造函数"]
    E["new Dto 传入业务数组"] -->|按 PHP 属性名恢复| D
    D --> F["写入映射属性，记录 provided"]
    F --> G["调用 initialize"]
    G --> I["业务读取或修改属性"]
    I --> O["按本次过滤条件调用 toArray"]
```

- **HTTP 绑定**使用已解析的方法定义，字段可以来自多个请求位置。
- **`Dto::validate($data)`** 适合消息、任务或导入数据。忽略 HTTP 来源和外部别名，按 PHP 属性名取值，继续执行预处理、转换、规则与嵌套绑定。
- **`new Dto($data)`** 适合从可信业务数据恢复对象。按属性名转换类型、恢复枚举和嵌套对象，跳过请求预处理、空值策略和业务校验。恢复失败抛出 `InvalidArgumentException`，错误位置包含相应的类、字段和适用的列表下标。

前两个入口把 `FieldValue` 交给构造函数，直接写入交付值，不重复转换。直接构造时走恢复逻辑，与绑定器复用 [FieldDefinition](src/Schema/FieldDefinition.php) 和 [ValueConverter](src/Schema/ValueConverter.php)。以下示例使用仓库里的订单 DTO。

```php
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Tests\Integration\Dto\OrderChange;

$data = ['orderId' => '42', 'remark' => '', 'status' => null];
$columns = ['remark', 'status'];

$input = OrderChange::validate($data);
$changes = $input->toArray(AbstractDto::FILTER_PROVIDED, only: $columns);
// ['remark' => null]

$record = new OrderChange($data);
$stored = $record->toArray(AbstractDto::FILTER_PROVIDED, only: $columns);
// ['remark' => '', 'status' => null]
```

### 哪些字段应该进入更新语句

对同一个 `POST /orders/42`，下面每一行只改变 JSON，假设鉴权通过。`changes` 取自第 1 节的业务白名单。

| 请求体 | `hasProvided('remark')` | `hasProvided('status')` | `changes` |
| --- | --- | --- | --- |
| `{}` | 否 | 否 | `[]` |
| `{"remark":null,"status":null}` | 是 | 否 | `['remark' => null]` |
| `{"remark":"","status":"0"}` | 是 | 是 | `['remark' => null, 'status' => 0]` |
| `{"status":1}` | 否 | 是 | `['status' => 1]` |

`FILTER_PROVIDED` 按构造时的提交记录选字段，`toArray()` 读取导出时的当前属性值。后续手动修改属性不会增加提交记录。若再加 `FILTER_NOT_NULL`，用于清空备注的 `null` 也会被移除。`only` 与 `except` 只影响当次导出。

### 父对象缺失时，子对象从哪里来

HTTP 或 `validate()` 绑定时，父层规则先看到真实缺失状态。规则放行后，缺失的非可空子 DTO 才以空输入递归绑定，子字段仍可能报必填错误。显式 `null` 不能触发自动创建。可空对象缺失且没有其他默认值时交付 `null`。

自动创建的对象可以访问，父字段仍是未提交。父级 `toArray(FILTER_PROVIDED)` 只过滤本层，入选的子对象会按完整 `toArray()` 导出。局部更新子表时应直接在子 DTO 上选择已提交列，见 [RFC · 嵌套对象局部更新](docs/rfc/dto.md#partial)。

<a id="isolation"></a>
## 7. 同一 Worker 内哪些对象可以共享

两个协程同时第一次进入同一个控制器，注解构造期间如果发生协程切换，后进入者可能先完成扫描。[ControllerSchema](src/Schema/ControllerSchema.php) 和 [DtoSchema](src/Schema/DtoSchema.php) 在本地完成扫描，再用 `??=` 发布结果。

```mermaid
sequenceDiagram
    participant A as 协程 A
    participant K as 类定义缓存
    participant B as 协程 B
    A->>K: 查询订单控制器，未命中
    A->>A: 扫描时让出执行权
    B->>K: 查询同一个类，仍未命中
    B->>B: 完成扫描与声明检查
    B->>K: 发布定义 B
    K-->>B: 返回定义 B
    A->>A: 恢复并完成扫描
    A->>K: 仅在仍未命中时写入
    K-->>A: 返回已发布的定义 B
```

这里允许首次扫描重复执行。先成功发布的定义会保留下来，扫描中途的半成品不会被读到。某个类失败不会缓存该类的失败结果，已经独立扫描成功的子 DTO 定义可以保留。自定义注解构造函数不应依赖“全进程恰好执行一次”。

| 范围 | 保存的内容 | 释放或复用的边界 |
| --- | --- | --- |
| Worker 进程 | 按类名索引的定义、注解实例、已编译规则组 | 随已扫描类的数量增长。变更声明后需要让 Worker 加载新代码 |
| 同一次分发的参数绑定 | `RequestInput`、按需解析的 JSON 或 XML、`ArgumentBinder` | 前置方法和 action 共用解析结果。action 参数绑定完成后、方法级 `PreCall` 前释放绑定器 |
| 当前绑定层 | `FieldValue`、`ValidateRequest`、转换值和错误路径 | 交付后 DTO 只写入属性和提交记录 |
| 业务持有 | 控制器实例属性、DTO、显式获取的服务 | 每次分发创建控制器实例。业务自行管理服务生命周期 |

**缓存定义也会共享其中的对象。** `readonly` 无法阻止对象内部修改属性。自定义验证器、`Func`、`preHandler` 和 `PreCall` 可以有状态。若把当前用户或请求对象存入共享实例，后续请求可能读到旧值，长期引用也会阻止释放。需要跨请求保留的状态由开发者管理，请求级数据优先使用方法局部变量或当前控制器实例。

[RequestIsolationTest](tests/Binding/RequestIsolationTest.php) 在读取第一个 JSON 字段时主动让出执行权，交错运行多个请求，分别检查订单、控制器保存的租户编号和错误消息。[CacheTest](tests/Schema/CacheTest.php) 单独验证首次发布的对象身份。两者分别覆盖请求值隔离与声明共享。

### XML 错误缓冲区的边界

XML 文档树属于当前 `RequestInput`，libxml 的错误缓冲区则可能由其他代码共用。[XmlInput::parse()](src/Binding/XmlInput.php) 使用本次解析的选项抑制输出，保持调用方的错误收集开关不变。进入时没有历史错误，才在 `finally` 中清理。已有历史错误时保留缓冲区，开启收集的调用方仍需管理后续累积的错误。

<a id="document"></a>
## 8. 文档如何复用运行时声明

[Document::scan()](src/Document/Document.php) 从指定目录发现带 `#[ApiGroup]` 的具体控制器。`RequestSchema` 按生效的前置方法及 action 的签名顺序展开根 DTO，分别用各自的同级字段解释规则和读取 `ParamDoc`。普通形参即使分隔在根 DTO 两侧也共享引用范围。文档和调试页使用实际外部键，嵌套对象及列表的子字段跟随父级来源。生成文档不执行鉴权、预处理、校验或业务方法。

[RequestSchema](src/Document/RequestSchema.php) 在读取 `ParamDoc` 和展开子字段前，按有序来源及各来源的实际读取位置识别[重复参数](docs/rfc/document.md#repeated-input)。只保留最后一次声明及其位置和同级字段范围，运行时缓存保持不变。参数表和「立即尝试」共用 `request.fields`。候选来源仅部分重合时，参数表保留两份说明，调试页在相同的来源和路径上共用一个输入框。

```mermaid
flowchart TD
    C["具体控制器与 ApiGroup"] --> A["已解析的 action 定义"]
    A --> G["跳过空控制器，检查完整分组名"]
    G --> Q["请求字段与规则"]
    G --> R["响应结构"]
    G --> E["报文示例"]
    G --> P["路径映射"]
    Q & R & E & P --> D["scan() 返回 DocumentDto"]
    D --> T["供其他工具读取"]
    D -->|renderHtml| H["独立 HTML 与在线调试"]
```

| 信息 | 生成依据 | 边界 |
| --- | --- | --- |
| 请求字段 | [RequestSchema](src/Document/RequestSchema.php)、`ParamDoc`、有效前置方法与 action | 区分必填、可选、条件必填和受规则约束 |
| 规则说明 | [RuleDescription](src/Document/RuleDescription.php) 与 [语言表](src/Language) | 按文档配置选择 `RULES` 解释约束。内置规则公开的参数由 `EnglishMap::RULES` 确定，切换语言不改变结构化数据 |
| 响应结构 | [ApiResponse](src/Attributes/ApiResponse.php)、[ResponseField](src/Attributes/ResponseField.php) 与 [ResponseSchema](src/Document/ResponseSchema.php) | 描述状态、头、正文及列表项。控制器自行决定实际报文结构 |
| 具体报文 | 可重复的 [ApiExample](src/Attributes/ApiExample.php) | 同一个接口可分别展示成功与失败，示例可单独给出请求或响应 |

[FieldFormat](src/Document/FieldFormat.php) 在 PHP 侧生成默认值与枚举的展示文本，结构化值仍保留原类型。[文档页](src/Document/assets/doc.js) 按来源展示 XML 属性和文本路径。调试时只对按 JSON 格式解析的字段检查安全整数范围，原文正文直接发送。详见[文档调试约定](docs/rfc/document.md#request)。

### 分组与页面如何组织

[Document::scan()](src/Document/Document.php) 按具体控制器读取分组，跳过没有生效 action 的控制器。局部 `$groups` 以完整分组名为键，在解析该组说明和接口文档前检查冲突。已收录的 `GroupDto::controller` 可直接定位另一方。返回前用 `array_values()` 恢复列表，文档 DTO 不存菜单树，运行时不维护分组注册表。

[doc.js](src/Document/assets/doc.js) 加载时用一个 `Map` 索引项目说明、分组说明和接口详情。链接取自页面类型、完整分组名和方法名，详见[导航约定](docs/rfc/document.md#navigation)。`navigation()` 只构造和过滤侧栏，按点号创建目录。分组说明插在目录标题后，直属接口排在子目录前。`page()` 根据 Hash 选择页面，说明页共用 `renderDescription()`。搜索只过滤侧栏，不重新渲染正文。

`renderApi()` 通过 `debugButton()` 在接口标题旁添加“立即尝试”按钮。首次点击才调用 `createDebugDialog()` 创建调试窗口。同一接口内关闭再打开会复用窗口并保留输入。切换页面时，`page()` 关闭已打开的窗口，替换正文时一并移除窗口。调试输入中只有项目地址跨接口保留。

`Document::renderHtml(DocumentDto $document): string` 从传入的 DTO 读取文档内容，渲染 Markdown、格式化示例参数并转义标题和内嵌数据。即使分组列表为空也能生成页面。渲染时无需访问控制器目录或原始说明文件。`scan2Html()` 依次调用 `scan()` 和 `renderHtml()`，已有 DTO 的调用方可以直接渲染，无需缓存扫描结果。

私有方法 `Document::asset()` 通过 [Text](src/Bean/Description/Text.php) 读取[内置资源](docs/rfc/document.md#render)。只有内置资源要求内容非空，用户说明文件仍可留空。`trim()` 仅用于判断空白，内联时保留原文和换行。资源缺失、不可读或为空白时，渲染抛出带路径的 `Annotation`。资源恢复后再调用 `renderHtml($document)` 即可。

渲染时按顺序内联三个脚本。[try-request.js](src/Document/assets/try-request.js) 负责 URL、请求头和正文构造，[try-response.js](src/Document/assets/try-response.js) 负责响应展示和文件下载。[doc.js](src/Document/assets/doc.js) 负责页面交互、发送请求、超时和取消。[请求构造测试](tests/Document/request.test.js) 可独立加载调试脚本，无需初始化页面。

### 路由和文档路径为什么要分开

默认路径由控制器相对于命名空间前缀的各段与 action 名组成，控制器路径各段首字母小写，末尾 `Index` 类名和 `index` 方法名可省略。订单示例中默认生成的 `/order/detail` 与 `/order/update` 是内部目标，调用者访问的路径由 Router 注册。通过 [Config::setPathMap()](src/Document/Config.php) 把两个方法映射到同一条对外路径，各自保留 HTTP 方法。

```php
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Tests\Integration\HttpController\Order;

$doc = new Document(
    __DIR__ . '/tests/Integration/HttpController',
    'EasySwoole\HttpAnnotation\Tests\Integration\HttpController',
);
$doc->getConfig()->setPathMap([
    Order::class => ['detail' => '/orders/{id}', 'update' => '/orders/{id}'],
]);

$html = $doc->scan2Html();
```

示例从仓库根目录运行，需先加载 Composer 自动加载器。`pathMap` 只改变文档和在线调试的目标地址。运行时仍由 [Router](tests/Integration/HttpController/Router.php) 匹配数字订单号，文档扫描不会注册或改写路由。

<a id="verification"></a>
## 9. 从失败位置找到实现和测试

同一条订单请求可能在不同阶段停止。下表中的 401、405 和 422 沿用示例控制器的处理，业务可以在自己的鉴权方法和 `onException()` 中决定响应内容与状态码。

| 观察到的现象 | 先定位哪一步 | 相关测试 |
| --- | --- | --- |
| 扫描时报告重复顺序、字段位置冲突或 DTO 循环 | `Annotation` 中的类、方法与字段位置，必要时继续看 `getPrevious()` | [SchemaTest](tests/Schema/SchemaTest.php) · [DiscoveryTest](tests/Schema/DiscoveryTest.php) |
| HEAD 请求返回 405 | HTTP 方法与 `Api::allowMethod` 的匹配 | [DispatcherTest](tests/Integration/DispatcherTest.php) |
| 请求体损坏却先返回 401 | 前置方法是否在读取请求体前已经中断 | [DispatcherTest](tests/Integration/DispatcherTest.php) |
| 会话有效，POST 的 JSON 顶层是 `[]` | `parse.json`，尚未进入字段校验 | [HttpTest](tests/Binding/HttpTest.php) |
| `status` 为 `"bad"` 或 `2`，都返回 422 | 前者为 `type.int`，后者为 `rule.InArray` | [BindingOrderTest](tests/Binding/BindingOrderTest.php) · [ParamValidateFailTest](tests/Binding/ParamValidateFailTest.php) |
| 分支跳过后外层规则仍失败 | 检查命中的条件属于哪一个规则组 | [RuleTest](tests/Validator/RuleTest.php) |
| 更新字段丢失或默认值被写入 | 对照原始输入、`hasProvided()` 与导出过滤条件 | [DtoTest](tests/Binding/DtoTest.php) · [InitializationTest](tests/Bean/InitializationTest.php) |
| 文档缺少接口或字段 | 先查 `ApiGroup`、有效前置方法、来源与字段可见性 | [DocumentTest](tests/Document/DocumentTest.php) · [RequestSchemaTest](tests/Document/RequestSchemaTest.php) |
| 文档扫描成功，生成 HTML 时提示 `Cannot read` 或 `Empty document asset` | 按异常路径检查组件内置的模板、样式和脚本 | [DocumentAssetTest](tests/Document/DocumentAssetTest.php) |

参数失败通过 [ParamValidateFail](src/Exception/ParamValidateFail.php) 提供 `methodName`、`source`、`fieldPath` 和 `messageKey`。规则失败时另存实际失败的 `ruleClass` 和配置快照 `ruleParams`，不持有验证器实例。排查嵌套列表时可以直接看 `items[2].amount` 这类路径。多来源全部缺失时可能没有唯一来源，报文解析失败时也可能没有具体字段。

HTTP 跨字段校验失败时，`ArgumentBinder` 用 `RuleGroup::references()` 取出实际失败规则引用的同级 PHP 名，按本次请求的来源和映射解析外部键。`ParamValidateFail` 只在 `ruleParams` 中替换 `field` 或 `fields`，诊断和客户端提示共用这份快照，缓存中的规则保持不变。

`getMessage()` 提供诊断，HTTP 绑定包含方法和来源。调用方捕获异常后按需调用 `formatMessage()`，传入 `ChineseMap::MESSAGES` 可切换中文。显式 `errorMsg` 优先，缺失的模板回退英文。详见[消息选择与占位符](docs/rfc/binding.md#errors)。

`preHandler` 的普通异常会保留在 `getPrevious()`，对外使用 `input.preHandler` 消息键。Swoole 的协程取消、超时和退出异常原样传播。

在已安装依赖的仓库根目录执行以下命令。第一条只走订单接口，第二条覆盖 PHP 测试，第三条验证请求构造并用 Chrome 检查文档导航和交互。

```sh
vendor/bin/phpunit tests/Integration/DispatcherTest.php
vendor/bin/phpunit
node --test tests/Document/*.test.js
```

新增或修改行为时，可以从 [RFC 验收索引](RFC.md#index) 定位约定，再沿本文对应阶段检查运行时实现、文档输出与测试。
