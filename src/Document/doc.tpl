<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{title}}</title>
<style>{{styles}}</style>
</head>
<body>
<aside>
<header><span class="mark">{ }</span><strong>{{title}}</strong></header>
<input id="search" type="search" placeholder="搜索接口、路径、分组或说明" aria-label="搜索文档">
<nav aria-label="文档导航"></nav>
</aside>
<main></main>
<template id="try-template">
    <dialog class="debug" aria-labelledby="try-title">
        <header>
            <h2 id="try-title"></h2>
            <button type="button" class="close">关闭</button>
        </header>
        <div class="try-content">
            <label class="try-project">项目地址
                <input aria-label="项目地址" spellcheck="false" placeholder="https://api.example.com，可含路径前缀">
            </label>
            <div class="try-address">
                <input aria-label="请求地址" required spellcheck="false" placeholder="填写完整的 HTTP 或 HTTPS 地址">
                <button type="button" class="reset-address">还原地址</button>
            </div>
            <p class="muted hint"></p>
            <p class="origin-notice" role="status" hidden></p>
            <details class="try-headers">
                <summary>附加请求头</summary>
                <textarea aria-label="附加请求头" spellcheck="false" placeholder="Authorization: Bearer …&#10;X-Trace-Id: demo"></textarea>
                <p class="muted">每行一个名称和值，用冒号分隔。已在下方勾选的 HEADER 无需重复填写。</p>
            </details>
            <div class="try-fields" role="group" aria-label="请求参数"></div>
            <section class="try-result" aria-live="polite" hidden></section>
        </div>
        <div class="try-actions">
            <label>超时（秒） <input type="number" min="1" max="300" required value="30"></label>
            <label title="跳转到其他站点时，自定义请求头可能随请求转发">
                <input class="follow" type="checkbox"> 自动跟随重定向
            </label>
            <button type="button" class="primary">发送请求</button>
        </div>
    </dialog>
</template>
<script type="application/json" id="data">{{data}}</script>
<script>{{script}}</script>
</body>
</html>
