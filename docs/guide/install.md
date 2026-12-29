# 第 1 章　安装与项目初始化

[HTTP Annotation 5.x](../../README.md) / [入门教程](../../README.md#guide)

本章从空目录创建一个独立项目，完成后可以加载 HTTP 组件和自己的 PHP 类。已经有 EasySwoole 项目时，请直接看[接入已有项目](#existing)。

## 1.1 检查运行环境

在终端执行以下命令。示例命令使用 macOS 或 Linux 的 shell。

```bash
php -v
php --ri swoole
composer --version
```

需要 **PHP CLI 8.2 或更高版本、Swoole 6.2.0 或更高版本、Composer**。如果提示找不到命令，先安装对应工具。可参考 [Composer 安装说明](https://getcomposer.org/download/)、[命令行环境要求](https://www.easyswoole.com/QuickStart/environment.md)和[安装 Swoole](https://www.easyswoole.com/QuickStart/installSw.md)，版本要求以本仓库的 [composer.json](../../composer.json) 为准。

如果 `php --ri swoole` 能显示版本号，就说明当前命令行 PHP 已加载 Swoole。还需启用 `dom`、`json`、`libxml`、`mbstring`、`SimpleXML` 和 `tokenizer` 扩展，下一步 Composer 会检查这些依赖。

## 1.2 创建项目目录

选一个存放代码的目录，执行下面三条命令。`App/HttpController` 放控制器，`App/Dto` 放请求类，`public` 放生成的接口文档。

```bash
mkdir order-demo
cd order-demo
mkdir -p App/HttpController App/Dto public
```

<a id="version"></a>
## 1.3 选择版本并配置自动加载

本教程对应仓库的 `5.x` 分支。`5.0.4` 使用旧的根 DTO 写法，同名请求头也只取首值。要跟着本页运行普通形参与多个根 DTO 混用、多值请求头等示例，在独立练习项目中指定 `5.x-dev`。这是开发分支，代码会随分支更新。

新建 `composer.json`，填写以下内容。`App\\` 这一行告诉 Composer 去 `App/` 目录查找你写的类。

```json
{
    "require": {
        "easyswoole/http-annotation": "5.x-dev",
        "easyswoole/http": "^4.0.2"
    },
    "autoload": {
        "psr-4": {
            "App\\": "App/"
        }
    }
}
```

## 1.4 安装依赖

第 2 章的独立服务入口直接调用 `Response::send()`，所以练习项目显式要求 HTTP `4.0.2` 或更高的 4.x 版本。在 `order-demo/` 下执行以下命令，最后两条查看实际安装的版本。

```bash
composer install
composer check-platform-reqs
composer show easyswoole/http-annotation
composer show easyswoole/http
```

安装成功后会生成 `vendor/autoload.php` 和 `composer.lock`。保留锁文件，以后执行 `composer install` 可以安装相同的版本。下文所有文件路径都从 `order-demo/` 算起。

**检查结果**　所有平台检查都应显示 `success`。如果提示缺少扩展，先看[安装问题](faq.md#install)。新项目可以继续[第 2 章](controller.md)。

<a id="existing"></a>
## 接入已有项目

在原项目根目录确认当前依赖。若尚未安装注解组件，第一条命令会提示找不到包。

```bash
composer show easyswoole/http-annotation
composer show easyswoole/http
```

本教程使用注解组件 5.x 和 HTTP 4.x。若项目依赖的主框架仍要求注解组件 `^4.0`，请保留现有依赖，另建目录体验 5.x。使用 4.x 时可参考官网的[注解控制器教程](https://www.easyswoole.com/Http/AnnotationController/index.md)。

已有项目需要正式版时使用 `^5.0`，并按所安装版本对应的标签阅读文档。请先确认该版本支持要用的功能。若遇到版本冲突，可用 `composer why-not easyswoole/http-annotation 5.0.4` 定位限制版本的包。

```bash
composer require "easyswoole/http-annotation:^5.0"
composer check-platform-reqs
```

已使用 HTTP 4.x 分发请求、能自动加载 `App\` 的项目，可以直接参考[订单控制器](controller.md#controller)。沿用项目自己的启动入口、路由和异常处理，已有 `Router.php` 时只添加新路由。

主框架项目请参考[启动 HTTP 服务](https://www.easyswoole.com/Http/Basics/start.md)和[认识控制器](https://www.easyswoole.com/Http/Controller/index.md)。下章的 `server.php` 只供独立项目使用。

---

[教程目录](../../README.md#guide) · [下一章 · 第一个 GET 接口](controller.md)
