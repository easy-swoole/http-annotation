# RFC-0001 · HTTP Annotation 5.x

**Revision 84 · 已实现**　[快速上手](README.md) · [设计与执行流程](design.md) · [完整调用示例](docs/rfc/examples.md)

5.x 用 PHP 方法签名声明请求结构，用字段注解选择来源和约束。控制器决定鉴权、业务处理和响应，组件负责把声明的输入转换成可直接调用的方法参数。

请求绑定只读取 HTTP 输入。业务代码显式获取服务，在 `#[OnRequest]` 中验证身份，通过[控制器实例属性](docs/rfc/controller.md#sharing)共享登录结果。[验证上下文](docs/rfc/validation.md#extensions)提供独立的判空和长度查询。

<a id="index"></a>
## 按业务问题查阅

| 我想确认 | 详细约定与验收 | 对应测试 |
| --- | --- | --- |
| 普通参数如何与多个根 DTO 混用，嵌套对象如何取值 | [签名与输入层级](docs/rfc/controller.md#signature) | [混合形参](tests/Binding/MixedArgumentsTest.php) |
| 父类鉴权如何继承，登录接口怎样部分豁免 | [控制器、前置处理与分发](docs/rfc/controller.md) | [HTTP 绑定](tests/Binding/HttpTest.php) |
| 路由和查询串同名时取谁，如何接收请求头、XML、上传与回调 | [请求来源与报文映射](docs/rfc/sources.md) | [分发集成](tests/Integration/DispatcherTest.php) · [同名请求头](tests/Binding/HeaderTest.php) |
| 数据库恢复、队列校验、局部更新如何复用 DTO | [DTO 构造、提交与导出](docs/rfc/dto.md) | [DTO](tests/Binding/DtoTest.php) |
| 空值、默认值、对象、列表和枚举怎样交付 | [字段绑定、类型与异常](docs/rfc/binding.md) | [绑定顺序](tests/Binding/BindingOrderTest.php) · [错误消息](tests/Binding/ParamValidateFailTest.php) |
| 哪条规则命中，分支跳过是否影响外层 | [验证器、条件分支与扩展](docs/rfc/validation.md) | [规则样例](tests/Validator/RuleTest.php) · [边界](tests/Validator/BoundaryTest.php) · [模板](tests/Validator/TemplateTest.php) |
| 如何声明不同响应、生成文档和在线调试 | [接口文档、响应与示例](docs/rfc/document.md) | [文档生成](tests/Document/DocumentTest.php) · [规则说明](tests/Document/RequestSchemaTest.php) · [重复参数](tests/Document/RepeatedInputTest.php) |
| 扫描在哪里失败，哪些状态可以跨请求共享 | [声明检查、缓存与隔离](docs/rfc/scanning.md) | [缓存](tests/Schema/CacheTest.php) · [协程隔离](tests/Binding/RequestIsolationTest.php) |
| 如何接入分发器，串联登录、订单和服务调用 | [从路由到业务调用](docs/rfc/examples.md) | [订单控制器](tests/Integration/HttpController/Order.php) |

<a id="controller"></a>
## 1. 先确定方法，再绑定参数

只有具体控制器上最终生效的公开、非静态 `#[Api]` 业务方法可以作为 action。按方法原名精确查找，未注册时直接进入 `actionNotFound()`。子类重写 action 后以新声明为准，省略 `#[Api]` 即取消对外暴露。

### 方法签名决定输入层级

只绑定显式声明的参数和 DTO 字段。5.x 不提供 `Api::requestParam`，不自动收集整包数组，也不将前置方法的公共参数合并到 action。需要完整请求体时可显式读取 `RAW_POST`。

`#[Api]` 和 `#[OnRequest]` 的形参都须标注 `#[Param]`。普通字段、多个根 DTO 和嵌套对象可以同时出现。下面假设 `SettingsDto` 只有一个 `enabled` 字段，默认来源为 JSON。

| 方法形参 | 请求体示例 | 交付方式 |
| --- | --- | --- |
| 无参数 | 无需正文 | 直接调用 |
| `#[Param] bool $enabled` | `{"enabled":true}` | 普通形参按声明顺序交付 |
| `#[Param(key: 'settings')] SettingsDto $settings, #[Param] int $id` | `{"settings":{"enabled":true},"id":7}` | 指定 `key` 的 DTO 只读取这个对象 |
| `#[Param] SettingsDto $request, #[Param] int $id` | `{"enabled":true,"id":7}` | 根 DTO 的字段直接位于顶层，形参名不进入报文 |

**仅 DTO 形参用 `key` 区分层级。** 省略 `key` 表示具体、非可空、无默认值的根 DTO，只接受 `from` 作为局部默认来源。指定 `key` 表示嵌套字段。DTO 属性始终按字段读取，省略 `key` 使用属性名。禁止引用、变长参数、交叉类型和多类型联合。普通形参共享同级校验范围，各根 DTO 独立校验和记录提交状态。详见[签名与示例](docs/rfc/controller.md#signature)。

<a id="dispatch"></a>
### 鉴权、豁免与中断

1. 找到 API 后执行类级 `PreCall`，精确匹配 `allowMethod`（默认 GET）。HEAD 不自动满足 GET。
2. 按 `order` 升序逐个绑定并立即调用有效的 `#[OnRequest]`。前一个放行后才读取下一个的参数。
3. 调用一次原生 `onRequest($action)`。放行后绑定 action 参数，执行方法级 `PreCall`，调用 action。
4. 前置步骤返回严格的 `false` 就中断。仅写响应不会中断。HTTP 的 `__hook()` 将异常交给 `onException()`，并在 `finally` 调用 `afterAction()`。

子类自动继承前置方法。重写时必须重新声明 `#[OnRequest]`，省略顺序则沿用原值。多个前置方法必须有互不重复的顺序。先检查继承和排序，再按 action 的 `ignoreOnRequest` 排除指定方法。豁免项不绑定、不执行，也不产生该接口的公共文档参数。共享鉴权结果可写入当前控制器的实例属性。

[继承与排序](docs/rfc/controller.md#inheritance) · [部分豁免](docs/rfc/controller.md#exemptions) · [分发与中断验收](docs/rfc/controller.md#dispatch)

<a id="sources"></a>
## 2. 先选来源，再处理输入

顶层字段依次检查字段 `from`、所属根 DTO 形参的 `from`、当前方法 `paramFrom`，采用第一份已声明的来源配置。每层完整覆盖下一层。仍未指定时，仅 GET、HEAD action 默认读 GET。嵌套对象或列表整体选定一次来源，子字段只读取当前对象。前置方法独立解析。

| 需要的输入 | 声明约定 |
| --- | --- |
| 查询、表单、JSON、XML、Cookie | GET、POST、JSON、XML、COOKIE 可作为方法默认来源、根 DTO 默认来源或字段来源 |
| 请求头、路径、原文、单文件 | HEADER、ROUTE、RAW_POST、FILE 只在字段上声明 |
| [同名请求头](docs/rfc/sources.md#headers) | `array`、`?array` 取指定键的全部值，其他类型取首值。空列表视为缺失，值内的逗号原样保留 |
| 多个候选来源 | 按顺序取第一个命中的键。JSON 中显式 `null`、空字符串和零均可命中。来源读取失败直接报错 |
| 同名输入 | HTTP 用 `key` 或默认 PHP 名，规则引用和业务数组始终使用 PHP 名。两类名称不相互回退 |

扫描时合并当前 action 与未豁免前置方法的正文来源。GET、HEAD 禁止正文来源。JSON、XML、表单三选一，POST 可与 FILE 共用，RAW_POST 不能与 FILE 共用。

`ParamFrom::POST` 只读取 HTTP 组件已解析的表单。`JSON` 和 `XML` 在首次读取时解析，同一次分发复用解析结果，各方法独立处理字段。JSON 顶层要求对象，复杂 XML 可交给业务处理。

例如 `from: [ParamFrom::JSON, ParamFrom::GET]` 先读到 JSON 的 `null`，就算后续把它视为缺失，也不会再使用查询串里的同名值。

[来源组合](docs/rfc/sources.md#priority) · [文件与原文](docs/rfc/sources.md#mixed) · [XML 字段映射](docs/rfc/sources.md#xml)

<a id="binding"></a>
## 3. 同层字段按什么顺序处理

HTTP 普通形参和根 DTO 使用当前方法解析好的字段来源。嵌套 DTO 和列表中的 DTO 只读取当前对象，沿用父字段命中的来源。`Dto::validate()` 在各层按 PHP 属性名读取业务数据。三者共用[逐层绑定流程](docs/rfc/binding.md#order)。

| 阶段 | 做什么 | 失败时 |
| --- | --- | --- |
| 准备 | 每个字段依次取值、预处理、匹配空值策略，再准备类型。缺键使用已检查的默认值 | 转换失败立即停止，尚未执行本层业务规则 |
| 校验 | 按声明顺序执行字段规则。同级引用可读取已准备好的其他字段 | 首条失败即停止，保留实际失败的规则 |
| 交付 | 检查可空性和列表元素约束，递归绑定子 DTO，组装最终参数 | 当前方法不调用，已执行的业务副作用不回滚 |

`preHandler` 只对已命中的非 `null` 值调用一次。随后对处理结果按严格比较先匹配 `treatAsMissing`，再匹配 `treatAsNull`，最多命中一项。原始 `null` 也参加匹配。默认值不重复预处理，转换出的 `null` 不回头匹配。

PHP 类型决定交付要求。普通数组允许关联键，`#[ListItems]` 要求连续列表并可声明元素类型。`BackedEnum` 按底层类型转换，规则按需读取底层值，业务收到枚举实例。非可空子 DTO 缺失且父层规则放行时，以空输入递归绑定，子字段仍需通过校验。显式 `null` 不触发自动创建。

[类型转换表](docs/rfc/binding.md#conversion) · [列表和默认值](docs/rfc/binding.md#lists) · [首个错误、消息键与语言选择](docs/rfc/binding.md#errors)

<a id="validation"></a>
## 4. 区分提交、可空和跳过

下面各列独立判断。`Required` 与 `Optional` 不可放在同一规则组。

| 处理后的状态 | `isMissing()` | `Required` 通过 | `Optional` 跳过 | 成功构造后 `hasProvided()` |
| --- | --- | --- | --- | --- |
| 缺失，默认值为 `null` | 是 | 否 | 是 | 否 |
| 缺失，默认值为 `10` | 是 | 否 | 否 | 否 |
| 显式 `null` 且保留 | 否 | 否 | 是 | 是 |
| 已提交 `0`、`false` 或 `''` | 否 | 是 | 否 | 是 |

每组先检查跳过条件，任一命中即结束本组。其余规则按声明顺序执行。`WhenIn` 读当前字段，`WhenFieldIn` 读同层另一个 PHP 字段。只执行选中的分支，分支跳过后继续外层。跳过不会撤销提交或放宽交付类型。

同组规则名唯一，`Required*`、`NotEmpty` 与跳过条件互斥。可空类型和默认值都不隐含 `Optional`。支持 `strict` 的内置规则默认严格比较。

[`DistinctInArray()`](docs/rfc/binding.md#distinct) 固定按转换后的类型和值判重，不提供 `strict` 参数。批量 ID 用 `ListItems(ParamType::INT)` 统一为整数，需要保留前导零的编码用 `ListItems(ParamType::STRING)`。

[数值大小比较](docs/rfc/validation.md#number)遇到超出 PHP 整数范围的纯整数字符串时校验失败。需要精确比较更大的整数时，用字符串接收并交给[自定义验证器](docs/rfc/validation.md#custom-rules)处理。

[日期比较](docs/rfc/validation.md#dates)使用 PHP 解析出的日期或时刻，保留传入校验器的字符串。需要固定输入格式时，先用 `DateFormat` 校验，再按需比较。

[规则组](docs/rfc/validation.md#groups) · [自定义验证器与模板参数](docs/rfc/validation.md#custom-rules) · [必填与跳过](docs/rfc/validation.md#presence) · [条件分支](docs/rfc/validation.md#branches) · [内置验证器对照表](docs/rfc/validation.md#rules)

<a id="dto"></a>
## 5. DTO 的三个入口与局部更新

| 入口 | 读取方式 | 预处理与业务校验 | 提交记录 |
| --- | --- | --- | --- |
| HTTP 绑定 DTO | 按来源、外部键读取 | 执行 | 按处理后的有效提交记录 |
| `SomeDto::validate($data)` | 逐层读取 PHP 属性名，忽略 HTTP 来源和别名 | 执行 | 同 HTTP |
| `new SomeDto($data)` | 从可信业务数组按 PHP 属性名恢复 | 仅转换类型和恢复结构 | 以数组中存在的键为准 |

请求 DTO 继承 `AbstractDto`，使用统一构造函数。赋值和登记提交状态完成后调用 `initialize()`。父类与 Trait 提供同层属性，子类重声明时以最终属性为准。只处理映射字段，自动补入默认值和自动创建子对象都不增加提交记录。

### 同一请求可以同时忽略、清空和写入

```php
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Validator\{InArray, Optional};

final class UpdateProfile extends AbstractDto
{
    #[Param(treatAsMissing: [null, ''])]
    public ?string $password = null;

    #[Param(treatAsNull: [''])]
    public ?string $remark = null;

    #[Param(treatAsMissing: [null], validate: [new Optional(), new InArray([0, 1], strict: true)])]
    public ?int $status = null;
}
```

| 输入 | `toArray(AbstractDto::FILTER_PROVIDED)` |
| --- | --- |
| `{}` | `[]` |
| `{"password":null,"remark":null,"status":null}` | `['remark' => null]` |
| `{"password":"","remark":"","status":"0"}` | `['remark' => null, 'status' => 0]` |

`FILTER_PROVIDED` 按构造时的提交记录筛选，`FILTER_NOT_NULL` 使用属性当前值。需要清空字段时保留 `null`。`only`、`except` 与过滤标记只影响本次、本层导出。写库前由业务限制可写字段并处理密码等敏感值。局部更新可使用普通 POST，无需专用 PATCH 状态协议。

[构造与恢复](docs/rfc/dto.md#construction) · [嵌套对象局部更新](docs/rfc/dto.md#partial) · [混合更新验收](docs/rfc/dto.md#updates)

<a id="document"></a>
## 6. 响应与文档

运行时由业务写入响应，HTTP 服务入口安排一次最终提交。组件不规定响应包装、状态码或序列化方式。文档生成使用相同的有效 action 和前置方法定义。

**同一请求参数只展示最后一份生效声明。** 先应用 `ignoreOnRequest`，再按 `order` 升序查看各 `#[OnRequest]`，最后查看 action。action 声明了该参数就以它为准，否则取最后一个声明该参数的前置方法。运行时各方法仍按自己的声明独立绑定和校验。详见[重复参数的展示规则](docs/rfc/document.md#repeated-input)。

| 需求 | 入口 |
| --- | --- |
| 说明接口、字段及规则 | `ApiGroup`、`Api`、`ParamDoc`、`ResponseField` 和[规则说明模板](docs/rfc/document.md#templates)。`RULES` 与校验消息 `MESSAGES` 独立配置，默认英文。缺少某条内置规则说明时，整条说明回退英文 |
| 描述不同状态、响应头、正文或列表项 | 可重复的 `ApiResponse`，允许同一状态码有多种结构 |
| 展示某个业务情景的具体请求和响应 | 可重复的 `ApiExample`，允许单侧示例和原始报文 |
| 生成文档 | `Document::scan()` 只收录自身声明 `#[ApiGroup]` 且有生效接口的具体控制器。`renderHtml($document)` 直接渲染已有的 `DocumentDto`，允许空分组列表。`scan2Html()` 一次完成扫描和渲染 |
| 对外路径和调试 | `pathMap` 按控制器类和方法覆盖文档路径，路由由应用注册。在线调试会发送真实请求 |

响应字段优先使用显式声明的 `type` 或 `items`，两者互斥。都省略时从 DTO 属性推断。没有类型信息时，文档保留 `type: null`，HTML 显示“未指定”。请求和响应共用[字段示例规则](docs/rfc/document.md#description)。`description` 解释字段及取值含义，`examples` 列举实际值。字段类型和示例互不推断。

“立即尝试”按[实际外部键](docs/rfc/document.md#request)展示根 DTO 的顶层字段，嵌套对象单列父键。多来源对象的子字段随父级。JSON 正文的字段选择「JSON」时保留通过检查的输入原文，包括嵌套数字的写法。选择「文本」时发送字符串。需要保留整份报文时使用原文模式。

[必填与规则说明](docs/rfc/document.md#request) · [响应结构](docs/rfc/document.md#response) · [报文示例](docs/rfc/document.md#examples) · [路径与调试](docs/rfc/document.md#paths)

<a id="boundary"></a>
## 7. 失败边界与常驻进程

| 发生位置 | 约定 |
| --- | --- |
| 运行时声明不合法 | 扫描时抛 `Annotation`，定位到声明。`AnnotationChecker::check()` 也检查未分组的控制器 |
| 文档扫描失败 | `Document::scan()` 检查入选控制器的文档声明和引用的说明文件。无入选接口时返回空分组列表 |
| HTML 渲染失败 | `renderHtml()` 读取[内置模板、样式和脚本](docs/rfc/document.md#render)。必需资源缺失、不可读或内容为空白时抛 `Annotation` 并指出路径。`scan2Html()` 依次执行扫描和渲染，任一步失败均向调用方抛出异常 |
| HTTP 方法不符 | 抛 `RequestMethodNotAllow`，由业务决定如何响应 |
| 解析、字段预处理、类型、规则或交付失败 | 抛 `ParamValidateFail`，提供方法、来源、字段路径、消息键和实际失败规则的类名及配置。捕获后可用 `formatMessage(ChineseMap::MESSAGES)` 返回中文提示。预处理异常保留原异常，协程取消、超时与退出原样传播 |
| 直接 `new` 恢复数据失败 | 抛 `InvalidArgumentException`，标明 DTO、字段及适用的列表下标 |
| 来源、业务回调、自定义规则或初始化自身抛错 | 原样传播，不重试。调用方负责回调签名、授权、资源释放与业务回滚 |

内置跨字段规则用同级 PHP 名声明。HTTP 校验失败时，`ruleParams` 中的 [`field` 和 `fields`](docs/rfc/binding.md#placeholders) 使用同级外部键，跨来源时标明来源。`SomeDto::validate($data)` 保留 PHP 属性名。

`AnnotationChecker::check(string $path): int` 检查指定文件或目录中的全部具体注解控制器，包括未分组的控制器。全部通过后返回控制器数量，未发现时返回 `0`。路径不存在或声明有误时抛出异常。

Worker 按具体类缓存首份成功定义，失败结果不缓存。并发首次使用允许重复构建。框架不把请求、交付值、控制器或错误状态写入声明缓存。

自定义验证器、`Func`、`PreCall` 和 `preHandler` 中的对象可能跨请求复用。允许有状态，开发者负责并发访问与释放引用。详见[缓存与隔离验收](docs/rfc/scanning.md#cache)。

<a id="scope"></a>
## 8. 版本与范围

运行基线为 PHP 8.2+、Swoole 6.2+ 和 EasySwoole HTTP 4.x，依赖见 [composer.json](composer.json)。对照版本为 HTTP Annotation 4.x（`ddf8b94`）与 HTTP 4.0.1（`c622d59`）。

- **暂缓** 顶层 JSON 列表、递归多维列表类型、同键多文件、无值枚举、自动日期与自定义对象转换、PHPDoc 泛型、自动响应 DTO、示例一键调试、OpenAPI 导出及文档插件。
- **明确排除** 4.x 兼容开关、DTO 对象池、额外的模式标记、按请求头猜来源、`SkipIfMissing` 以及复杂 XML 协议的自动映射。需要自定义解析时可读取 `RAW_POST`。

业务样本来自 `pay-api` 的 `App/HttpController`（`904012c`）。按各专题给出的声明、输入和可观察结果验收，项目自身的授权和持久化策略由应用决定。运行命令见 [README](README.md#本地验证)。
