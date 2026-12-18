    function renderGroup(group, path) {
        content.innerHTML = '<h1>' + escapeHtml(path.join('.')) + '</h1>'
            + (group.descriptionHtml || description(group.description))
            + (Object.keys(group.onRequestParams || {}).length
                ? '<h3>公共请求参数</h3>' + parameterTable(group.onRequestParams)
                : '');
    }

    function renderApi(api, group) {
        const common = Object.fromEntries(Object.entries(group.onRequestParams || {})
            .filter(([, param]) => !(param.ignoreAction || []).includes(api.apiName)));
        // 根对象和根列表由控制器独立解析，只有普通 action 参数会覆盖公共参数。
        const params = api.isRootParam ? api.requestParams : {...common, ...api.requestParams};
        const separate = api.isRootParam && Object.keys(common).length > 0;
        activeTryApi = api;
        activeTryParams = Object.entries(params);
        if (separate) {
            activeTryParams = Object.entries(common).map(([name, param]) => [name, param, 'common'])
                .concat(activeTryParams);
        }
        content.innerHTML = '<div class="api-heading"><h1 class="api-title">' + escapeHtml(api.apiName)
            + (api.deprecated === true ? '<span class="api-deprecated-label">已废弃</span>' : '') + '</h1><button type="button" class="try-button" id="try-open">立即尝试</button></div>'
            + '<h3>请求地址</h3>' + requestAddress(api)
            + '<h3>接口说明</h3>' + (api.descriptionHtml || description(api.description))
            + (separate ? '<h3>公共请求参数</h3>' + parameterTable(common) : '')
            + '<h3>请求参数</h3>' + parameterTable(params)
            + '<h3>响应参数</h3>' + responseParameterTable(api.responseParams)
            + '<h3>请求示例</h3>' + examples(api.requestExamples, '请求示例')
            + '<h3>成功响应示例</h3>' + examples(api.responseExamples.success, '成功响应示例')
            + '<h3>失败响应示例</h3>' + examples(api.responseExamples.fail, '失败响应示例');
    }

    function handleMenuClick(event) {
        const target = event.target.closest('button[data-path], a[data-api]');
        if (!target || !sideBar.contains(target)) return;
        event.preventDefault();
        const path = JSON.parse(target.dataset.path);
        const group = findGroup(path);
        if (!group) return;
        if (target.matches('button')) {
            const list = target.nextElementSibling;
            list.hidden = !list.hidden;
            target.setAttribute('aria-expanded', String(!list.hidden));
            target.querySelector('.menu-arrow').textContent = list.hidden ? '▸' : '▾';
            renderGroup(group, path);
            activeTryApi = null;
        } else {
            const api = group.apiList[target.dataset.api];
            if (!api) return;
            sideBar.querySelectorAll('a.active').forEach(link => link.classList.remove('active'));
            target.classList.add('active');
            renderApi(api, group);
        }
        activeDocument = {path, apiName: target.matches('button') ? null : target.dataset.api};
        setDocumentHash();
        renderRightMenu();
        window.scrollTo(0, 0);
    }
    function closeTryDialog() {
        if (!tryDialog.open) return;
        if (tryController) tryController.abort();
        tryDialog.close();
    }

    function handleTryEscape(event) {
        const isEscape = event.key === 'Escape' || event.key === 'Esc'
            || event.code === 'Escape' || event.keyCode === 27;
        if (!tryDialog.open || !isEscape) return;
        event.preventDefault();
        event.stopPropagation();
        closeTryDialog();
    }

    // 全局搜索：索引递归分组，保留完整路径以区分同名接口。
