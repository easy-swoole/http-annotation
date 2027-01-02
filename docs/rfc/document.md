# 接口文档、响应与示例

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

先约定调用者能看到的字段、响应和报文，再检查目录、访问路径与导出结果。调试页按用户操作发出真实请求。

[说明与字段示例](#description) · [请求字段与必填判断](#request) · [重复参数](#repeated-input) · [响应结构与媒体类型](#response) · [请求与响应情景](#examples) · [订单接口与多种响应](#orders) · [目录扫描与路径映射](#paths) · [文档对象与 HTML](#output) · [验收 · 文档与调试](#cases)

<a id="description"></a>
## 说明与字段示例

`#[Api]` 决定接口准入及请求绑定。`#[ApiResponse]` 描述预期响应，`#[ApiExample]` 描述一个具体业务情景。后两者都是可选的文档注解，可以单独使用、重复声明或全部省略。各自按声明顺序展示，状态码或标题相同也保留，不按名称、状态码或位置配对。直接继承方法时沿用其声明，重写时只取新方法上的注解。

`#[ApiGroup]` 标记具体控制器参与文档生成，并指定分组。`Admin.PayChannel.Wechat` 这样的名称在 HTML 中按 `.` 分层，结构化结果保留原名。未声明分组的控制器仍按 `#[Api]` 正常分发。文档只收录该控制器最终生效的 `#[Api]` 方法，扫描和路径规则见[文档生成](#paths)。

`ApiGroup`、`Api`、`ApiResponse`、`ApiExample` 及其请求和响应示例的 `description` 接受字符串、`Bean\Description\Text` 或 `Bean\Description\Markdown`。`ParamDoc` 与 `ResponseField` 的说明只接受字符串或 `Text`。说明均可省略。`description` 说明用途、单位和业务约定，`deprecated` 标记弃用，均只用于文档。

字符串和 `new Text('说明')` 按纯文本展示。`new Text(__DIR__ . '/intro.txt', isFile: true)` 读取文本文件，`new Markdown(__DIR__ . '/intro.md')` 读取 Markdown 文件，适合放签名说明、完整请求及成功和失败报文。示例见[响应文档](#description)。生成文档时才读取文件，文件内容不写回运行时定义。文件不可读时向文档调用方报告路径及声明位置，不影响正常 HTTP 扫描和分发。

### 请求与响应字段的说明和示例

`ParamDoc` 与[响应结构](#response)的 `ResponseField` 共用 `description`、`examples` 和 `deprecated` 的语义。请求示例写客户端提交的字段值，位于 `preHandler`、空值匹配和类型转换之前。响应示例写实际返回的字段值。弃用标记仅提示调用方，仍按原声明绑定和展示。

| `examples` 写法 | 展示结果 |
| --- | --- |
| 省略或 `[]` | 无示例 |
| `'001'`、`0`、`false`、`''` 或 `null` | 各自为一个示例，保留原类型。显式 `null` 也占一项 |
| `[0, 0.0, '0', false, null]` | 五个不同的值，按声明顺序展示 |
| `['忽略更新' => null, '清空备注' => '', '修改备注' => '测试备注']` | 三个带说明的示例，具体更新语义由该字段的输入策略决定 |
| `['wechat', 'alipay']` | 两个字符串示例。支付方式的含义写在字段的 `description` 中 |
| `[[1, 2]]`、`[[]]`、`[['id' => 1]]` | 各自只有一个示例，分别为列表、空数组、对象数据 |

最外层数组始终列举示例。按 PHP 实际键类型处理，字符串键说明单个示例的情景，整数键只表示顺序。字段类型不改变键值含义。数组或对象数据作为单个值时放在其中一项。见[支付方式和订单状态示例](../guide/document.md#response-fields)及[文档对象](#output)。整份报文及其情景使用 `#[ApiExample]`。

示例与 PHP 默认值分列。示例不参与绑定、提交记录、必填判断或默认值检查。文档生成不对示例执行预处理、转换或校验。调试时只提交用户选择提供的字段。JSON 可显式提交 `null`，表单可提交空字符串。

**文档生成与在线调试的边界**

- 文档组件只检查读取声明、展开结构、编码数据和生成展示内容所必需的条件。响应字段重名、说明文件不可读或数据无法编码时，直接报告出错位置和原因，不丢弃内容或改用其他格式。
- 示例可以展示缺少必填字段的请求、格式错误的报文，或与声明的响应结构不同的失败结果。组件不校验示例的 HTTP 协议搭配、报文合法性或业务含义，不执行绑定和验证规则，也不根据接口声明补全或改写示例。以原文提供的报文保留原文。
- 在线调试受客户端实际发送能力限制。页面可以展示 Cookie 说明，实际发送哪些 Cookie 由浏览器决定。调试限制不影响文档展示，示例也不改变真实请求的准入、解析与校验规则。

<a id="request"></a>
## 请求字段与必填判断

文档和在线调试共用运行时的字段定义及各 action 生效的前置方法列表。先按来源确定客户端能提交的内容，再判断这些输入是否必填。框架内部的交付要求仍按[绑定错误](binding.md#errors)执行。

| 来源 | 请求文档与在线调试 |
| --- | --- |
| `GET`、`POST`、`JSON` | 分别展示查询串、表单和 JSON 字段。调试正文按下表构造 |
| `XML` | 展示[XML 字段映射](sources.md#xml)的节点、属性、文本和列表元素名。调试时直接编辑完整 XML |
| `ROUTE` | 单独展示路径参数，按外部键替换[文档生成](#paths)文档路径中的 `{key}`。手写实际路径时不勾选该参数，不推断路由，不追加到查询串 |
| `HEADER` | 逐字段提示[取首值或全部值](sources.md#headers)。每个头名只填写一个原始值。有数组字段时提示调试页的单值限制和多值测试方式。预处理后交付 DTO 时仍展示子字段的结构与规则，不为子字段另设请求头输入框 |
| `COOKIE` | 展示 Cookie 名及其来源优先级。在线调试使用浏览器随请求实际发送的 Cookie，不提供覆盖其值的输入框 |
| `FILE` | 每个字段提供一个单文件选择框 |
| `RAW_POST` | 单独使用时编辑原文。与结构化来源共用时只提交一份正文，不额外生成 `body` 字段 |

**调试正文。** 文档生成时直接读取[来源优先级](sources.md#priority)已检查的 `ActionDefinition::$bodySources`，确定下表的发送方式。无需增加注解，调试的发送方式不改变服务端取值或校验。

| 有效正文来源 | 调试输入与发送方式 |
| --- | --- |
| 无 | 不发送正文，查询串等照常填写 |
| `POST`，可同时有 `RAW_POST` | 默认按字段填写，可切换到已编码的表单原文。两种模式均只发送一份 `application/x-www-form-urlencoded` 正文 |
| `FILE`，可同时有 `POST` | 只提供字段模式。即使未选文件也使用 `FormData`，由浏览器生成 `multipart/form-data` 及边界。不提交未选择的文件 |
| `JSON` | 默认按字段填写，可切换到完整原文。字段模式下没有选中任何正文键时发送 `{}`，使用 `application/json` |
| `JSON` 与 `RAW_POST` | 直接编辑并发送一份完整 JSON 文本，使用 `application/json` |
| `XML`，可同时有 `RAW_POST` | 直接编辑并发送一份完整 XML 文本，使用 `application/xml` |
| 只有 `RAW_POST` | 直接编辑原文，默认 `text/plain`，允许手动指定 `Content-Type` |

只发送当前模式的内容。原文模式保留用户输入的完整正文，包括空串，不解析、不追加字段或补成 `{}`。需要保留整份报文的键顺序、签名覆盖的空白、重复表单键或百分号编码时使用原文模式。

**JSON 正文的字段模式。** 未勾选的字段省略。选择「文本」时按 JSON 字符串编码，选择「null」时发送 `null`。选择「JSON」时，输入必须是一个合法的 JSON 值。检查通过后直接使用该字段的原文，保留 `0.0`、`1e0` 及对象和列表中的数字写法。调试页只组装勾选字段的外层结构，对字段名做 JSON 转义。服务端仍按[绑定顺序](binding.md#order)解码、匹配和转换。

**字段输入检查。** 选择「JSON」时仍检查解析结果，包括对象与列表中的数字。整数超出 JavaScript 安全范围（±9007199254740991）时提示字段并停止发送。需要提交超出该范围的 JSON 数字时使用正文原文模式。查询串和表单可直接输入文本，选择「JSON」时仍按解析结果展开。

字段模式下，GET、POST 表单和 multipart 的文本字段无法表达 `null`、空列表或空对象。`ids=` 表示空串，`ids[]=` 表示含一个空串的列表。遇到无法表达的值时，即使嵌套在内部，也应提示具体位置并停止发送。仅勾选的字段参与检查。同一来源的父对象和子字段不能同时填写，JSON 字段模式也遵循此约定。不同来源可以使用同名键。直接填写表单或 JSON 原文时不检查原文结构，查询串仍独立处理。

查询串和表单文本分别按展开后的完整键名查重，限本次发送。两个输入都生成 `settings[name]` 时提示重复并停止发送。GET 查重包含手写地址中已解码的查询键。保留原查询串的编码、顺序和已有重复键，不重新序列化。文件不占用文本键名。调试页不模拟 PHP 对点号、空格等字符的改名行为。

<a id="repeated-input"></a>
### 多个方法声明同一请求参数

**以当前接口执行顺序中最后一个声明该参数的方法为准。** 文档生成按[继承与排序](controller.md#inheritance)和[接口豁免](controller.md#exemptions)确定的顺序处理，无需执行请求。先看生效的 `#[OnRequest]`（`order` 从小到大），再看 action。后续方法没有声明该参数时，保留已有定义。

按签名展开普通形参和根 DTO 的顶层属性。**有序候选来源相同，且每个来源的实际读取位置都相同**，才视为同一参数。按外部键和 XML 读取位置比较，只有顶层请求头名称忽略大小写。PHP 内部名称和说明文字不参与判断。同一方法内的[重复映射](sources.md#keys)仍按扫描规则处理。

`scan()` 的 `request.fields`、HTML 参数表和「立即尝试」共用最后一份完整定义，包括所属方法、类型、必填性、默认值、预处理标记、规则、说明、示例及子字段。早先的声明不参与合并，也不补齐最后一份声明省略的内容。各字段按保留下来的声明顺序展示。

**运行时各方法独立绑定与校验。** 前置方法仍可先失败或中断请求。例如前置方法要求 `X-Token` 必填，action 将其声明为可选，文档显示可选，缺少请求头时仍在前置方法失败。开发者应让最终声明准确反映调用要求。

### 字段展示与调试输入

根 DTO 没有独立的请求键，说明和示例取自属性的 `ParamDoc`。同级规则中的字段名按各自校验范围解析。带 `key` 的 DTO 形参和 DTO 内部的对象字段均保留外层键。

按最终声明的读取顺序展示有效来源，保留外部键、类型、缺键时实际使用的默认值（如[DTO 构造](dto.md#construction)的 `roleIds` 展示为整数列表 `[1, 2]`）、`treatAsMissing` 与 `treatAsNull` 的匹配值，区分数字、字符串及枚举成员。不同声明的候选来源仅部分重合时，参数表分别展示，调试时同一来源的相同路径只填写一次。可以用原文模式指定正文。有 `preHandler` 时标明先预处理、后匹配。`ParamDoc` 说明与示例展示原始输入，PHP 类型展示最终交付要求。例如[来源验收](sources.md#cases)的 `permissions` 提交 JSON 字符串，方法接收 `array`。文档不执行处理器，也不推断用户函数的行为。

**调试按原始输入发送。** GET、POST 表单和 JSON 的字段模式按声明类型选择初始格式。普通 `array`、`#[ListItems]` 列表和嵌套 DTO 默认选「JSON」，其余字段默认选「文本」。展示的字段带 `preHandler` 时优先选「文本」。用户可以手动切换格式。

带 `preHandler` 的对象或列表只提供自身输入。GET 和表单中，文本按单值发送，JSON 对象和数组展开成多个键。

参数表保留交付类型、枚举成员及规则。未配置处理器时可提供枚举选项，选中后按来源填写底层值。有处理器时可按原始格式填写，例如[字段预处理](binding.md#handler)中的 `"SUCCESS"` 或 `"1,2"`。调试器不执行处理器，也不根据枚举或规则改写输入或阻止提交。

多来源字段只标记一次必填性。顶层字段用 `→` 标明来源优先级。多来源的嵌套对象和列表整体选择一次来源，子字段标记「随父级」。若 XML 属性或文本的读取位置与其他来源不同，顶层列出 `XML.@id → GET.id`，子字段用 `XML.orders[].@id / GET.orders[].id` 列出路径差异。「立即尝试」只在顶层提示优先顺序，不暗示子字段可以各自回退。[前置方法示例](controller.md#hooks) `FormAdminBase` 的 `admin_session` 是一个必填字段，依次查找 `COOKIE → POST → GET`。任何一处提供有效会话即可满足要求，前提是更高优先级的来源均缺键。Cookie 为空串时直接校验该空串。调试时可以填写候选的表单或查询串字段。若浏览器同时发送了同名 Cookie，它仍然优先，调试器不替换或清除它。

HTTP Router 决定 URL 是否匹配，字段必填只描述进入控制器后的绑定要求。仅替换最终 URL 路径中的 `{key}`，同名占位符全部替换。按路径段编码输入值，保留后缀。查询串和片段不参与替换。勾选的 ROUTE 键未匹配路径占位符时，提示修改地址或取消勾选，停止发送。同名 GET 字段单独生成查询串。即使 `ROUTE` 字段有默认值，模板中缺少必填路径值时也要提示填写并停止发送。`0` 和 `"0"` 均为有效路径值。

分开展示**缺键时的交付值、PHP 类型是否可空、必填条件和其他校验规则**。可空或有默认值只说明类型允许的交付方式，仍需满足业务校验。下表适用于按键读取的字段。

| 声明或条件 | 展示 |
| --- | --- |
| 按键读取的客户端字段非可空、无默认值且无法自动创建 | 必填，包括单文件 `UploadFile`。跳过业务规则仍须满足交付要求 |
| 可空字段或有默认值的字段，无额外约束 | 可选 |
| 非空默认列表带有 `ListItems` 元素校验规则 | 无其他必填条件时标注“受校验规则限制”。不试跑元素规则。默认值为 `[]` 或 `null` 时没有元素可校验，按字段自身约束判断 |
| 允许自动创建的非可空嵌套对象 | `autoCreate` 单独保存。HTML 将这类对象的“可省略”显示为“自动创建”，保留条件必填和受限提示。子字段在对象参与绑定时校验，列表按元素校验。自动创建时也会因必填子字段缺失而失败。外层 `Required` 或 `NotEmpty` 拒绝缺键时不标注自动创建 |
| 最外层无条件执行的 `Required` | 必填，即使有默认值 |
| `WhenIn` 或 `WhenFieldIn` 分支中的 `Required` | 保留分支条件。基础约束已要求必填时仍标必填，否则展示条件必填 |
| `RequiredIf`、`RequiredWith`、`RequiredWithout` | 基础约束已要求必填时仍标必填，否则展示条件必填。触发时要求实际提供非 `null` 值，空串和空列表的限制另看 `NotEmpty` 等规则 |
| `NotEmpty` | 标明非空要求，结合默认值说明缺键时的值 |
| 其他规则可能拒绝缺键后的值或显式 `null` | 保留规则及执行条件。无法静态确定能否通过时标注“受校验规则限制” |

**`RAW_POST` 读取完整请求体，空正文按 `''` 处理。** HTML 在字段旁提示这一点。没有普通校验规则时，以下三种情况标为“可省略”，其余标为“受规则限制”。有普通校验规则时统一标为“受规则限制”，例如 `Required` 允许空串，`NotEmpty` 拒绝空串。文档生成时不试跑规则。

| 空串匹配的输入策略 | 可省略的条件 | 空正文示例 |
| --- | --- | --- |
| `treatAsMissing: ['']` | 有默认值或类型可空 | `int $body = 42` 交付 `42`。无默认值的 `string $body` 报 `field.missing` |
| `treatAsNull: ['']` | 类型可空 | `?int $body = 42` 交付 `null`。`string $body = 'default'` 报 `field.null` |
| 均未命中 | `string` 或 `?string` | `string $body` 交付 `''`。`?int $body = null` 仍报 `type.int` |

**按键读取的字段示例。** 右列是运行时验收结果。文档生成器只读取声明，不试跑验证器、调用 `Func`、构造 DTO 或读取容器。

| 字段与规则 | 文档展示 | 缺键时的实际结果 |
| --- | --- | --- |
| `?int $amount = null`，`Min(1)` | 类型可空，缺键补 `null`，受 `Min(1)` 限制 | `Min(1)` 失败 |
| `int $amount = 0`，`Min(1)` | 缺键补 `0`，受 `Min(1)` 限制 | `Min(1)` 失败 |
| `?int $amount = null`，`Optional()`、`Min(1)` | 可省略，解析值为 `null` 时跳过，其他值至少为 1 | 交付 `null` |

例如 `#[Param] #[ListItems] public ?array $items = [];` 允许省略，也接受显式 `null`。若最外层额外声明 `Required`，则必须提供非 `null` 的值。列表文档分别展示容器可空性、元素类型和元素规则。

[规则组](validation.md#groups)的 `CredentialRequest` 中，`certificate` 应展示为“`mode=1` 时必须提交，其他模式允许缺键或 `null`”。生成文档时保留外层跳过条件及 `then`、`else` 的归属，不将分支中的 `Required` 提升到字段最外层。复杂组合按声明展示，无需推导所有输入的逻辑等价式。

### 按规则组生成说明

`Document\RuleDescription` 只读访问扫描后的 `RuleGroup`。字段规则与 `ListItems::$validate` 分别展示。每组先列出跳过条件，任一命中只结束本组。再按原顺序列出普通规则和分支，分别保留 `then`、`else` 的条件和子组。只声明 `else` 时写明未命中的条件。分支之后的规则仍列在外层。文档遍历两个分支，不调用 `select`、`shouldSkip` 或 `validate`。本节以 `ChineseMap::RULES` 展示中文说明。

| 声明 | 客户端看到的约束 |
| --- | --- |
| `RequiredIf('mode', 0)` | 实际设置 `mode` 且其值为 `0` 时必须提交本字段，默认值不触发 |
| `WhenFieldIn('mode', [0], then: [new Required()])` | `mode` 生效值为 `0` 时必须提交本字段，含缺键补入的默认值 |
| [规则组](validation.md#groups) `range` 的 `GreaterThanField('minPrice')` | `max-price` 必须大于 `min-price` |
| `InArray([0, 0.0, '0', false, null])` | 允许值为 `[0, 0.0, "0", false, null]`。按转换后的值严格比较，仅在 `strict: false` 时另标“宽松比较” |

规则说明按同级 PHP 字段名定位目标，按[外部键](sources.md#keys)展示目标的外部位置。同层有同名键时加上来源限定，多来源按候选顺序分别展示。例如，XML 同名属性与子元素分别写作 `@id`、`id`，当前节点文本写作 `#text`，其他来源仍用普通外部键。嵌套引用限于当前对象或列表元素。展示路径不改变取值方式或规则声明。

`Func` 和未配置说明的自定义规则显示“自定义校验”，自定义跳过条件显示“满足自定义条件时跳过本组”。业务可在字段说明中解释用途，复用规则可按 `ruleName()` 配置文档模板。生成结果不包含回调名、规则对象或内部状态。模板见[规则说明模板](#templates)。

只有内置比较规则的 `strict: false` 自动追加“宽松比较”。自定义规则和跳过条件的同名属性由业务定义，文档生成器不主动读取它来推断比较方式。

<a id="templates"></a>
### 规则说明模板

`Config::setRuleDescriptions(array $map = EnglishMap::RULES, array $overrides = []): void` 只设置当前文档的规则说明。`getRuleDescriptions()` 返回配置好的 `RuleDescription` 实例。切换语言不改变 HTML 界面、字段描述或接口错误响应。

按 `ruleName()` 优先使用业务覆盖，其次使用指定语言表。两者都没有某条内置规则时，这条说明连同辅助词一起使用 `EnglishMap::RULES`，其他规则仍用原语言。业务覆盖或指定语言表已提供主模板时，使用当前语言的辅助词，缺少哪个就用对应的英文词。

`RULES` 中以 `@` 开头的键由框架保留。`@default` 和 `@default.skip` 分别用于没有说明的自定义验证器和跳过条件，`@loose` 表示宽松比较，`@unlimited` 表示不限，`@separator` 连接多个关联字段。校验失败消息表 `MESSAGES` 仍用 `default` 作为通用提示。

内置规则按 `EnglishMap::RULES` 的占位符确定可公开的 `params`。例如 `Min` 的英文模板是 `Must be at least {min}`，中文模板是“最小值为 {min}”。覆盖说明时省略 `{min}` 仍保留下限，新增占位符也不扩大公开范围。自定义规则按实际采用的模板提取参数，无需实现文档接口。

只读取上述占位符引用的 `public readonly` 配置，不访问私有属性。`errorMsg`、回调和子组不作为模板参数。动态时间阈值保留声明的表达式。同级引用按[请求文档](#request)展示外部键。

未在 `$overrides` 覆盖对应规则时，内置说明把 `IsFile` 的 `maxSize: null`、`allowExt: []` 以及 `IsUrl` 的 `schemes: []` 显示为 `unrestricted`（中文为“不限”）。`maxSize: 0` 仍显示为 `0`。结构化 `params` 和业务覆盖模板保留原值，其他规则的 `null` 和 `[]` 仍按原义展示。

字段示例沿用 `normalizeExamples()` 和 `text()`。公开的规则比较值、`treatAsMissing` 和 `treatAsNull` 使用 `matchValue()`。`params` 保留结构化值，模板插入对应的展示文本。HTML 直接使用生成的文本，避免前端把 `0.0` 显示为 `0`。

文档说明和验证失败消息各自维护模板，关联字段的[占位符含义](binding.md#placeholders)按用途区分。[模板完整性测试](../../tests/Validator/TemplateTest.php) 检查每个内置规则都有文档说明，能独立报错的验证器还有失败消息，并核对占位符。跳过条件和分支无需独立失败消息。生成结果不写回扫描缓存，文档层不另建请求定义缓存。验收见[文档与调试验收](#cases)。

<a id="response"></a>
## 响应结构与媒体类型

`ApiResponse` 描述完整响应，可单独说明状态码、响应头、媒体类型或正文结构。业务决定序列化、写入和重定向。框架不调用响应类构造器，不根据 `writeJson()` 或返回值追加包装字段，也不检查实际输出。响应类可使用普通 PHP 类，无需继承 `AbstractDto`。

响应注解位于 `Attributes`，枚举位于 `Enum`。媒体类型可用常见枚举或自定义字符串，例如 `'application/vnd.api+json'` 或带参数的 `'text/plain; charset=utf-8'`。省略时不从 DTO 推断格式。

[ApiResponse](../../src/Attributes/ApiResponse.php) · [ResponseField](../../src/Attributes/ResponseField.php) · [ContentType](../../src/Enum/ContentType.php) · [ResponseType](../../src/Enum/ResponseType.php)

响应类属性与内联 `ResponseField` 都按[字段声明](binding.md#attributes)处理说明、示例和弃用标记。`name`、`type`、`items` 只描述响应结构。同一个 PHP 属性同时用于请求和响应时，两个方向各自读取声明，不互相填补。

**位置参数。** `ResponseField` 的第一个参数始终是输出名。属性类型已足够时写 `#[ResponseField] public OrderStatus $status;`，需要指定类型时写 `#[ResponseField(type: OrderStatus::class)] public int $status;`。内联字段写 `new ResponseField('status', type: OrderStatus::class)`。`#[ResponseField(OrderStatus::class)]` 会把类名用作输出名，框架不根据字符串内容猜测用途。

`headers` 为响应头名称到业务说明的映射（`array<string, string>`），例如 `['Set-Cookie' => '登录会话，有效期两小时']`。具体值放入[报文示例](#examples)的响应示例。`statusCode` 表示 HTTP 状态，省略时保持未知，与正文中的业务码无关。

| 声明 | 文档展示 |
| --- | --- |
| `#[ApiResponse(CreateOrderResponse::class)]` | 根对象，字段路径如 `id`。同一类也可配合 `contentType: ContentType::XML` 描述数据字段，XML 节点写法见具体报文 |
| `#[ApiResponse(OrderStatus::class)]` | 根枚举，`type` 为 `int`，`enum` 列出三个成员。实际响应可以是 `1` |
| `#[ApiResponse(items: CreateOrderResponse::class)]` | 根对象列表，路径如 `[].id` |
| `#[ApiResponse(schema: [new ResponseField('result', items: CreateOrderResponse::class)])]` | 根对象中有一个列表，路径如 `result[].id` |
| `#[ApiResponse(schema: [new ResponseField('status', type: OrderStatus::class), new ResponseField('order', type: CreateOrderResponse::class)])]` | 内联对象含枚举字段 `status` 和对象字段 `order`，展开 `order.id` |
| `#[ApiResponse(items: ResponseType::INT)]` | 整数列表，如 `[7, 42]` |
| `#[ApiResponse(items: ResponseType::STRING)]` | 字符串列表，如 `["alipay", "wechat"]` |
| `#[ApiResponse(items: OrderStatus::class)]` | 枚举列表，如 `[0, 1]`。展示[类型转换](binding.md#conversion)的整数类型及全部成员 |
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

`#[ApiResponse(MerchantResponse::class)]` 复用[类型转换](binding.md#conversion)的 `PayChannel` 和[订单响应示例](#orders)的 `CreateOrderResponse`。以下是一个实际响应示例。

```json
{"roleIds":[7,42],"channels":["alipay","wechat"],"orders":[{"id":1001,"orderNo":"ORDER20260001"}],"channelInfo":{"cId_7":{"code":"wechat"}}}
```

文档以 `fields` 描述对象属性，以 `items` 描述列表元素。普通数组的 `items` 为 `null`，不根据示例或 PHPDoc 推断类型。生成结构见[文档对象](#output)。

`orders` 是连续列表，`channelInfo` 用动态键查找，显式声明为 `ResponseType::OBJECT`，以说明和示例展示键名及值。文档不把 `cId_7` 当作固定属性，也不推断所有值的类型。若协议要求空时也返回 `{}`，由业务在序列化时保证。

按下表顺序确定**对象内字段**的类型。属性的 PHP 类型单独提供可空性。有 PHP 类型时 `nullable` 为 `true` 或 `false`。无类型属性和内联字段的 `nullable` 为 `null`，HTML 标注“可空性未知”。显式指定输出类型不改变可空性，`examples` 不参与类型推断。业务控制实际序列化，文档不据此承诺某个键一定出现。

| 响应声明 | 文档结果 |
| --- | --- |
| `items` | 按根列表的规则展开元素。PHP 属性的可空性只描述整个列表，不推断元素是否允许 `null` |
| `type` 为类名 | 具体 `BackedEnum` 展示底层类型及成员，响应 DTO 展开对象属性。内联字段与类属性遵循同一规则 |
| `type` 为 `ResponseType` | 使用指定类型，不再从 PHP 类型推断枚举成员或子字段。可描述日期或自定义序列化后的值 |
| `int`、`float`、`string`、`bool`、`array` 及其可空形式 | 按 PHP 类型展示，普通数组不猜测元素类型 |
| 具体 `BackedEnum` 或其可空形式 | 展示底层 `int` 或 `string`、可空性及成员，见[文档对象](#output) |
| 响应 DTO 类或其可空形式 | 递归展开该类的 `ResponseField` 属性 |
| 内联字段或无 PHP 类型的属性，且未声明 `type` 和 `items` | 保留 `type: null` 和 `nullable: null`，HTML 分别显示“未指定”和“可空性未知”。提供示例也不改变这两个值 |
| 其余无法推断的类型，包括多种非空类型的联合、日期和无值枚举 | 生成文档时报 `Annotation`，指出字段并要求显式声明文档类型 |

例如 `#[ResponseField(description: '订单状态')] public ?OrderStatus $status;` 推断为可空整数，并展示 `Pending`、`Paid`、`Refund` 对应的值。若业务返回成员名，显式声明 `#[ResponseField(type: ResponseType::STRING)]`。根值或列表元素按成员名输出时，同理用 `schema: ResponseType::STRING` 或 `items: ResponseType::STRING`。组件只生成文档，不改写实际响应。

**响应字段展开。** `ResponseSchema` 只在生成文档时检查以下约定。声明错误抛出 `Annotation`，指出所属接口和出错位置。

- 内联字段列表的每一项必须是具名 `ResponseField`，同层名称唯一。显式类名须指向具体有值枚举或可展开的响应类。
- 响应类按[DTO 继承](dto.md#inheritance)的最终属性原则收集公开、非静态的 `#[ResponseField]` 属性，包含继承和 Trait 引入的属性。子类同名重写只取最终声明，重写时省略标记即取消映射。省略 `name` 时取 PHP 属性名，同层按输出名查重，不跨层查重。
- 每个需要展开属性的响应 DTO 至少有一个公开、非静态且标有 `#[ResponseField]` 的属性。
- 只沿当前展开路径检查循环。再次遇到同一响应类时，保留当前字段及其类型、可空性和说明，停止展开该字段的子属性。退出该层后，其他分支仍可完整展开同一个类。请求 DTO 的循环仍按[DTO](dto.md#fields)拒绝。

例如 `MenuResponse` 包含 `id` 和标有 `#[ResponseField(items: MenuResponse::class)]` 的 `array $children`。文档展示 `id` 和 `children` 对象列表，在 `children` 处停止。此约定不限制业务实际返回的菜单层数。

**同一状态码下的权限差异。** 同一接口可以依次声明以下两种成功响应。是否返回详细信息由业务鉴权和输出逻辑决定，文档按声明顺序保留两种结构。

```php
#[Api]
#[ApiResponse(
    schema: [new ResponseField('merchantId', type: ResponseType::INT), new ResponseField('appId', type: ResponseType::STRING)],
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

### 实际响应的处理边界

| 调用或返回值 | 结果 |
| --- | --- |
| action 只返回 `'/target'`、数组或 DTO | 不再次分发，不自动序列化或写入正文 |
| 业务调用 `$this->writeJson(201, $result)` | 使用 HTTP 的 JSON 响应。编码异常按[执行顺序](controller.md#dispatch)传播，调用方处理写入失败 |
| 业务调用 `$this->response()->redirect('/target')` | 由 HTTP 设置重定向状态和 `Location`，当前请求不再匹配另一条路由 |
| Router 的回调返回非空控制器路径 | HTTP 在创建控制器前选择目标，保留本次匹配的路由参数。回调已自行输出时应停止分发 |

应用只安排一个最终提交方。使用框架服务入口时沿用其提交逻辑，自行接入 Swoole 时见[调用示例](examples.md#router)。

<a id="examples"></a>
## 请求与响应情景

`Attributes\ApiExample` 把同一情景的请求和响应放在一起。`title` 用于区分情景，`description` 可说明触发条件，每一侧还能单独解释报文。可只给一侧，两侧都省略时生成文档报 `Annotation`。[字段声明](binding.md#attributes)的字段级 `examples` 仅随字段展示，不会被自动拼成整份报文。

报文类型位于 `Bean\Example`。`route` 与 `query` 按外部键分别展示路径值和查询参数，不覆盖接口的路径或来源。`headers` 保存实际头值，类型为 `array<string, string|list<string>>`。一项有多个值时逐行展示，尤其是 `Set-Cookie`。未声明的状态码、请求头和字段不从接口、响应声明或其他示例补入。

[ApiExample](../../src/Attributes/ApiExample.php) · [RequestExample](../../src/Bean/Example/RequestExample.php) · [ResponseExample](../../src/Bean/Example/ResponseExample.php) · [ExampleBody](../../src/Bean/Example/ExampleBody.php)

六个便捷类沿用两个基础类的构造器，只声明各自的 `DEFAULT_CONTENT_TYPE`。[ExampleBody](../../src/Bean/Example/ExampleBody.php) 提供共用的正文读取和编码逻辑。

| 请求类与响应类 | 默认媒体类型 | 数组正文 |
| --- | --- | --- |
| `RequestExample`、`ResponseExample` | 未指定 | 无默认编码，提供原文或由子类实现编码 |
| `JsonRequestExample`、`JsonResponseExample` | `ContentType::JSON` | 按 JSON 编码 |
| `FormRequestExample`、`FormResponseExample` | `ContentType::FORM_URLENCODED` | 按 URL 编码表单处理 |
| `XmlRequestExample`、`XmlResponseExample` | `ContentType::XML` | 不自动生成 XML，提供原文 |

- **正文。** `null` 表示未提供正文，`''` 表示提供空串。字符串和 `Text` 内容始终按原文展示，不解析、裁剪或重新排版。JSON 的 `'null'`、`'{}'`、`'100.00'` 和 `'"success"'` 均可直接写成原文。可用 `new Text(__DIR__ . '/examples/notify.xml', isFile: true)` 延迟读取文件。
- **编码。** 只有数组才调用示例类的数组编码逻辑。表单沿用 `http_build_query` 的行为，`null` 和空数组字段会被省略。需要保留原始顺序、重复键、空白或签名覆盖的字节时用原文。没有数组编码能力时直接报告错误。
- **媒体类型。** 示例中已有 `Content-Type` 头时保留原值，名称忽略大小写。否则依次使用显式 `contentType`、类默认值。均未指定就不添加。覆盖媒体类型不改变数组编码方式。`ApiResponse::headers` 中的说明不参与该选择。
- **展示。** 示例采用[失败边界](../../RFC.md#boundary)的边界，允许错误报文和协议搭配。只展示声明的内容，不执行请求、不模拟响应，也不把示例自动填入[请求文档](#request)的调试表单。
- **状态标识。** 响应结构、报文标题和在线调试结果只显示 HTTP 状态码，以颜色区分 2xx、3xx 和 4xx/5xx，不追加业务成败文案。未给状态码的报文按内容标注“仅请求”“仅响应”或“请求与响应”。业务结果由情景标题或说明表达，页面不解析正文判断业务成败。

### 登录与支付通知

同一登录接口可以分别说明会话头的用途和报文中的具体值。支付通知可以只展示响应，也可以配对展示 XML 请求和纯文本响应。以下方法放在已分组的注解控制器内，省略业务实现。

<details>
<summary>查看代码 · 登录响应头与支付通知的报文示例</summary>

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

</details>

<a id="orders"></a>
## 订单接口与多种响应

下面是一组独立的 5.x 示例，展示查询参数、请求头、JSON、嵌套 DTO 和对象列表。代码省略命名空间和导入，不依赖上文同名示例。

<details>
<summary>查看代码 · 订单控制器、请求 DTO 和响应字段声明</summary>

```php
#[ApiGroup('订单管理', description: '查询和创建订单')]
class OrderController extends AnnotationController
{
    #[Api(description: '订单列表')]
    #[ApiResponse(OrderListResponse::class, contentType: ContentType::JSON)]
    #[ApiExample(title: '查询第二页', request: new RequestExample(query: ['page' => 2]))]
    public function list(#[Param] OrderListRequest $request): void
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
    public function create(#[Param] CreateOrderRequest $request): void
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

</details>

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

文档中 `items[].quantity` 展示购买数量、类型 `int`、默认值 `1`、示例值 `2` 和最小值 `1`。列表响应中的 `items[].id` 与创建响应中的 `id` 均为 `int`，示例值为 `1001`。[文档对象示例](#output)直接使用此控制器生成文档。

### 同一份订单列表的两种响应

以下两个 action 共用 `CreateOrderResponse` 的字段定义。示例用空列表展示实际输出，业务可以换成查询结果。

<details>
<summary>查看代码 · 同一列表直接输出或包在 result 中</summary>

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

</details>

`rows` 输出 `[]`，`wrapped` 输出 `{"code":200,"result":[],"msg":null}`。共用的外层结构由业务响应类声明，重写 `writeJson()` 后按实际格式调整声明。

<a id="paths"></a>
## 目录扫描与路径映射

加载应用的自动加载器后，直接指定控制器目录，无需逐个注册控制器。以下示例相互独立。

```php
use EasySwoole\HttpAnnotation\Document\Document;

$document = new Document(EASYSWOOLE_ROOT . '/App/HttpController');
$result = $document->scan(); // DocumentDto
echo $document->renderHtml($result);
```

`Document::__construct(string $directory, string $controllerNameSpace = 'App\HttpController')` 的第一个参数也接受单个 PHP 文件。第二个参数是控制器根命名空间，与 HTTP 的 `namespacePrefix` 对齐。只扫描子目录时仍使用完整的根命名空间。

```php
$document = new Document(
    directory: EASYSWOOLE_ROOT . '/Application/Controller/Api/Admin',
    controllerNameSpace: 'Application\Controller',
);
$result = $document->scan();
```

1. 复用[声明检查](scanning.md#discovery)的 `ControllerScanner::classes()` 发现指定目录或文件内的具体注解控制器。文档入口不再自行加载目录中的文件。
2. 仅对自身声明 `#[ApiGroup]` 的控制器调用 `ControllerSchema::get()`。按[接口准入与重写](controller.md#api)收录该类最终生效的 `#[Api]`，无需额外遍历父类。入选控制器的声明错误直接抛出。
3. 从 `ControllerSchema::get($class)->actions` 读取每个接口的 `onRequests` 和 `method`，按签名展开普通形参和根 DTO 属性，按[重复参数规则](#repeated-input)选出每个参数的最终声明，嵌套结构复用 `DtoSchema`。`RequestSchema` 按 PHP 名定位最终方法的 `ReflectionParameter` 或所属 DTO 的 `ReflectionProperty`，按需实例化 `ParamDoc`。继承未重写时沿用原声明，重写后只读新声明。已豁免的前置方法不参与当前接口的字段文档生成。无需重新解析绑定规则或计算豁免。生成文档不实例化控制器，不触发 `__hook`，也不初始化 Router。
4. 通过具体控制器的反射按 action 原名取得最终方法，分别遍历 `getAttributes(ApiResponse::class)` 与 `getAttributes(ApiExample::class)`，在文档生成时调用 `newInstance()`。用 `ResponseSchema` 展开结构，用示例自身的方法读取正文。只处理入选接口，失败时指出控制器、方法和对应的声明或字段位置，保留原始异常。

文档扫描会跳过未分组的控制器。需要检查全部运行时声明时，先独立调用 [`AnnotationChecker::check($path)`](scanning.md#discovery)。即使检查数量大于 `0`，`scan()` 也可能返回 `groups === []`。

例如[前置方法示例](controller.md#hooks) `FormOrders::list` 展示会话 `admin_session`、页码 `page` 和关键字 `q`，不展示 PHP 形参名 `session`、`keyword` 或控制器属性 `who`。

### 默认路径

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

### 用 pathMap 指定对外路径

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

调试时填写 `id=123`，发送 `GET /passage/detail/123.html`。`ROUTE.id` 由 HTTP 捕获，绑定后 `$passageId` 为整数 `123`。调试器只识别简单的 `{key}`。例如[路由](examples.md#router) Router 使用 `/orders/{id:\d+}`，文档给 `Order::detail` 和 `Order::update` 都配置 `/orders/{id}`，匹配约束仍由 Router 执行。

<a id="output"></a>
## 文档对象与 HTML

`Document::scan(): DocumentDto` 返回一个只读文档 Bean。以下三个类位于 `EasySwoole\HttpAnnotation\Document\Bean`，直接用构造器接收生成结果。它们独立于请求 `AbstractDto`，不参与参数绑定、校验或提交状态记录。

[DocumentDto](../../src/Document/Bean/DocumentDto.php) · [GroupDto](../../src/Document/Bean/GroupDto.php) · [ApiDto](../../src/Document/Bean/ApiDto.php)

<a id="navigation"></a>

### 分组与导航

每个入选的具体控制器对应一个 `GroupDto`，`controller` 为完整类名，`action` 为声明原名，`method` 为 HTTP 方法字符串（如 `'GET'`）。`scan()` 保留平铺列表，未收录接口时 `groups` 为空列表。每次生成独立结果，不持有扫描定义、回调或可变的 `Config`。

**分组唯一性。** 同一次扫描中，只有自身声明 `#[ApiGroup]` 且有生效 action 的具体控制器占用完整分组名。按声明原名区分大小写，不要求与类名或命名空间一致。同名时 `scan()` 和 `scan2Html()` 均抛出 `Annotation`，指出完整分组名和双方具体类名，即使 action、HTTP 方法或路径不同。不同完整分组可有同名 action。检查不影响 `AnnotationChecker`、HTTP 分发或其他扫描。

**目录与说明。** HTML 按 `.` 分层。`Admin` 可有自己的接口和说明，并包含 `Admin.PayChannel.Wechat` 等后代。仅作为路径前缀的目录没有说明页。各层说明互不继承、合并或重复展示。每个目录依次展示分组说明、直属接口和子目录，不依赖父子控制器的扫描先后。目录名只负责折叠，项目名只作标题。

| 页面 | 入口与内容 | 链接示例 |
| --- | --- | --- |
| 项目说明 | 有内容时在侧栏顶部独立展示，作为默认首页 | `#project` |
| 分组说明 | 有内容时固定为所属目录第一项，先于接口与子目录。接口页顶部的分组名也可点击 | `#group/Admin.Order` |
| 接口详情 | 保留请求路径下的接口说明、参数、响应、报文示例和立即尝试 | `#api/Admin.Order/create` |

未指定链接时，优先展示项目说明，否则展示扫描顺序中的首个接口，两者都没有则显示“暂无接口”。说明页不显示接口参数和调试入口。无效链接（含旧数字下标）提示页面不存在，不自动打开其他接口。

**文档内链接。** 按完整分组名和 action 名分别进行 URL 编码，保留分隔符 `/`。生成顺序和 `pathMap` 不影响链接，重命名分组或方法会改变链接。Markdown 可直接写 `[订单说明](#group/Admin.Order)` 或 `[创建订单](#api/Admin.Order/create)`。不自动为 Markdown 标题生成锚点或目录。

页面面向桌面开发，最小布局宽度为 960px。侧栏固定宽度 280px，搜索框保持可见，目录独立滚动。菜单单行展示 HTTP 方法与 action 名，过长时省略。完整路径可搜索，在详情标题和菜单悬停提示中可见。搜索覆盖项目、分组和接口各自的说明正文。说明仅匹配所属页面，不扩展至子级或字段说明。搜索只筛选菜单，当前正文保持不变。Markdown 表格、引用和列表使用说明区独立样式。切换页面时定位当前菜单，保留无关分组的折叠状态。

**项目配置。** `Config::setProjectName(string $name)`、`setHost(string $host)` 和 `setDescription(string|Text|Markdown $description)` 分别设置项目名、调试服务地址和公共说明。未配置时对应属性为 `null`。项目说明与分组、接口说明沿用[注解约定](controller.md#attributes)的规则。`host` 只在调试时作为服务地址前缀，与 `path` 之间保留一个斜杠。未设置时按页面同源地址请求。`pathMap` 仍只决定 `path`，不写入服务地址。

`description` 为按[注解约定](controller.md#attributes)读取后的内容，未声明时为 `null`。仅 Markdown 说明的 `isMarkdown` 为 `true`。请求和响应字段沿用各自的结构化数组。

**JSON 导出。** 生成结果时将结构化数据中的框架枚举转换为文档字符串，例如 `ParamFrom::JSON` 写作 `'JSON'`。字段和规则的展示数据只保留可编码的值，不带反射对象、运行时定义、验证器实例或回调。普通比较值、默认值和字段示例值保留其数据类型。`ContentType` 和 `ResponseType` 使用枚举的 `value`，例如 `'application/json'` 和 `'bool'`。整份示例正文保留生成后的字符串或 `null`。文档 Bean 通过公开属性直接编码，无需额外的转换方法。

下例只扫描[订单接口示例](#orders)的 `OrderController.php`。假设业务已将 GET 和 POST 的 `/orders` 分别路由到 `list` 和 `create`。

<details>
<summary>查看代码 · 生成订单文档并修改规则说明</summary>

```php
use App\HttpController\OrderController;
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Language\ChineseMap;

$document = new Document(EASYSWOOLE_ROOT . '/App/HttpController/OrderController.php');
$document->getConfig()->setProjectName('订单服务');
$document->getConfig()->setHost('https://api.example.com');
$document->getConfig()->setDescription(new Markdown(__DIR__ . '/docs/introduction.md'));
$document->getConfig()->setRuleDescriptions(ChineseMap::RULES, [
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
file_put_contents(__DIR__ . '/orders.html', $document->renderHtml($result));
```

</details>

### 响应与示例的文档结果

`ApiDto::$responses` 和 `ApiDto::$examples` 各自为有序列表，未声明时为 `[]`。各层 `description` 和 `isMarkdown` 按前述规则处理。以下字段均是供展示和 JSON 导出的数据，不保留注解对象。

| 位置 | 内容 |
| --- | --- |
| `responses[]` | `statusCode`、`contentType`、`headers` 说明、响应描述、根 `type`、可选 `enum`、`fields` 和 `items`。没有结构声明时 `type` 为 `null`。标量及未展开的结构均用空字段列表。按[响应结构](#response)保留字段名、类型、可空性、说明、示例和弃用标记，列表使用 `items.type`，枚举另有 `items.enum`，对象用 `items.fields` 展开，根列表路径从 `[]` 开始 |
| `examples[]` | `title`、情景说明、`request` 和 `response`。未提供的一侧为 `null` |
| 示例的请求或响应 | 各自的说明、实际 `headers` 和 `body`。请求另有 `route`、`query`，响应另有 `statusCode`。`Content-Type` 只保存在 `headers` 中，取值顺序见[报文示例](#examples) |

`Document` 只在生成当前文档时读取报文。在示例的 `headers` 中查找 `Content-Type` 时忽略大小写。仅当该头缺失且 `getContentType()` 返回非 `null` 时才补入。使用 `getBody()` 取得正文。HTML 把正文作为文本展示，保留换行并转义 HTML 特殊字符，不将示例中的 HTML 当成页面标记执行。

### 字段示例、默认值与枚举的展示

`RequestSchema` 和 `ResponseSchema` 共用 `Document\FieldFormat`。字段的 `examples` 为有序列表，每项只含 `description`、`value` 和 `text`。没有字段文档时说明为 `null`、示例为 `[]`、弃用标记为 `false`。有声明时直接传入 `$doc->examples`，不能用 `?? []` 丢失显式 `null`。

请求字段的 `default` 和枚举成员的 `value` 保留原始数据类型。页面用 PHP 的 `FieldFormat::text()` 生成的 `defaultText` 和成员 `text` 展示，避免浏览器重新编码时改变长整数或省略 `0.0` 的小数部分。未指定默认值时 `defaultText` 为 `null`，显式默认值为 `null` 时则为字符串 `"null"`。

**匹配配置的展示。** 对可公开的规则比较值和输入匹配值调用一次 `FieldFormat::matchValue()`。`value` 用于结构化数据，`text` 用于模板和页面。递归保留数组的键、顺序和层次。枚举直接读取底层值和成员名，不调用 `jsonSerialize()`，不从导出的 JSON 反推展示文本。仅在生成文档时处理，运行时仍使用原配置比较。

```php
$match = FieldFormat::matchValue([OrderStatus::Paid, 1, '1', 'OrderStatus::Paid']);
$match['value']; // [1, 1, '1', 'OrderStatus::Paid']
$match['text'];  // [OrderStatus::Paid, 1, "1", "OrderStatus::Paid"]
```

`examples: ['忽略更新' => null, '原样保留' => '0']` 生成以下字段数据。`ApiDto::$examples` 仍表示接口报文情景，沿用[报文示例](#examples)的独立结构。

```json
[
  {"description":"忽略更新","value":null,"text":"null"},
  {"description":"原样保留","value":"0","text":"\"0\""}
]
```

<a id="debug"></a>
### 请求字段与在线调试

点击接口标题旁的“立即尝试”打开调试窗口，方法固定。项目地址初始取 `host` 或文档所在的 HTTP(S) 站点，修改后在当前页面的接口间复用。单独编辑请求 URL 只影响当前接口，可还原为项目地址与接口路径的拼接结果。直接打开本地文件且无 `host` 时，需填写项目地址或完整的请求 URL。仅点击“发送请求”才发送。保留同一接口关闭窗口前的输入，切换接口后仅保留项目地址，刷新后全部恢复初始值，不写入浏览器存储。

- **参数分组。** 按路径、请求头、查询串、表单、JSON 和文件分组。按[重复参数规则](#repeated-input)选取最终声明。候选来源仅部分重合时，同一输入位置只填一次，保留各自的提示。分组显示已选数量，折叠不改变勾选或发送。路径和请求头默认展开。其他分组只要有一项是其声明的首个可编辑来源就展开，全为备用来源时默认折叠。原文模式仍按[正文约定](#request)发送。
- **字段提示。** 展示交付类型、必填性和短说明，按需展开来源优先级、默认值、枚举、输入策略和约束。不在浏览器执行验证器。
- **地址与输入。** 最终地址必须是完整的 HTTP(S) URL，禁止将缺少协议的地址当成文档目录的相对路径。GET、POST、JSON 使用可调高度的多行输入框，文本默认一行，JSON 格式默认三行，粘贴长文本时限高扩展，仍可手动调整。请求和响应表中说明、枚举与约束合计超过约四行时可展开或收起。调试窗口的标题和底部操作栏固定，中间区域滚动。
- **请求头。** 除声明的 `HEADER` 字段外可按行补充 `名称: 值`。按第一个冒号分隔，折叠时显示非空行数。两种入口统一按名称忽略大小写查重。拒绝手填 Cookie、Set-Cookie、Host、Content-Length、Origin。正文模式已生成 Content-Type 时不接受重复设置，multipart 的 Content-Type 与 boundary 由浏览器生成。
- **切换地址。** 修改项目地址、覆写或还原请求地址时，按最终 URL 的 Origin 判断。协议、主机或有效端口变化时清空附加请求头，取消勾选声明的 HEADER 和自动跟随重定向。同源只改路径、查询串或显式写出默认端口时保留输入。
- **重定向与 Cookie。** 默认使用 `redirect: 'manual'`，遇到 `opaqueredirect` 提示未跟随，不显示虚假的 HTTP 0，不自动重发。主动开启跟随后展示最终地址及响应，跨站跳转可能转发自定义请求头。页面不推测中间状态和 `Set-Cookie`。最终地址与文档同源时可展开当前页面可读的 Cookie，不能据此判断本次响应设置了哪些 Cookie。
- **响应与超时。** 收到响应头即展示 HTTP 状态、耗时和可读取的响应头，正文接收失败或超时时仍保留。正文接收完成后更新耗时。超时默认 30 秒，可调整为 1–300 秒。关闭、按 Esc 或超时会中止浏览器请求，无法保证服务端停止执行。
- **复制。** 字段示例、报文示例及普通响应可复制当前展示文本。超出预览阈值的正文保留下载入口。
- **预览与下载。** 明确声明 `attachment` 的响应优先下载，其余按媒体类型区分。仅有文件名不会把文本、JSON 或 XML 转成附件。空正文单独提示。普通文本按原文展示，JSON 对象和数组默认格式化并保留数字原文，可切回原文。以接收的 Blob 字节数判断，超过 256 KiB 的文本跳过自动格式化，预览前 16 KiB 内的完整 UTF-8 字符，可按需查看全文或下载。附件和二进制响应提供手动下载链接。各类下载均复用已收到的正文，重试或关闭时释放对象 URL。

`RequestSchema` 按[请求文档](#request)从 `$action->bodySources` 确定 `bodyMode`。[选择展示声明](#repeated-input)不改变正文来源和运行时方法定义。示例中的查询串、请求头和正文不覆盖这些配置。

| 请求字段信息 | 结构化内容 |
| --- | --- |
| 标识与说明 | 外部键、按读取顺序排列的有效来源、`description`、`deprecated` 和 `examples` |
| 类型与输入处理 | PHP 类型、可空性、默认值及其存在标记、`treatAsMissing` 与 `treatAsNull` 各自的 `value` 和 `text`。只标记是否配置 `preHandler`，不输出函数名或回调 |
| 必填与校验 | 必填性及触发条件、跳过条件、普通约束与分支子组。同一输入仅保留最后一份生效声明的要求 |
| 嵌套结构 | 按签名顺序展开各个根 DTO 的顶层属性。嵌套对象保留外部键、缺键时的自动创建行为及子字段。列表单列元素类型、元素规则或元素 DTO 的字段，保留列表自身的约束。XML 额外区分属性、文本、直接子元素及可选包装内元素名 |

<a id="render"></a>
### HTML 渲染与资源读取

`Document::renderHtml(DocumentDto $document): string` 使用传入的文档对象和组件内置的模板、样式及脚本生成独立页面。控制器源码和项目、分组、接口的说明文件只在 `scan()` 阶段读取。扫描后更改 `Config` 不影响已有的文档对象。`groups === []` 也可以渲染。

每次渲染需要 `src/Document` 下的 `doc.tpl`、`assets/doc.css`、`assets/try-request.js`、`assets/try-response.js` 和 `assets/doc.js`。任一文件缺失、不可读、为空或只含空白时，抛出包含文件路径的 `Annotation`，不返回残缺页面。恢复资源后可用同一个 `DocumentDto` 重试。用户提供的 `Text` 和 `Markdown` 说明文件允许为空。

`Document::scan2Html(): string` 直接返回 `$this->renderHtml($this->scan())`。需要先查看分组或导出 JSON 时，调用一次 `scan()`，再把同一个对象传给 `renderHtml()`。前端只展示结果和组织调试请求，不自行推断必填或重新解释规则。

项目、分组与接口说明分别渲染，接口的独立 Markdown 说明位于路径标题下。报文示例的 `route` 和 `query` 由 PHP 生成展示文本以保留大整数和 `1.0` 等值，`scan()` 继续返回结构化数据。

请求字段按字段名、类型、来源、必填性、说明与约束、示例分列。最终声明来自前置方法时，随来源显示该方法名。各响应声明单独列出字段、类型、可空性、说明和示例。嵌套字段保留完整路径，整张表没有字段示例时隐藏示例列。长示例在表格内单行省略，悬停提示和点击打开的详情使用原始展示文本。

在项目说明文件可读时，本例得到“订单管理”下的 `GET /orders` 和 `POST /orders`，调试地址均为 `https://api.example.com/orders`。创建接口读取 Markdown，`items[].quantity` 的下界说明变为“至少为 1”，字段描述和运行时错误消息保持不变。同一配置也可为[规则组](validation.md#groups)的 `MerchantAccount` 提供业务说明。

### 文档数据的读取示例

下面给出使用默认英文规则说明时的完整 `ApiDto` 导出值，供自定义页面和测试读取。假设 `Catalog::list` 无前置字段，唯一形参是 `#[Param(validate: [new Min(1)])] int $page`，另有 `#[ApiResponse(ResponseType::BOOL, statusCode: 200, contentType: ContentType::JSON)]`。业务仍自行写入响应。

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
        "type": "int", "nullable": false, "hasDefault": false, "default": null, "defaultText": null,
        "preHandler": false, "treatAsMissing": [], "treatAsNull": [],
        "required": "required", "autoCreate": false, "xml": null,
        "skipRules": [],
        "rules": [{"name": "Min", "description": "Must be at least 1", "params": {"min": 1}}],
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

- `bodyMode` 对应[请求文档](#request)的正文发送方式。`none`、`form`、`multipart`、`json`、`json-raw`、`xml`、`raw` 依次表示无正文、表单、含文件字段、JSON、JSON 与原文共用、XML、仅原文。
- `request.fields` 按[重复参数规则](#repeated-input)保留每个参数的最终声明。`method` 是该声明所属的 PHP 方法名，`key` 是外部键，`sources` 为按[来源优先级](sources.md#priority)解析后的有序候选，包含从当前方法继承的来源。嵌套对象使用 `fields`，列表的 `items` 保存元素 `type`、`skipRules`、`rules` 与 `fields`，没有元素类型时 `type` 为 `null`。`xml` 有标记时记录 `kind`（`attribute`、`text`、`item`），包装列表另有 `name`。
- 显式声明或推断出的枚举（含根响应）使用底层 `type`，附带 `enum` 成员列表，按 `cases()` 的声明顺序输出 `name`、`value` 和 `text`。请求和响应列表将 `type` 与 `enum` 写在 `items` 中。请求与响应复用 `FieldFormat::enumCases`，普通字段省略 `enum`。请求枚举默认值按 `FieldDefinition::enumValues` 导出。成员表示类型允许的全集，接口的 `InArray` 等限制另列在规则中，调试按[请求文档](#request)发送实际填写的原始值。
- `required` 取 `required`、`optional`、`conditional` 或 `constrained`，分别对应必填、可省略、条件必填、受规则限制。自动创建单列。规则项保留 `name`、`description` 和可公开的 `params`，分支的 `then`、`else` 各含 `skipRules`、`rules`。
- 响应字段按 `name`、`type`、`nullable`、`description`、`examples`、`deprecated`、`fields` 和 `items` 读取。根和字段的列表外层均为 `type: array`、`fields: []`。非列表的 `items` 为 `null`。字段示例和整份报文示例仍各自读取 `examples`。

`ResponseSchema::resolveClass` 供根 `schema`、字段 `type`、PHP 类类型推断和列表元素共用。具体 `BackedEnum` 直接返回底层 `type`、`enum` 和空 `fields`，不检查 `ResponseField`。响应 DTO 按[响应结构](#response)展开，只沿当前分支的 `$path` 检查重复类。`resolveItems` 遇到类名时传递同一展开路径，遇到 `ResponseType` 时只接受四种标量。这里只描述一层元素，元素 DTO 内的列表字段继续按各自声明处理。

| `items` 声明 | 生成的 `items` 数据 |
| --- | --- |
| 普通数组，省略 `items` | `null`，无需调用 `resolveItems` |
| `ResponseType::INT` | `{"type":"int","fields":[]}`，其他三种标量同理，取 `ResponseType` 的 `value` |
| `PayChannel::class` | `{"type":"string","fields":[],"enum":[{"name":"Alipay","value":"alipay","text":"\"alipay\""},{"name":"Wechat","value":"wechat","text":"\"wechat\""}]}` |
| `CreateOrderResponse::class` | `type` 为 `object`，`fields` 包含 `id`、`orderNo` 两个响应字段 |

```php
foreach ($api->request['fields'] as $field) {
    echo $field['method'], ' ', implode('/', $field['sources']), ' ', $field['key'], PHP_EOL;
    foreach ($field['rules'] as $rule) {
        echo $rule['description'], PHP_EOL;
    }
}
```

对上例断言输出依次为 `list GET page`、`Must be at least 1`，响应根类型是 `bool`，没有自动添加 `code`、`result` 或 `msg`。将 `Min` 的运行时错误文案改为自定义文本，以上结果保持不变。

<a id="cases"></a>
## 验收 · 文档与调试

对同一组声明和配置，`renderHtml($document->scan())` 与 `scan2Html()` 的 HTML 应逐字节一致。按[文档对象](#output)逐项核对 `DocumentDto` 的属性与页面展示。调试提交由实际请求断言。

**扫描与路径**

| 场景与输入 | 预期行为 |
| --- | --- |
| 目录同时包含子目录、抽象基类、普通 HTTP 控制器、未分组的注解控制器和已分组的具体控制器 | 递归收录最后一类的有效 `#[Api]`。缺少分组的接口仍可按原配置分发，加入 `pathMap` 也不会出现在文档中 |
| 分别扫描控制器根目录、`Api/Admin` 子目录、其中的 `User.php` | 收录范围逐次缩小，三次 `User::info` 都是 `/api/admin/user/info`。单文件不收录相邻文件 |
| 路径不存在，另测已分组控制器的 `#[Api]` 引用了未知前置方法 | 前者指出路径，后者指出声明位置，均抛 `Annotation`，不返回部分结果 |
| 两个已分组子类中，`Admin` 继承 `Base::info`，另一个重写 `info` 并省略 `#[Api]` | 前者生成 `/admin/info`，后者不收录该方法。另测只有父类声明 `#[ApiGroup]` 时，子类不自动入选 |
| 扫描[调用示例](examples.md#router)的 `app/HttpController` 目录，核对 `Order`、`Auth`、`Merchant` | `scan()` 和 `scan2Html()` 均收录“订单查询与更新”“管理员鉴权”“商户管理”。`Auth` 包含 `login`、`info`、`update`，`Merchant` 仅包含 `save`，执行全部三项鉴权。仅移除 `Merchant` 的 `#[ApiGroup]` 时不再收录该类，HTTP 分发不变 |
| [文档生成](#paths)默认路径各行，另测 `Admin\UserProfile::Detail` | 逐项核对大小写、根路径和尾斜杠。`Detail` 生成 `/admin/userProfile/Detail` |
| 根命名空间为 `App\HttpController`，扫描 `Business\Controller\Payment::create` | 默认生成 `/business/controller/payment/create`。配置 `pathMap` 后使用指定路径 |
| 不同分组的 `Passage::detail` 和 `Passage\Index::detail` 默认路径相同。只映射前者，另带一条未扫描控制器的配置 | 两个接口均保留。前者展示 `/passage/detail/{id}.html`，后者仍为 `/passage/detail`。未使用的条目无影响 |
| 两个文档实例先后扫描同一个控制器，仅第一个设置 `pathMap`。再交换顺序 | 两者复用同一 `ControllerSchema`，第二个始终输出默认路径。文档生成期间 `Router::initialize` 调用次数为 0，HTTP 分发不变 |
| [响应文档](#description) `list` 和 `create` 都映射到 `/orders` | `DocumentDto` 和 HTML 各有 GET、POST 两个接口，每项只有一个 `path`，字段与方法各自对应 |
| 两个具体控制器同属 `Admin.PayChannel`，一个继承 `detail`，另一个声明不同方法 | 扫描失败，错误包含完整分组名和两个具体类名。改变 HTTP 方法或 `pathMap` 仍冲突，独立的声明检查和分发不受影响 |
| 同一分组另有无有效接口的控制器，另测两个不同完整分组都定义 `detail` 且映射到同一路径 | 空控制器不占用名称，两个接口均保留。重复生成结果一致 |
| 先扫描 `Admin.PayChannel.Wechat`、再扫描 `Admin`，两者都有说明 | `Admin` 的说明和直属接口依次排在子目录前，纯目录 `PayChannel` 没有说明入口。子分组只展示自己的说明 |
| 有项目说明时直接打开文档，再分别测试无项目说明、没有接口、两者均无 | 首选项目说明，否则打开首个接口。仅有项目说明仍可阅读，两者均无显示“暂无接口” |
| 通过 Markdown 访问分组与接口，更改扫描顺序和 `pathMap` 后按原链接打开 | 仍定位到同一页面。中文分组名可用，未知链接和旧数字下标均不会打开首个接口 |
| 映射一条超过 100 个字符的路径，折叠其他目录后切换接口，再用路径片段搜索 | 菜单保持单行，悬停与详情展示完整路径，搜索命中对应 action。直接打开接口链接时选中项可见 |
| [账户示例](../../tests/Document/Fixtures/Accounts.php)依次访问 `update`、`login`、`ping` | 项目与分组说明仅在各自页面展示，点击详情页的分组名可查看分组说明。只有 `update` 显示专属 Markdown。请求说明和调试区依次包含两项前置参数、仅租户参数、无前置参数。action 自身参数不受豁免影响 |
| 普通 `array` 字段未标 `ListItems`，GET 和表单填写 `ids` 为 `[1,2]`，JSON 填写 `settings` 为 `{"compact":false}` | 默认选「JSON」。GET 和表单展开为 `ids[0]=1&ids[1]=2`，JSON 保留对象和布尔值。切到「文本」后可发送空串 |
| 调试字段先选择 `null` 再切换为 JSON 并输入损坏的值 | 选择 `null` 时禁用文本输入，切回 JSON 后恢复可编辑。解析失败时指出来源和完整字段路径，停止发送 |
| 本地打开文档，不配置 `host`。点击“立即尝试”，再填写完整地址并发送，服务返回 422 | 打开时不发送，仅有相对路径时提示补全地址。填写后按接口方法发送，显示 422、耗时、可读响应头与原始正文 |
| 设置项目地址，覆写某个接口的 URL，附加 `Authorization` 并勾选 `HEADER.X-Tenant`，发送后切换接口 | 两个请求头均发送。新接口使用项目地址，未带入先前的请求头或覆写 URL |
| 输入 `127.0.0.1:9501` 作为项目地址 | 提示需要完整 HTTP(S) 地址，不向文档站点发请求 |
| 已填写两个附加请求头并勾选 HEADER，先改路径，再切换端口 | 改路径后折叠标题仍显示 2 项。端口变化后清空附加头，取消 HEADER 和自动跳转 |
| 用 HEADER 或附加头提交 Cookie，或为 JSON 表单重复设置 Content-Type | 两种入口均提示冲突，不发送请求 |
| 同一接口从 HEADER 读取 `?array $tags` 及 `#[ListItems(ParamType::INT)] array $ids` | 调试窗口显示取全部值，两个字段各用一个文本框。`tags` 填 `a,b` 只发送一个值，服务端收到 `['a,b']`。验证重复头可用 curl 重复指定 `-H` |
| 粘贴两行备注和订单列表，滚动到最后一个字段 | 备注保留换行，列表可多行编辑，发送按钮始终可见 |
| 首次 302 跨站跳转，携带自定义鉴权头 | 默认显示未跟随，目标服务未收到请求 |
| 开启自动跟随后同源 302 返回纯文本，跳转时设置普通 Cookie 和 HttpOnly Cookie | 展示最终地址、可读响应头和正文。页面只展示能读取的 Cookie，不将它们归因于本次响应 |
| HTTP 422 返回 `inline; filename="error.json"` 和 `application/problem+json` | 直接展示错误正文 |
| 下载接口已返回 200 和追踪头，接收正文时超时 | 保留状态与可读响应头，标明正文接收失败，不生成残缺文件链接 |
| 256 KiB 的 JSON 和超过该大小的中文正文 | 前者正常格式化。后者仅预览前 16 KiB，末尾不拆分字符，查看完整原文和下载不重复请求 |
| 长字段说明、短字段说明并列 | 仅长说明展示展开入口，可收回，长示例仍通过独立弹窗查看 |
| JSON 正文含 `9007199254740993` 和 `100.00`，另测带 UTF-8 文件名的 CSV 附件 | 格式化和原文保留数值写法。附件提示文件名和大小，点击下载不重复请求 |
| 调试请求延迟返回，分别等待超时和按 Esc 关闭 | 超时后提示并可重试，关闭时中止浏览器请求。重新打开同一接口保留输入，切换接口后不沿用 |
| 请求列表和响应字段各有超出列宽的示例，另有一个没有示例的响应 | 长示例不撑宽表格。点击示例或聚焦后按 Enter 显示完整内容，按 Esc 或点击关闭后返回表格。无示例的响应隐藏示例列 |
| 请求示例中 `route.id`、`query.ids[0]` 均为 `9007199254740993`，`query.amount` 为 `1.0` | HTML 保留上述数值，`scan()` 中的原始类型保持不变 |
| [文档生成](#paths)订单文档，另建未设置项目信息的实例 | 前者包含项目名、服务地址和 Markdown 内容，`isMarkdown` 为 `true`。后者三项均为 `null`，`isMarkdown` 为 `false`。两者 `path` 在相同映射下均为 `/orders`，调试分别使用配置地址和页面同源地址 |
| 对含 JSON 来源、枚举规则、预处理器及嵌套响应的 `scan()` 结果直接使用示例中的 `json_encode` | 编码成功，解码后来源为字符串 `"JSON"`，组与接口数量、根结构、字段和规则说明与 HTML 一致，无回调和运行时对象 |
| [类型转换](binding.md#conversion)的查询接口、枚举列表及[响应结构](#response)的枚举响应字段 | HTML 与 JSON 都保留底层类型和有序成员。列表在 `items` 上列出全部三项，另列 `InArray` 的两个允许值。默认成员导出为 `0`，列表默认值为 `[0]`。显式覆盖响应类型后不再推断成员 |
| 用 JSON 调试[字段预处理](binding.md#handler)的 `ChannelNotice` 和[规则对照表](validation.md#rules)无处理器的 `PaymentNotice` | 前者标记预处理，展示原始示例 `"SUCCESS"` 和整数成员。手填 `"SUCCESS"`、`1` 分别按字符串、整数发送。后者可手填 `99`，请求实际发出，由绑定器报 `type.enum` |
| 扫描无入选控制器的目录，取得 `DocumentDto` 后移除目录，再调用 `renderHtml()` | `groups === []`，渲染成功，HTML 与移除目录前的 `scan2Html()` 一致 |
| 将带 Markdown 和请求示例的文档对象交给扫描路径不存在的 `Document` 实例渲染 | HTML 与原实例的 `scan2Html()` 一致，包括标题转义、Markdown、`route` 和 `query` 的数值格式 |
| 扫描包含空项目说明和非空分组 Markdown 的控制器，随后修改项目名并移除控制器和说明文件 | `renderHtml($dto)` 仍输出扫描时的项目名和分组说明，HTML 与改动前的 `scan2Html()` 一致 |
| 在临时副本中先不放内置资源，再依次将每个必需资源移除、清空、改为仅含空白，最后恢复 | `scan()` 正常返回。每次资源异常时 `renderHtml()` 都抛 `Annotation`，指出出错文件路径。恢复后重用原 DTO，输出与原页面一致 |
| 对[文档生成](#paths)的订单示例使用不同的 `pathMap` 连续生成两次 | 两次的 `path` 分别对应各自配置，先前返回的对象不变 |
| 手写 `/orders/42?ref={id}`，勾选 `ROUTE.id=33` | 提示路径缺少占位符，取消勾选后允许直接请求。改为 `/orders/{id}.html` 并勾选 33，访问 `/orders/33.html` |
| URL 已含 `?%69d=42`，另填 `GET.id=33` | 拒绝重复键。只填 `POST.id` 不冲突。手写 `?tag=a&tag=b` 时原样保留 |
| 表单对象 `filter` 配置 `json_decode`，来源为 COOKIE → GET → POST | 只为 GET 和 POST 提供对象本身的输入。POST 默认折叠，填入 JSON 文本再折叠，显示已选数量并按单值发送 |
| 搜索仅出现在分组说明中的词，另测项目说明 | 仅匹配相应说明页。两个 HTTP 200 报文分别标题为支付成功与余额不足，均只标 `HTTP 200` |
| [文档生成](#paths)通道详情依次填写 `123`、`0`、留空 | 分别请求 `/passage/detail/123.html`、`/passage/detail/0.html`。留空时提示填写，不发送。移除映射后允许手填实际路径 |
| [多来源示例](sources.md#mixed) `User::detail` 映射到 `/users/{id}`，填写 `ROUTE.id=100` 和 `GET.id=200` | 发出 `GET /users/100?id=200`，分别交付整数 `100` 和 `200`，不使用 PHP 形参名替换占位符 |
| [外部键](sources.md#keys)的两个字段均声明为 `string`，JSON 字面键 `user.name` 与嵌套的 `user` 下的 `name` 同时出现 | 两个输入分别填 `A` 和 `B`，发出 `{"user.name":"A","user":{"name":"B"}}`。逐一改为 `false`，`fieldPath` 分别为 `["user.name"]` 和 `user.name` |
| [前置方法示例](controller.md#hooks) `FormOrders::profile`，表单填写有效的 `admin_session` | 浏览器未携带同名 Cookie 时命中 POST。携带同名空 Cookie 时命中 COOKIE 并在 `Length` 失败。页面展示候选顺序，不提供 Cookie 覆盖框 |
| 前置方法 `checkTenant`（`order: 10`）、`checkLogin`（`order: 20`）和 action 都声明 `HEADER.X-Token`，分别写不同的说明和规则 | 导出、参数表和调试提示都只用 action 的声明。移除 action 的该形参后只展示 `checkLogin` 的声明，再豁免 `checkLogin` 后只展示 `checkTenant` 的声明。全部豁免且 action 未声明时无该字段 |
| 前置方法声明 `HEADER.X-Id` 必填且有示例，action 声明 `HEADER.x-id` 可选、无示例 | 仅展示可选的 `x-id`，无示例，只有一个调试输入框。缺键时仍在前置方法失败，action 不执行 |
| 前置方法按 `string` 读取 `JSON.id` 并配置 `trim`，action 声明同一字段为 `int`，没有预处理 | 仅展示 action 的 `int`，无预处理提示。原文 `{"id":"7"}` 只发一次，前置方法和 action 分别收到 `'7'` 和 `7` |
| 前置方法读 `GET.id`，action 分别改用 `JSON.id`、`[GET, POST].id`，另测 `[GET, POST]` 与 `[POST, GET]` | 来源或优先级不同，均保留两条参数说明。重合的实际输入位置只填一次 |
| 非可空 `settings` 缺键自动创建，子字段 `language` 必填 | 参数表标明外层自动创建及子字段必填，实际省略仍在 `settings.language` 失败。加外层 `Required` 后直接在 `settings` 失败 |
| [多来源示例](sources.md#mixed)的 `FileController::create`、`update` 和 `UploadRequest`，另将 `create` 的 `IsFile` 换成 `Optional` 后重测 | `create` 和根 DTO 的 `file` 均标为必填，`update` 的 `cover` 可选。换成 `Optional` 后 `file` 仍必填，缺文件时跳过规则，在交付阶段报 `field.missing` |
| 表单 action 的前置方法声明可选 `FILE`，分别保留和豁免该方法，均不选文件 | 保留时只有字段模式，仍发送 multipart。豁免后仅有 `POST`，可切换为表单原文。纯查询接口不发正文 |
| `POST` 单独使用或配合 `RAW_POST`，先填写表单，再切换原文并输入 `amount=100.00&name=Hello%20World&tag=a&tag=b` | 只发一份 URL 编码正文，文本与输入完全相同。保留重复键和 `%20`，不二次编码、不拼接表单。验签读取的原文一致，解析后的字段以 HTTP 组件为准 |
| 整数枚举值和默认值为 `9007199254740993`，另有枚举列表默认值 | `scan()` 保留整数，页面上的成员、单值和列表默认值均完整显示 `9007199254740993` |
| JSON 正文的 `amount` 填写 `0.0`，`items` 填写 `[{"qty":1e0,"price":1.20}]`，均选择「JSON」 | 发送 `{"amount":0.0,"items":[{"qty":1e0,"price":1.20}]}`。PHP 解码后的 `amount` 不命中 `treatAsMissing: [0]`。改选「文本」后发送字符串 `"0.0"` |
| JSON 正文子字段 `order.amount` 选择「JSON」并填写 `0,"extra":1` | 提示 `JSON · order.amount` 解析失败，不发送 |
| 字段选择 JSON 格式填写 `9007199254740993` 或 `[{"id":-9007199254740993}]` | 提示超出安全整数范围并停止发送。`9007199254740991` 正常发送。正文原文 `{"id":9007199254740993}` 按原样发送 |
| 调试查询串、表单及 multipart 文本字段，勾选 `ids` 后填 `[1,null,2]`、`[]` 或 `{}` | 分别提示 `ids[1]` 或 `ids` 无法表达，均不发送。合法的 `0`、`false`、空串照常发送。JSON 正文可保留上述结构 |
| 同一来源同时填写 `settings` 和 `settings.name` | 无论顺序如何均停止发送，提示只选一种填写方式。不同来源的同名键不冲突 |
| multipart 中先选择文件，再填写同名文本和查询字段 | 三者可共存。再加入展开后与文本键重复的字段，发送前提示重复。下次发送重新查重 |
| [JSON 容器形态](binding.md#json)的 JSON 分页字段全部省略，随后切到原文模式留空 | 字段模式发送 `{}`，交付默认页码 1。原文为空时发送空正文，绑定报 `parse.json` |
| [多来源示例](sources.md#mixed)的签名回调填写 `{"orderNo":9223372036854775809, "amount":1.00}` | 使用 JSON 原文输入。请求正文中的数字、空白和额外字段均保留，签名检查读到同一份文本。普通 JSON 切换到原文模式时也不合并先前填写的字段 |
| 仅有 `RAW_POST` 的 action，先用默认类型再手动指定 `application/xml` | 两次正文不变，仅请求头的 `Content-Type` 分别为 `text/plain`、`application/xml`。均不触发框架 XML 解析 |

**字段、规则与响应**

| 场景 | 核对结果 |
| --- | --- |
| 分别生成[方法签名](controller.md#signature)中的两种 `SettingsDto` 形参和[来源验收](sources.md#cases)运费接口的文档并调试 | 根 DTO 展示 `notification`，嵌套形参展示 `settings.notification` 及外层自动创建行为。两个地址分别展示 `sender.city`、`receiver.city`，标明外层必填。按各自路径生成正文，不合并同类对象 |
| 调试 `Dashboard::searchOrders`，`GET.page=3`、`HEADER.X-Shop=22`，JSON 提交 `{"id":7,"filter":{"id":9}}` | 按序展示 `page`、`X-Shop`、`id`、`filter`、`filter.id` 和 `note`，请求无 `pagination`、`order` 或 `choice` 包装。`filter` 显示 `GET → JSON`，`filter.id` 随父级。若另提交 `filter[other]=1` 到 GET，缺少 `GET.filter.id`，不借用 JSON 中的 `9` |
| 对 `ParamDoc`、无类型响应属性和未指定类型的内联 `ResponseField` 分别使用[字段示例表](#description) | 省略与 `[]` 均为零项，显式 `null` 为一项。核对五种标量或空值、带说明项和单个数组示例的数量、顺序与类型。三处都导出 `description`、`value`、`text`，`0`、`0.0`、`'0'` 和 `null` 的展示文本分别为 `0`、`0.0`、`"0"` 和 `null`。`deprecated: true` 只影响文档 |
| 分别生成[响应结构](#response)对象、`ResponseType::ARRAY`、根 `items` 和包装列表的文档 | 对象读 `fields`，普通数组的 `items` 为 `null`，根列表从 `items.fields` 展开 `[].id`，包装列表从 `result` 字段的 `items.fields` 展开 `result[].id`。不生成额外响应层 |
| [响应结构](#response) `MerchantResponse`、根整数列表与根枚举列表 | `roleIds.items.type` 为 `int`，`channels.items.type` 为 `string` 且有两个成员，`orders.items.fields` 展开 `orders[].id`。`channelInfo` 为 `object`，`fields` 为空，`items` 为 `null`，示例中的动态键保持原样。根整数列表与 `roleIds` 结构相同，根 `OrderStatus` 列表的 `items.enum` 有三个成员 |
| `OrderStatus::class` 分别用于根 `schema`、内联字段 `type`、属性推断和 `items` | 四个位置的类型和成员顺序完全一致，单值的 `enum` 与 `type` 同层，列表的 `enum` 在 `items` 内。内联 `order` 用 `type: CreateOrderResponse::class` 时展开 `order.id`。改用 `ResponseType::STRING` 只展示字符串。`ResponseField(OrderStatus::class)` 的首参只设置名称，`ResponseField(type: OrderStatus::class)` 才显式指定类型 |
| 响应类属性分别声明为 `?string`、`string`、无类型，另测内联 `new ResponseField('id', ResponseType::INT)` | `type` 依次为 `string`、`string`、`null`、`int`，`nullable` 依次为 `true`、`false`、`null`、`null`，列表元素仍不生成该键 |
| 无类型属性和内联字段都只提供 `examples: [1, 2, 3]`。另测 `items: ResponseType::INT, examples: [[1, 2, 3]]` | 前两者 `type` 和 `items` 都为 `null`，保留三个整数示例。后者为 `int[]`，保留一个列表示例 |
| `#[ResponseField(type: ResponseType::STRING)] public ?int $orderNo;` | 文档中 `type` 为 `string`，`nullable` 仍为 `true`。序列化由业务负责 |
| 请求参数和 `int` 响应字段分别声明 `[0 => '待支付']` 和 `['待支付' => 0]` | 前者保留字符串值 `'待支付'`，示例说明为 `null`。后者保留整数值 `0`，示例说明为 `'待支付'`。两种入口均不交换键值 |
| 根和字段分别使用 `items: ResponseType::BOOL`、`FLOAT`，字段用 `?array` 声明 | 分别得到元素类型 `bool`、`float`，外层均为 `array`，字段的 `nullable` 为 `true`，元素不带 `nullable`。标量元素的 `fields` 为空，不生成 `enum` |
| `items` 分别填 `ResponseType::ARRAY`、`OBJECT`、`'int'`、无值枚举或无映射属性的类。字段另测 `items` 分别与 `type: OrderStatus::class`、`type: ResponseType::ARRAY` 并存 | 仅生成文档时抛 `Annotation`，能定位到接口和冲突声明。`AnnotationChecker` 不读取响应注解 |
| [前置方法示例](controller.md#hooks)继承的 `checkLogin`、豁免它的 `login`，再重写前置方法且只保留运行时注解 | 继承时 `admin_session` 展示“后台登录会话”，豁免时整个输入消失。重写后仍有字段与约束，说明为空。DTO 同名属性重写同样只看最终声明 |
| 在未标记 `Param` 的辅助属性上声明 `ParamDoc`，另在请求字段用 `Text` 指向不存在的文件 | 辅助属性不出现在请求文档。请求字段只在生成文档时报告读取失败，HTTP 扫描、`AnnotationChecker` 和绑定均不读取文件 |
| 将[响应文档](#description)订单明细的 `quantity` 示例改为 `0`，接口 Markdown 同时列出损坏的 JSON 和结构不同的失败响应 | 文档保留 `0`、`Min(1)` 约束及两段原文。实际下单时，其余输入合法但 `items[0].quantity` 为 `0`，仍报 `Min`。另测损坏的 JSON，仍报 `parse.json` |
| `Min(1)` 分别使用默认配置、`ChineseMap::RULES`、只含 `Max` 的表和[订单文档](#output)的业务覆盖 | 依次展示 `Must be at least 1`、“最小值为 1”、`Must be at least 1`、“至少为 1”。四次的 `params` 都是 `{"min":1}` |
| [绑定错误](binding.md#errors) `PaymentRequest` 先改写 `Min` 的 `errorMsg`，再将文档模板覆盖为不含占位符的“金额不得低于下限” | 前者只改变失败消息，后者只改变规则说明。两次生成的 `Min` 规则的 `params` 均为 `{"min":1}`，字段描述、上界和消息键均不变 |
| [规则组](validation.md#groups)两种 `mode=0` 的条件必填、`RateLimitRequest` 的分支内跳过 | 文档区分实际设置与补入默认值。`mode=1` 且值为 `1001` 时仅跳过分支内的 `Max(500)`，外层 `Max(1000)` 仍展示且运行时失败 |
| 同级引用 | `range` 仍展示 `min-price`。[外部键](sources.md#keys)的 `GET.id` 和 `HEADER.id` 同层存在时，分别引用两者的比较规则应展示对应的来源和键。两处实际读取键仍为 `id` |
| 同一字段按 `[XML, GET]` 读取 `XmlAttribute` 标注的 `id`，另测 `[GET, XML]` 读取 `XmlText` 标注的 `amount` | 字段标题分别为 `XML.@id → GET.id`、`GET.amount → XML.#text`。仅 XML 时显示 `@id`、`#text`。查询串始终使用普通键 |
| [来源验收](sources.md#cases) `merchant` 的同名属性和子元素分别作为同级条件目标。另在[XML 字段映射](sources.md#xml) `XmlAmount` 的 `currency` 上用 `RequiredWith(['value'])` 引用文本字段 | 两个 `id` 分别展示 `XML.@id`、`XML.id`。`value` 展示为 `#text`，完整位置为 `amount.#text`。规则仍按 PHP 名定位 |
| 同级条件和自定义规则 | `RequiredIf('type', 2)` 引用外部键为 `order_type` 的字段，导出 `params` 为 `{"field":"order_type","value":2}`。`MerchantAccountInput` 只展示 `account`。使用[自定义规则说明模板](#templates)时，`MerchantAccount` 的 `params` 为 `{"prefix":"M"}`，不含 `errorMsg`。跳过条件保持独立 |
| 从 `ChineseMap::RULES` 去掉 `Equal`、`IsFile`、`IsUrl`、`RequiredWith` | 这四条说明的宽松比较后缀、不限提示、字段分隔符均随主模板回退英文，`Min` 仍为中文。业务覆盖 `Equal` 后，`strict: false` 恢复中文后缀。结构化 `params` 不变 |
| 自定义 `ruleName()` 返回 `separator` | 未配置时显示通用说明。覆盖该规则后显示业务文案，`RequiredWith` 仍用 `@separator` 连接字段 |
| 使用 `ChineseMap::RULES`，自定义规则有 `strict = false` 或实现 `__isset()`，同组另有 `InArray([0], strict: false)` | 仅 `InArray` 追加“宽松比较”。不探测自定义规则的 `strict`，不触发其 `__isset()` |
| [字段预处理](binding.md#handler) `BatchIds`、[响应文档](#description)订单及[更新验收](dto.md#updates)局部更新 | `ids` 标明已配置预处理，分别保留原串 `"1,2"` 与字符串数组 `["1","2"]`，元素约束单列，不输出处理器名称。[来源验收](sources.md#cases)的 `permissions` 示例仍为字符串，交付类型为 `array`。未填写 `quantity` 时不代传 `1` 或 `2`。用 JSON 更新请求分别验证省略、显式 `null` 和 `0`，提交状态与手写请求一致 |
| [订单响应示例](#orders)的 `rows`、`wrapped` 和[响应结构](#response)内联的 `result` 字段 | 分别展示 `[].id`、含 `code` 和 `msg` 的 `result[].id`、仅有 `result[].id` 的根对象。无隐式包装 |
| [响应结构](#response) `merchantInfo` 的两条 200 声明，再追加一条 302 及 `Location` 说明 | HTML 与 JSON 依次保留 200、200、302。前两条分别含 `merchantId` 和 `appId`、`merchantId` 和 `hasAppId`，各自保留描述，字段不合并。第三条无正文结构。另测只给媒体类型时不补状态码 |
| `schema` 与根 `items` 同时出现，另测引用不存在的类 | 均在文档生成时报告对应接口与声明位置。用同一合法 DTO 分别声明 JSON 和 XML，展开相同字段，不生成 XML 节点 |
| 将 `JsonResponse::$msg` 移入 Trait，子类分别重写为 `#[ResponseField(name: 'message')]` 和无标记属性 | 直接继承保留 `msg`。两种重写分别只展示 `message` 和取消该字段，`code` 不受影响。扫描不调用响应类构造器 |
| [响应文档](#description)响应类另加 `?CreateOrderResponse` 和 `DateTimeImmutable` 两个字段 | 保留可空对象的子字段。日期缺少显式类型时生成失败，指定 `ResponseType::STRING` 后通过。未标注的属性不展开 |
| [响应文档](#description)的菜单树，再分别测试间接循环及两个兄弟字段复用 `MenuResponse` | 循环处保留字段并停止向下展开。两个兄弟字段各自展示 `id` 和 `children`，互不影响 |
| 同层两项分别显式命名和按属性名推断为 `user_id`，另测空响应类和内联列表中出现无名称的 `new ResponseField()` | 三种情况均在生成文档时抛出 `Annotation`。不同对象层中出现同名字段仍可正常展开 |
| `InArray([0, 0.0, '0', false])`，分支比较和两种空值策略分别用同一组值单独测试 | 结构化结果保留匹配值的类型，页面按 `[0, 0.0, "0", false]` 展示，整数与浮点数可区分 |
| [字段预处理](binding.md#handler)的 `ChannelNotice` 将 `status` 改为可空，先后声明 `treatAsMissing: [1]` 与 `[OrderStatus::Paid]`，提交 `"SUCCESS"` | 前者交付 `Paid`，后者按缺键交付 `null`。页面分别展示 `[1]` 与 `[OrderStatus::Paid]`。另测嵌套匹配值 `[[OrderStatus::Paid]]`，保留两层括号。按[示例输出](#output)核对同名字符串、混合类型及关联键，使用实现 `JsonSerializable` 的枚举重测，序列化方法调用次数为 0 |
| [前置方法示例](controller.md#hooks) `FormOrders` 及[响应文档](#description) Markdown | `login` 无会话输入，其余三个接口各显示一次“后台登录会话”。移走说明文件后 HTTP 扫描及调用仍可进行，生成文档报告文件位置，恢复后可重新生成 |
| [规则组](validation.md#groups)、[规则对照表](validation.md#rules)的 66 条规则 | 内置约束有对应说明，`Func` 使用自定义校验提示。保留 `0` 与 `"0"`、宽松比较及分支范围。处理器、校验、跳过判断和业务回调调用次数均为 0 |
| [XML 字段映射](sources.md#xml) `ImportOrders::create` | 展示 `amount.@currency`、`amount.#text`、包装元素 `products` 和元素名 `product`。以完整 XML 文本调试，保留 CDATA 和空白。另测前置方法读取原文时仍只发一份正文 |

**情景与报文**

| 场景 | 核对结果 |
| --- | --- |
| [报文示例](#examples)登录及通知 | 登录表单为 `account=demo&password=example`，响应头说明与两条实际 `Set-Cookie` 分开展示。通知的 XML、签名头、`success` 和 `fail` 均保留，后一个情景没有请求 |
| [订单响应示例](#orders)的 `list`、`create`。另测子类直接继承、重写后只保留 `#[Api]` | `list` 仅有请求示例。`create` 的两个响应和两个情景各自有序，缺地址的示例正常展示。继承时保留，重写后两份列表均为空 |
| 两个同名情景，分别只给 `route: ['id' => 7], query: ['id' => 8]` 的请求和 `new ResponseExample(statusCode: 204)` | 不合并。路径与查询值独立保留，204 无正文。省略标题仍可展示，两侧都省略时生成失败 |
| JSON 示例分别传入 `[]`、`'{}'`、`'null'`、空串、`'{"amount":100.00}'` 和损坏的 `'{"amount":'` | 数组编码为 `[]`，其余均按原文展示。空串与未提供正文可区分。`scan()`、JSON 导出后解码和 HTML 文本内容一致 |
| `JsonRequestExample(['a' => 1], contentType: ContentType::XML)`，再加 `headers: ['content-type' => 'application/custom']` | 两次均按 JSON 编码。展示的媒体类型分别为 `application/xml`、`application/custom`，不重复添加头，不校验协议搭配 |
| `FormResponseExample(['a' => null, 'b' => [], 'c' => 0, 'd' => false, 'e' => ''])`，另测原文 `'a=&a=2'` | 数组得到 `c=0&d=0&e=`，原文保留重复键。`XmlResponseExample` 传文本时原样展示 |
| 基础类或 XML 便捷类传数组、JSON 数组含 `INF`、`Text` 文件缺失 | 分别报告不支持的编码、JSON 编码失败及文件读取失败，保留出错位置。修正后重新生成不受上次失败影响 |
