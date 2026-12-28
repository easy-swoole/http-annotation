'use strict';
const {doc, markdown, exampleParams} = JSON.parse(document.getElementById('data').textContent);
const main = document.querySelector('main');
const nav = document.querySelector('nav');
const search = document.getElementById('search');
const groupHash = group => '#group/' + encodeURIComponent(group.groupName);
const pages = new Map();
let home = '';
if (doc.description?.trim()) {
    home = '#project';
    pages.set(home, {title: '项目说明'});
}
for (const group of doc.groups) {
    if (group.description?.trim()) pages.set(groupHash(group), {group, title: '分组说明'});
    for (const api of group.apis) {
        const hash = '#api/' + encodeURIComponent(group.groupName) + '/' + encodeURIComponent(api.action);
        pages.set(hash, {group, api});
        home ||= hash;
    }
}

const defaultHost = doc.host || (location.protocol === 'file:' ? '' : location.origin);
let projectHost = defaultHost;

function el(tag, text, cls) {
    const node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (cls) node.className = cls;
    return node;
}
const verb = method => el('span', method, 'verb ' + method);
const muted = text => el('div', text, 'muted');
const joinPath = (base, key) => !key || /[.\[\]]/.test(key)
    ? base + '[' + JSON.stringify(key) + ']' : base ? base + '.' + key : key;

function describe(parent, data) {
    if (!data.description) return;
    const node = el('div');
    if (data.isMarkdown) {
        node.className = 'markdown';
        node.innerHTML = markdown[data.description];
    } else {
        node.className = 'blurb';
        node.textContent = data.description;
    }
    parent.append(node);
}

let closedBeforeSearch;
function navigation() {
    const filter = search.value.trim().toLowerCase();
    if (filter && !closedBeforeSearch) {
        closedBeforeSearch = new Set(Array.from(nav.querySelectorAll('details:not([open])'), folder => folder.dataset.group));
    }
    nav.replaceChildren();
    const groups = new Map();
    for (const [hash, {group, api, title}] of pages) {
        const description = (api ?? group ?? doc).description;
        const match = [group?.groupName, group?.controller, title, api?.action, api?.path, api?.method, description];
        if (filter && !match.join(' ').toLowerCase().includes(filter)) continue;
        let parent = nav;
        let path = '';
        for (const name of group?.groupName.split('.') ?? []) {
            path += '.' + name;
            if (!groups.has(path)) {
                const folder = el('details');
                folder.dataset.group = path;
                folder.open = !!filter || !closedBeforeSearch?.has(path);
                folder.append(el('summary', name));
                parent.append(folder);
                groups.set(path, folder);
            }
            parent = groups.get(path);
        }
        const link = el('a');
        link.href = hash;
        if (api) {
            link.title = api.method + ' ' + api.path + '\n' + group.controller + '::' + api.action;
            link.append(verb(api.method), el('span', api.action));
            parent.insertBefore(link, parent.querySelector(':scope > details'));
        } else {
            link.className = 'guide';
            link.textContent = title;
            // Child groups may have been scanned before their parent.
            if (group) parent.firstElementChild.after(link);
            else nav.append(link);
        }
    }
    if (!filter) closedBeforeSearch = null;
    if (!nav.firstChild && filter) nav.append(muted('没有匹配的页面'));
}

function selectPage() {
    nav.querySelector('a.active')?.classList.remove('active');
    const hash = location.hash || home;
    if (!pages.has(hash)) return;
    const link = nav.querySelector('a[href="' + hash + '"]');
    if (!link) return;
    link.classList.add('active');
    for (let folder = link.parentNode; folder !== nav; folder = folder.parentNode) folder.open = true;
    link.scrollIntoView({block: 'nearest'});
}

function constraints(parent, group) {
    for (const rule of [...group.skipRules || [], ...group.rules || []]) {
        const line = el('li', rule.description);
        parent.append(line);
        for (const [branch, name] of [['then', '命中时'], ['else', '未命中时']]) {
            const child = rule[branch];
            if (!child || !(child.rules.length + child.skipRules.length)) continue;
            const list = el('ul');
            line.append(muted(name), list);
            constraints(list, child);
        }
    }
}
function typeName(data) {
    return data.items ? (data.items.type || 'mixed') + '[]' : data.type || '未指定';
}
function showEnum(parent, data) {
    for (const item of data.items?.enum || data.enum || []) {
        parent.append(el('code', item.name + ' = ' + item.text), ' ');
    }
}

function copyButton(pre) {
    const button = el('button', '复制', 'copy');
    button.onclick = async () => {
        try {
            await navigator.clipboard.writeText(pre.textContent);
            button.textContent = '已复制';
        } catch {
            button.textContent = '请手动复制';
        }
        setTimeout(() => button.textContent = '复制', 1800);
    };
    return button;
}

function appendExample(parent, text) {
    const pre = el('pre', text);
    const block = el('div', null, 'example-body');
    block.append(copyButton(pre), pre);
    parent.append(block);
}

function sampleButton(field, sample) {
    const button = el('button', null, 'sample');
    button.title = sample.text;
    button.setAttribute('aria-haspopup', 'dialog');
    if (sample.description) button.append(el('span', sample.description, 'muted'));
    button.append(el('code', sample.text));
    button.onclick = () => {
        const dialog = el('dialog');
        const title = field + ' · 示例';
        dialog.setAttribute('aria-label', title);
        const close = el('button', '关闭');
        close.onclick = () => dialog.close();
        dialog.onclose = () => dialog.remove();
        const header = el('header');
        header.append(el('strong', title), close);
        dialog.append(header);
        if (sample.description) dialog.append(muted(sample.description));
        appendExample(dialog, sample.text);
        main.append(dialog);
        dialog.showModal();
    };
    return button;
}

function fieldTable(parent, list, action, base = '') {
    if (!list.length) return;
    if (action && list.some(field => field.fields.length || field.items?.fields.length)) {
        parent.append(el('p', '子字段的必填要求在所属对象参与绑定时生效，列表中的每个元素分别校验。', 'muted nested-hint'));
    }
    const table = el('table', null, action ? 'fields request' : 'fields response');
    const head = el('thead');
    const row = el('tr');
    const columns = action ? ['字段', '类型', '来源', '必填性', '说明与约束'] : ['字段', '类型', '可空性', '说明'];
    for (const title of [...columns, '示例']) row.append(el('th', title));
    head.append(row);
    const body = el('tbody');
    fields(body, list, base, action);
    table.append(head, body);
    parent.append(table);
}

const presenceLabels = {required:'必填', optional:'可省略', conditional:'条件必填', constrained:'受规则限制'};
const presenceText = field => field.autoCreate && field.required === 'optional' ? '自动创建' : presenceLabels[field.required];

function fieldNotes(info, field) {
    if (field.sources?.includes('RAW_POST')) info.append(muted('读取完整请求体，空正文按空字符串处理。'));
    if (field.autoCreate) info.append(muted('缺键时自动创建，仍校验子字段'));
    if (field.hasDefault) info.append(el('code', '默认 ' + field.defaultText), ' ');
    if (field.xml?.kind === 'item') info.append(el('code', 'XML 子元素 ' + field.xml.name), ' ');
    showEnum(info, field);
    if (field.preHandler) info.append(muted('提交原始值，服务端预处理后再转换类型'));
    for (const [policy, title] of [['treatAsMissing','视为缺失'], ['treatAsNull','转为 null']]) {
        const values = Object.values(field[policy] || {});
        if (values.length) info.append(muted(title + ' · ' + values.map(v => v.text).join('，')));
    }
    if (field.rules?.length || field.skipRules?.length) {
        const rules = el('ul');
        constraints(rules, field);
        info.append(rules);
    }
    if (field.items?.rules?.length || field.items?.skipRules?.length) {
        const items = el('ul');
        constraints(items, field.items);
        info.append(muted('每个元素'), items);
    }
}

function fields(body, list, base = '', action) {
    for (const field of list) {
        const row = el('tr', null, 'field');
        const key = field.key ?? field.name;
        const xmlKey = field.xml?.kind === 'text' ? '#text' : field.xml?.kind === 'attribute' ? '@' + key : key;
        const path = joinPath(base, key);
        const xmlPath = xmlKey === key ? path : joinPath(base, xmlKey);
        const mixed = xmlPath !== path && field.sources.length > 1;
        const label = mixed ? field.sources.map(from => {
            const position = from === 'XML' ? xmlPath : path;
            return from + (position.startsWith('[') ? '' : '.') + position;
        }).join(' → ') : xmlPath;
        const name = el('th');
        name.scope = 'row';
        name.append(el('b', label));
        if (field.deprecated) name.append(' ', el('span', '已弃用', 'flag'));
        const fullType = typeName(field);
        const type = el('td', (field.sources && field.nullable ? '?' : '') + fullType.split('\\').at(-1), 'type');
        if (fullType.includes('\\')) type.title = fullType;
        row.append(name, type);
        if (field.sources) {
            const source = el('td', field.sources.join(' → '), 'source');
            if (field.method !== action) source.append(muted(field.method));
            const presence = el('td');
            presence.append(el('span', presenceText(field), 'tag ' + field.required));
            row.append(source, presence);
        } else {
            row.append(el('td', field.nullable === null ? '可空性未知' : field.nullable ? '可空' : '不可空', 'muted'));
        }
        const cell = el('td', null, 'info');
        const info = el('div', null, 'notes');
        cell.append(info);
        describe(info, field);
        fieldNotes(info, field);
        const samples = el('td', null, 'samples');
        for (const sample of field.examples) samples.append(sampleButton(label, sample));
        row.append(cell, samples);
        body.append(row);
        fields(body, field.items?.fields || field.fields, path + (field.items ? '[]' : ''), action);
    }
}

function foldNotes() {
    const long = Array.from(main.querySelectorAll('.notes:not(.expanded)'))
        .map(node => [node, node.scrollHeight > node.clientHeight + 1]);
    for (const [node, clipped] of long) {
        const toggle = node.nextElementSibling;
        if (!clipped) toggle?.remove();
        if (!clipped || toggle) continue;
        const button = el('button', '展开');
        button.setAttribute('aria-expanded', 'false');
        button.onclick = () => {
            const open = node.classList.toggle('expanded');
            button.textContent = open ? '收起' : '展开';
            button.setAttribute('aria-expanded', String(open));
        };
        node.after(button);
    }
}

function showHeaders(parent, headers) {
    for (const [key, value] of Object.entries(headers)) {
        for (const line of [value].flat()) parent.append(el('div', key + ': ' + line, 'muted'));
    }
}

function httpStatus(code) {
    const status = el('span', 'HTTP ' + code, 'status');
    if (code >= 200 && code < 300) {
        status.classList.add('success');
    } else if (code >= 300 && code < 400) {
        status.classList.add('redirect');
    } else if (code >= 400 && code < 600) {
        status.classList.add('failure');
    }
    return status;
}

function examples(api, params) {
    if (api.examples.length) main.append(el('h2', '报文示例'));
    for (const [i, sample] of api.examples.entries()) {
        const box = el('details', null, 'panel example');
        const summary = el('summary');
        const code = sample.response?.statusCode;
        if (code != null) {
            summary.append(httpStatus(code));
        } else {
            const kind = !sample.response ? '仅请求' : sample.request ? '请求与响应' : '仅响应';
            summary.append(el('span', kind, 'status'));
        }
        summary.append(sample.title || '示例 ' + (i + 1));
        box.append(summary);
        describe(box, sample);
        for (const [type, msg] of [['请求', sample.request], ['响应', sample.response]]) {
            if (!msg) continue;
            box.append(el('h3', type + (msg.statusCode ? ' · HTTP ' + msg.statusCode : '')));
            describe(box, msg);
            if (msg === sample.request) {
                for (const [part, text] of Object.entries(params?.[i] || {})) appendExample(box, part + ' ' + text);
            }
            showHeaders(box, msg.headers);
            if (msg.body !== null) appendExample(box, msg.body);
        }
        main.append(box);
    }
}
function page() {
    selectPage();
    main.querySelector('.debug[open]')?.close();
    main.replaceChildren();
    const entry = pages.get(location.hash || home);
    if (!entry) {
        main.append(el('h1', location.hash ? '页面不存在' : '暂无接口'));
        return;
    }
    if (entry.api) renderApi(entry.group, entry.api);
    else renderDescription(entry.group, entry.title);
    window.scrollTo(0, 0);
}

function renderDescription(group, title) {
    main.append(muted(group?.groupName ?? doc.projectName), el('h1', title));
    describe(main, group ?? doc);
}

function renderApi(group, api) {
    const path = muted('');
    const hash = groupHash(group);
    if (pages.has(hash)) {
        const link = el('a', group.groupName);
        link.href = hash;
        link.title = '查看分组说明';
        path.append(link);
    } else {
        path.append(group.groupName);
    }
    path.append(' / ' + group.controller + '::' + api.action);
    main.append(path);
    const heading = el('h1');
    heading.append(verb(api.method), el('span', api.path, 'endpoint-path'));
    if (api.deprecated) heading.append(el('span', '已弃用', 'flag'));
    const endpoint = el('div', null, 'endpoint');
    endpoint.append(heading, debugButton(api));
    main.append(endpoint);
    describe(main, api);
    main.append(el('h2', '请求参数'));
    if (api.request.fields.length) fieldTable(main, api.request.fields, api.action);
    else main.append(muted('无客户端参数'));
    if (api.responses.length) main.append(el('h2', '响应'));
    for (const response of api.responses) {
        const box = el('div', null, 'response-block');
        if (response.statusCode != null) box.append(httpStatus(response.statusCode));
        box.append(el('strong', [response.contentType, typeName(response)].filter(Boolean).join(' · ')));
        describe(box, response);
        showHeaders(box, response.headers);
        showEnum(box, response);
        fieldTable(box, response.items?.fields || response.fields, null, response.items ? '[]' : '');
        main.append(box);
    }
    examples(api, exampleParams[group.controller + '::' + api.action]);
    foldNotes();
}
search.oninput = () => {
    navigation();
    selectPage();
};
window.onhashchange = page;
window.onresize = foldNotes;

function httpUrl(value) {
    if (!/^https?:\/\//i.test(value)) return null;
    try { return new URL(value); } catch { return null; }
}

function growOnPaste(event) {
    if (event.inputType !== 'insertFromPaste') return;
    const input = event.target;
    if (input.tagName === 'TEXTAREA' && input.scrollHeight > input.clientHeight) {
        const limit = Math.min(240, window.innerHeight * 0.32);
        if (input.offsetHeight < limit) input.style.height = Math.min(input.scrollHeight + 2, limit) + 'px';
    }
}

function inputGuide(field, from, path, action) {
    const guide = el('details', null, 'input-guide');
    const summary = el('summary', path);
    const type = (field.nullable ? '?' : '') + typeName(field).split('\\').at(-1);
    const hint = [type, presenceText(field)];
    if (from === 'HEADER') hint.push(field.type === 'array' ? '取全部值' : '取首值');
    if (field.method !== action) hint.push(field.method);
    if (field.preHandler) hint.push('预处理');
    if (field.sources.length > 1) hint.push(field.sources.join(' → '));
    if (field.description) hint.push(field.description);
    summary.title = hint.join(' · ');
    const meta = el('small', summary.title);
    summary.append(meta);
    guide.append(summary);
    if (field.sources.length > 1) {
        guide.append(muted('按顺序读取首个存在的键，空串和 null 也算存在。'));
    }
    if (from === 'ROUTE') guide.append(muted('路径需有 {' + field.key + '}，直接填写实际地址时请取消勾选。'));
    fieldNotes(guide, field);
    if (field.preHandler && ['GET','POST'].includes(from)) {
        guide.append(muted('文本按原值发送，JSON 会将对象和数组展开成多个键。'));
    }
    if (guide.childElementCount === 1 && !field.description) {
        const plain = el('div', path, 'input-name');
        plain.append(meta);
        return plain;
    }
    return guide;
}

function fieldInput(section, field, from, keys, path) {
    const title = from + ' · ' + path;
    const check = el('input');
    check.type = 'checkbox';
    check.title = '发送此字段（取消则省略）';
    check.setAttribute('aria-label', '发送 ' + title);
    section.checks.push(check);
    const row = el('div', null, 'control');
    const label = el('div');
    const group = el('div', null, 'input');
    row.append(label, group);
    section.rows.append(row);
    const multiline = ['POST','GET','JSON'].includes(from);
    const input = el(multiline ? 'textarea' : 'input');
    if (!multiline) input.type = from === 'FILE' ? 'file' : 'text';
    input.setAttribute('aria-label', title);
    const structured = multiline && !field.preHandler && (field.type === 'array' || field.type === 'object');
    input.placeholder = structured ? 'JSON 数组或对象' : '原始输入';
    if (from === 'HEADER') input.placeholder = '单个请求头值';
    if (from === 'ROUTE') input.placeholder = '替换 {' + field.key + '}，手写实际路径时取消勾选';
    const format = el('select');
    const variants = from === 'JSON' ? ['文本', 'JSON', 'null'] : ['文本', 'JSON'];
    if (multiline) {
        format.setAttribute('aria-label', title + ' 格式');
        for (const variant of variants) format.append(new Option(variant, variant));
        if (structured) format.value = 'JSON';
        input.rows = format.value === 'JSON' ? 3 : 1;
        input.spellcheck = false;
        format.onchange = () => {
            input.rows = format.value === 'JSON' ? 3 : 1;
            check.checked = true;
            section.refresh();
            input.disabled = format.value === 'null';
        };
        group.append(format);
    }
    input.oninput = () => {
        if (!check.checked) {
            check.checked = true;
            section.refresh();
        }
    };
    group.prepend(check, input);
    return {from, keys, check, input, format, label};
}

function debugFields(dialog, {request, action}) {
    let nextId = 0;
    function control(parent, title, input) {
        const row = el('div', null, 'control');
        const label = el('label', title);
        input.id = 'debug-' + nextId++;
        label.htmlFor = input.id;
        row.append(label, input);
        parent.append(row);
    }

    const mode = request.bodyMode;
    const inputs = new Map();
    const names = {ROUTE:'路径参数', HEADER:'请求头', GET:'Query 查询参数', POST:'Form 表单', JSON:'JSON 正文', FILE:'上传文件'};
    const groups = new Map();
    const panel = dialog.querySelector('.try-fields');
    const raw = el('input');
    raw.type = 'checkbox';
    raw.checked = ['raw', 'json-raw', 'xml'].includes(mode);
    const media = el('input');
    media.value = 'text/plain';
    const source = el('textarea');
    source.setAttribute('aria-label', '请求原文');
    source.spellcheck = false;
    source.placeholder = '完整正文，按原文发送';

    // Group by wire location, independently of each method's lookup order.
    function add(field, from, keys, primary) {
        if (!groups.has(from)) {
            groups.set(from, {rows: el('div'), checks: [], open: false});
        }
        const section = groups.get(from);
        section.open ||= primary || from === 'HEADER';
        const id = JSON.stringify([from, from === 'HEADER' ? keys[0].toLowerCase() : keys]);
        const path = keys.reduce(joinPath, '');
        if (!inputs.has(id)) {
            inputs.set(id, fieldInput(section, field, from, keys, path));
        }
        const entry = inputs.get(id);
        if (field.preHandler && entry.format.value === 'JSON') {
            entry.format.value = '文本';
            entry.input.rows = 1;
            entry.input.placeholder = '原始输入';
        }
        entry.label.append(inputGuide(field, from, path, action));
        if (from === 'HEADER' || field.preHandler) return;
        for (const child of field.fields) add(child, from, [...keys, child.key], primary);
    }
    for (const field of request.fields) {
        const editable = field.sources.filter(from => Object.hasOwn(names, from) && !(from === 'JSON' && mode === 'json-raw'));
        editable.forEach((from, i) => add(field, from, [field.key], i === 0));
    }
    for (const [from, name] of Object.entries(names)) {
        const group = groups.get(from);
        if (!group) continue;
        const box = el('details', null, 'input-section');
        box.dataset.source = from;
        box.open = group.open;
        const count = el('span');
        const summary = el('summary', name);
        summary.append(count);
        box.append(summary);
        if (from === 'HEADER' && request.fields.some(field => field.type === 'array' && field.sources.includes(from))) {
            box.append(muted('此窗口每个请求头只能发送一个值，逗号不会拆分。要发送同名请求头，请用 curl 重复指定 -H。'));
        }
        const switchable = (from === 'POST' && mode === 'form') || from === 'JSON';
        if (switchable) control(box, '改用原文', raw);
        box.append(group.rows);
        if (switchable) box.append(source);
        group.refresh = () => {
            const useRaw = switchable && raw.checked;
            group.rows.hidden = useRaw;
            if (switchable) source.hidden = !useRaw;
            count.textContent = useRaw ? '原文模式' : '已选 ' + group.checks.filter(c => c.checked).length + ' / ' + group.checks.length;
        };
        if (switchable) raw.onchange = group.refresh;
        for (const check of group.checks) check.onchange = group.refresh;
        group.refresh();
        panel.append(box);
    }
    if (raw.checked) {
        if (mode === 'raw') control(panel, 'Content-Type', media);
        panel.append(el('strong', {xml:'XML 原文', 'json-raw':'JSON 原文', raw:'请求原文'}[mode]), source);
    }
    return {inputs, raw, source, media, headers: groups.get('HEADER')};
}

function debugButton(api) {
    const button = el('button', '立即尝试', 'primary try-open');
    button.setAttribute('aria-haspopup', 'dialog');
    let dialog;
    button.onclick = () => {
        dialog ??= createDebugDialog(api);
        dialog.showModal();
    };
    return button;
}

function createDebugDialog(api) {
    const mode = api.request.bodyMode;
    const dialog = document.getElementById('try-template').content.firstElementChild.cloneNode(true);
    dialog.querySelector('h2').textContent = api.action + ' · 立即尝试';
    dialog.querySelector('.close').onclick = () => dialog.close();
    const address = dialog.querySelector('.try-address input');
    address.before(verb(api.method));
    const project = dialog.querySelector('.try-project input');
    const extraHeaders = dialog.querySelector('.try-headers textarea');
    project.value = projectHost;
    function resetAddress() {
        projectHost = project.value.trim() || defaultHost;
        address.value = projectHost.replace(/\/+$/, '') + '/' + api.path.replace(/^\/+/, '');
        dialog.querySelector('.hint').textContent = projectHost
            ? '项目地址适用于当前页面的所有接口。下方参数仅发送勾选项，Cookie 由浏览器管理。'
            : '请填写项目地址，或直接修改本次请求的完整 HTTP 或 HTTPS 地址。';
    }
    project.oninput = resetAddress;
    dialog.addEventListener('input', growOnPaste);
    const {inputs, raw, source, media, headers} = debugFields(dialog, api);
    const follow = dialog.querySelector('.follow');
    const notice = dialog.querySelector('.origin-notice');
    const headerSummary = dialog.querySelector('.try-headers summary');
    extraHeaders.oninput = () => {
        const count = extraHeaders.value.split('\n').filter(line => line.trim()).length;
        headerSummary.textContent = count ? '附加请求头（已填写 ' + count + ' 项）' : '附加请求头';
    };
    function syncOrigin(url) {
        if (!url) return;
        if (origin && origin !== url.origin) {
            let changed = !!extraHeaders.value || follow.checked;
            extraHeaders.value = '';
            extraHeaders.oninput();
            follow.checked = false;
            for (const {from, check} of inputs.values()) {
                if (from === 'HEADER' && check.checked) {
                    check.checked = false;
                    changed = true;
                }
            }
            headers?.refresh();
            notice.hidden = !changed;
            notice.textContent = '已切换站点，附加请求头已清空，HEADER 和自动跟随重定向已取消勾选。';
        }
        origin = url.origin;
    }
    address.onchange = project.onchange = () => syncOrigin(httpUrl(address.value.trim()));
    dialog.querySelector('.reset-address').onclick = () => {
        resetAddress();
        address.onchange();
    };
    resetAddress();
    let origin = httpUrl(address.value)?.origin;
    const submit = dialog.querySelector('.primary');
    const timeout = dialog.querySelector('input[type=number]');
    const result = dialog.querySelector('.try-result');
    let controller;
    dialog.onclose = () => {
        controller?.abort();
        clearResult(result);
    };
    submit.onclick = async () => {
        address.value = address.value.trim();
        if (!address.reportValidity() || !timeout.reportValidity()) return;
        submit.disabled = true;
        clearResult(result);
        result.hidden = false;
        result.textContent = '请求中…';
        controller = new AbortController();
        const seconds = timeout.valueAsNumber;
        const timer = setTimeout(() => controller.abort('timeout'), seconds * 1000);
        try {
            const endpoint = httpUrl(address.value);
            if (!endpoint) throw new Error('请填写完整的 HTTP 或 HTTPS 接口地址');
            syncOrigin(endpoint);
            const request = prepareRequest(api.method, mode, address.value, inputs.values(), raw.checked, source.value, media.value);
            addHeaders(request.init.headers, extraHeaders.value, mode);
            const url = new URL(request.url);
            request.init.redirect = follow.checked ? 'follow' : 'manual';
            const start = performance.now();
            const response = await fetch(url, {...request.init, signal: controller.signal});
            await showResult(result, response, url, start, controller.signal);
        } catch (error) {
            if (!dialog.open) return;
            const message = controller.signal.reason === 'timeout' ? '请求超时（' + seconds + ' 秒）'
                : controller.signal.aborted ? '已取消请求' : error.message;
            const pending = result.querySelector('.receiving');
            const failure = el('div', pending ? '接收正文失败，' + message : message, 'request-error');
            if (pending) pending.replaceWith(failure);
            else result.replaceChildren(failure);
            if (error.message === 'Failed to fetch') result.append(muted('请检查接口地址、网络、跨域凭据配置及重定向目标。'));
        } finally {
            clearTimeout(timer);
            controller = null;
            submit.disabled = false;
            if (dialog.open) result.scrollIntoView({block: 'start'});
        }
    };
    main.append(dialog);
    return dialog;
}

function addHeaders(headers, text, mode) {
    for (const [i, line] of text.split('\n').entries()) {
        if (!line.trim()) continue;
        const colon = line.indexOf(':');
        const name = line.slice(0, colon).trim();
        if (colon < 1 || !name) throw new Error('附加请求头第 ' + (i + 1) + ' 行应为 名称: 值');
        setHeader(headers, name, line.slice(colon + 1).trim(), mode);
    }
}

function setHeader(headers, name, value, mode) {
    if (/^(cookie|set-cookie|host|content-length|origin)$/i.test(name)) {
        throw new Error(name + ' 由浏览器管理');
    }
    if (mode === 'multipart' && name.toLowerCase() === 'content-type') {
        throw new Error('文件表单的 Content-Type 和 boundary 由浏览器生成');
    }
    if (headers.has(name)) throw new Error('请求头 ' + name + ' 已设置，请勿重复填写');
    headers.set(name, value);
}

function append(target, seen, key, value) {
    if (value === null) throw new Error(key + ' 无法通过查询串或表单提交 null');
    if (typeof value === 'object') {
        const entries = Object.entries(value);
        if (!entries.length) throw new Error(key + ' 无法通过查询串或表单提交空数组或空对象');
        for (const [name, child] of entries) append(target, seen, key + '[' + name + ']', child);
        return;
    }
    if (seen.has(key)) throw new Error(key + ' 重复提交，请检查字段名');
    seen.add(key);
    target.append(key, value);
}

function setField(current, keys, value) {
    // Only intermediate objects created here may receive additional child fields.
    const conflict = '请分别填写子字段或直接填写完整对象';
    for (const part of keys.slice(0, -1)) {
        if (!Object.hasOwn(current, part)) current[part] = Object.create(null);
        current = current[part];
        if (!current || Object.getPrototypeOf(current) !== null) throw new Error(conflict);
    }
    const key = keys.at(-1);
    if (Object.hasOwn(current, key)) throw new Error(conflict);
    current[key] = value;
}
function prepareRequest(method, mode, path, inputs, raw, source, media) {
    const headers = new Headers();
    if (mode !== 'none' && mode !== 'multipart') {
        headers.set('Content-Type', {'json':'application/json', 'json-raw':'application/json', form:'application/x-www-form-urlencoded',
            xml:'application/xml', raw:media}[mode]);
    }
    const query = new URLSearchParams();
    const route = new Map();
    const form = mode === 'multipart' ? new FormData() : new URLSearchParams();
    // Preserve the original query bytes, including repeated keys and signatures.
    const [, origin = '', pathname, search = ''] = /^(https?:\/\/[^/?#]*)?([^?#]*)(\?[^#]*)?/i.exec(path);
    const textKeys = {GET: new Set(new URLSearchParams(search).keys()), POST: new Set()};
    const data = {GET: Object.create(null), POST: Object.create(null), JSON: Object.create(null)};
    for (const {from, keys, check, input, format} of inputs) {
        if (!check.checked || (raw && ['POST','JSON'].includes(from))) continue;
        const key = keys[0];
        if (from === 'FILE') {
            if (input.files.length) form.append(key, input.files[0]);
            continue;
        }
        let value = input.value;
        if (format.value === 'null') value = null;
        if (format.value === 'JSON') {
            try {
                value = JSON.parse(value, (_, item) => {
                    if (typeof item === 'number' && Math.abs(item) > Number.MAX_SAFE_INTEGER) {
                        throw new Error('超出安全整数范围，请使用文本或原文模式提交');
                    }
                    return item;
                });
            } catch (error) {
                throw new Error(from + ' · ' + keys.reduce(joinPath, '') + ' 的 JSON 解析失败，' + error.message);
            }
        }
        if (from === 'HEADER') setHeader(headers, key, value, mode);
        if (from === 'ROUTE') route.set(key, value);
        if (Object.hasOwn(data, from)) setField(data[from], keys, value);
        if (from === 'POST' || from === 'GET') {
            const name = key + keys.slice(1).map(k => '[' + k + ']').join('');
            append(from === 'POST' ? form : query, textKeys[from], name, value);
        }
    }
    const unused = new Set(route.keys());
    const resolved = pathname.replace(/\{([^{}]+)\}/g, (_, key) => {
        if (!route.has(key) || route.get(key) === '') throw new Error('请填写路径参数 ' + key);
        unused.delete(key);
        return encodeURIComponent(route.get(key));
    });
    for (const key of unused) {
        throw new Error('ROUTE · ' + key + ' 在路径中没有对应的 {' + key + '} 占位符，请取消勾选或修改地址');
    }
    const url = origin + resolved + search + (query.size ? (search ? '&' : '?') + query : '');
    const init = {method, headers, credentials: 'include'};
    if (raw) init.body = source;
    else if (mode === 'json') init.body = JSON.stringify(data.JSON);
    else if (mode === 'form' || mode === 'multipart') init.body = form;
    return {url, init};
}
navigation();
page();
