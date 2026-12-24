# 变更记录

## 5.0.0

### 主要功能

- 同一个项目可按接口选用[普通形参](docs/guide/validation.md)或[根 DTO](docs/guide/dto.md)。支持字段预处理、多来源取值、嵌套对象、列表和 `BackedEnum`。
- `AbstractDto::validate()` 可在队列等非 HTTP 场景复用校验。`toArray(AbstractDto::FILTER_PROVIDED)` 支持局部更新，区分未提交、显式清空和数值 `0`。
- [登录检查](docs/guide/auth.md)支持多个 `#[OnRequest]` 按顺序执行，接口可单独豁免指定检查。
- [文档生成与在线调试](docs/guide/document.md)支持项目、分组和接口说明，展示生效的前置参数、请求与响应示例。

<a id="breaking"></a>
### 从 4.x 升级时的不兼容变更

| 4.x 项目需要检查的地方 | 5.x 的处理方式 |
| --- | --- |
| 运行环境和依赖 | 需要 PHP 8.2+、Swoole 6.2+、HTTP 4.x 和 Parsedown 1.1.1 或更高的 1.x 版本。主框架若仍要求注解组件 4.x，请暂缓升级 |
| 控制器入口 | 仅公开标记 `#[Api]` 的业务方法。将公共参数检查放到 `#[OnRequest]` 方法，按接口使用 `ignoreOnRequest` 豁免 |
| `Api::requestParam` 和方法上的 `#[Param]` | 改在普通形参或 DTO 属性上标记 `#[Param]`，用 PHP 类型和默认值描述输入，用 `key` 指定外部字段名 |
| `ObjectParam` 和 `ListParam` | 嵌套对象使用 `AbstractDto` 子类，列表用 `array` 配合 `#[ListItems]` |
| `Api::responseParam`、`requestExamples` 和 `responseExamples` | 使用 `#[ApiResponse]` 与 `#[ResponseField]` 描述响应结构，使用可重复的 `#[ApiExample]` 声明报文示例 |

升级后可用 [`AnnotationChecker::check()`](docs/guide/document.md) 检查控制器声明，再重新生成接口文档。
