'use strict';
const {doc, markdown} = JSON.parse(document.getElementById('data').textContent);
const main = document.querySelector('main');
const nav = document.querySelector('nav');
const search = document.getElementById('search');
const entries = doc.groups.flatMap(group => group.apis.map(api => ({group, api})));

function el(tag, text, cls) {
    const node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (cls) node.className = cls;
    return node;
}
const verb = method => el('span', method, 'verb ' + method);
const muted = text => el('div', text, 'muted');
const json = value => JSON.stringify(value, null, 2);
const joinPath = (base, key) => !key || /[.\[\]]/.test(key)
    ? base + '[' + JSON.stringify(key) + ']' : base ? base + '.' + key : key;

function describe(parent, data) {
    if (!data.description) return;
    const node = el('div');
    if (data.isMarkdown) node.innerHTML = markdown[data.description];
    else {
        node.className = 'blurb';
        node.textContent = data.description;
    }
    parent.append(node);
}

function navigation(current) {
    nav.replaceChildren();
    const groups = new Map();
    entries.forEach(({group, api}, i) => {
        const match = [group.groupName, group.controller, api.action, api.path, api.method, api.description].join(' ');
        if (!match.toLowerCase().includes(search.value.trim().toLowerCase())) return;
        let parent = nav;
        let path = '';
        for (const name of group.groupName.split('.')) {
            path += '.' + name;
            if (!groups.has(path)) {
                const folder = el('details');
                folder.open = true;
                folder.append(el('summary', name));
                parent.append(folder);
                groups.set(path, folder);
            }
            parent = groups.get(path);
        }
        const link = el('a', null, current === i ? 'active' : '');
        link.href = '#' + i;
        link.title = group.controller + '::' + api.action;
        link.append(verb(api.method), el('span', api.path));
        parent.append(link);
    });
    if (!groups.size) nav.append(muted('没有匹配的接口'));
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
function fields(panel, list, base = '') {
    for (const field of list) {
        const row = el('div', null, 'field');
        const key = field.key ?? field.name;
        const xmlKey = field.xml?.kind === 'text' ? '#text' : field.xml?.kind === 'attribute' ? '@' + key : key;
        const path = joinPath(base, key);
        const xmlPath = xmlKey === key ? path : joinPath(base, xmlKey);
        const mixed = xmlPath !== path && field.sources.length > 1;
        const label = mixed ? field.sources.map(from => {
            const position = from === 'XML' ? xmlPath : path;
            return from + (position.startsWith('[') ? '' : '.') + position;
        }).join(' → ') : xmlPath;
        const name = el('div');
        const info = el('div');
        const tags = el('div', null, 'row');
        name.append(el('b', label), muted((field.nullable === true ? '?' : '') + typeName(field)));
        if (field.sources) {
            name.append(muted(mixed ? field.method : field.method + ' · ' + field.sources.join(' → ')));
            const labels = {required:'必填', optional:'可省略', conditional:'条件必填', constrained:'受规则限制'};
            tags.append(el('span', labels[field.required], 'tag'));
        }
        if (field.deprecated) tags.append(el('span', '已弃用', 'flag'));
        if (field.nullable === null) tags.append(muted('可空性未知'));
        if (field.autoCreate) tags.append(muted('缺键时自动创建'));
        if (field.hasDefault) tags.append(el('code', '默认 ' + field.defaultText));
        if (field.xml?.kind === 'item') tags.append(el('code', 'XML 子元素 ' + field.xml.name));
        info.append(tags);
        describe(info, field);
        showEnum(info, field);
        if (field.preHandler) info.append(muted('先预处理，再匹配输入'));
        for (const [policy, title] of [['treatAsMissing','视为缺失'], ['treatAsNull','转为 null']]) {
            const values = Object.values(field[policy] || {});
            if (values.length) info.append(muted(title + ' · ' + values.map(v => v.text).join('，')));
        }
        const rules = el('ul');
        constraints(rules, field);
        info.append(rules);
        if (field.items?.rules?.length || field.items?.skipRules?.length) {
            const items = el('ul');
            constraints(items, field.items);
            info.append(muted('每个元素'), items);
        }
        for (const sample of field.examples) {
            info.append(muted(sample.description || '示例'), el('code', sample.text));
        }
        row.append(name, info);
        panel.append(row);
        fields(panel, field.items?.fields || field.fields, path + (field.items ? '[]' : ''));
    }
}

function showHeaders(parent, headers) {
    for (const [key, value] of Object.entries(headers)) {
        for (const line of [value].flat()) parent.append(el('div', key + ': ' + line, 'muted'));
    }
}
function examples(api) {
    if (api.examples.length) main.append(el('h2', '报文示例'));
    for (const [i, sample] of api.examples.entries()) {
        const box = el('details', null, 'panel');
        box.append(el('summary', sample.title || '示例 ' + (i + 1)));
        describe(box, sample);
        for (const [type, msg] of [['请求', sample.request], ['响应', sample.response]]) {
            if (!msg) continue;
            box.append(el('h3', type + (msg.statusCode ? ' · HTTP ' + msg.statusCode : '')));
            describe(box, msg);
            for (const part of ['route', 'query']) {
                if (msg[part] && Object.keys(msg[part]).length) box.append(el('pre', part + ' ' + json(msg[part])));
            }
            showHeaders(box, msg.headers);
            if (msg.body !== null) box.append(el('pre', msg.body));
        }
        main.append(box);
    }
}
function page() {
    const i = Number(location.hash.slice(1)) || 0;
    navigation(i);
    main.replaceChildren();
    describe(main, doc);
    if (!entries[i]) {
        main.append(el('h1', '暂无接口'));
        return;
    }
    const {api, group} = entries[i];
    main.append(muted(group.groupName + '  /  ' + group.controller + '::' + api.action));
    describe(main, group);
    const heading = el('h1');
    heading.append(verb(api.method), api.path);
    if (api.deprecated) heading.append(el('span', '已弃用', 'flag'));
    main.append(heading);
    describe(main, api);
    const panel = el('div', null, 'panel');
    fields(panel, api.request.fields);
    main.append(el('h2', '请求参数'), panel.childElementCount ? panel : muted('无客户端参数'));
    debug(api);
    if (api.responses.length) main.append(el('h2', '响应'));
    for (const response of api.responses) {
        const box = el('div', null, 'panel');
        box.append(el('strong', [response.statusCode, response.contentType, typeName(response)].filter(Boolean).join(' · ')));
        describe(box, response);
        showHeaders(box, response.headers);
        showEnum(box, response);
        fields(box, response.items?.fields || response.fields, response.items ? '[]' : '');
        main.append(box);
    }
    examples(api);
    window.scrollTo(0, 0);
}
search.oninput = () => navigation(Number(location.hash.slice(1)) || 0);
window.onhashchange = page;

function control(parent, title, input) {
    const row = el('label');
    row.append(el('span', title), input);
    parent.append(row);
    return input;
}
function debug(api) {
    const mode = api.request.bodyMode;
    const panel = el('details', null, 'debug panel');
    panel.append(el('summary', '在线调试'));
    const path = control(panel, '请求路径', el('input'));
    path.value = api.path;
    const host = (doc.host || '').replace(/\/+$/, '');
    panel.append(muted((host || '当前站点') + ' · 勾选要发送的字段，Cookie 由浏览器提供'));
    const switchable = ['form', 'json'].includes(mode);
    const raw = el('input');
    raw.type = 'checkbox';
    raw.checked = ['raw', 'json-raw', 'xml'].includes(mode);
    const media = el('input');
    media.value = 'text/plain';
    if (mode === 'raw') control(panel, 'Content-Type', media);
    const form = el('div');
    const body = el('div');
    const source = el('textarea');
    source.spellcheck = false;
    source.placeholder = '完整正文，按原文发送';
    panel.append(form);
    if (switchable) control(panel, '改用原文', raw);
    panel.append(body, source);
    const inputs = new Map();
    function add(field, from, keys) {
        if (['RAW_POST', 'COOKIE', 'XML'].includes(from) || (from === 'JSON' && mode === 'json-raw')) return;
        const id = JSON.stringify([from, from === 'HEADER' ? keys[0].toLowerCase() : keys]);
        if (!inputs.has(id)) {
            const container = ['FILE', 'JSON', 'POST'].includes(from) ? body : form;
            const key = keys.reduce(joinPath, '');
            const group = control(container, from + ' · ' + key, el('div', null, 'input'));
            const check = el('input');
            check.type = 'checkbox';
            check.title = '发送此字段（取消则省略）';
            const input = el('input');
            input.type = from === 'FILE' ? 'file' : 'text';
            input.placeholder = !field.preHandler && (field.items || field.fields.length) ? 'JSON 数组或对象' : '原始输入';
            const format = el('select');
            const variants = from === 'JSON' ? ['文本', 'JSON', 'null'] : ['文本', 'JSON'];
            if (['POST','GET','JSON'].includes(from)) {
                for (const label of variants) format.append(new Option(label, label));
                if ((field.items || field.fields.length) && !field.preHandler) format.value = 'JSON';
                group.append(format);
            }
            for (const node of [input, format]) node.oninput = () => check.checked = true;
            group.prepend(check, input);
            inputs.set(id, {from, keys, check, input, format});
        }
        if (from === 'HEADER') return;
        for (const child of field.fields) add(child, from, [...keys, child.key]);
    }
    for (const field of api.request.fields) {
        for (const from of field.sources) add(field, from, [field.key]);
    }
    raw.onchange = () => {
        body.hidden = raw.checked;
        source.hidden = !raw.checked;
    };
    raw.onchange();
    const submit = el('button', '发送请求', 'primary');
    const result = el('pre');
    result.hidden = true;
    panel.append(submit, result);
    main.append(panel);
    submit.onclick = async () => {
        submit.disabled = true;
        result.hidden = false;
        result.textContent = '请求中…';
        try {
            const request = prepareRequest(api.method, mode, host, path.value, inputs.values(), raw.checked, source.value, media.value);
            const response = await fetch(request.url, request.init);
            const text = await response.text();
            result.textContent = 'HTTP ' + response.status + ' ' + response.statusText + '\n' +
                Array.from(response.headers, pair => pair.join(': ')).join('\n') + '\n\n' + text;
        } catch (error) {
            result.textContent = error.message;
        } finally {
            submit.disabled = false;
        }
    };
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
function prepareRequest(method, mode, host, path, inputs, raw, source, media) {
    const headers = new Headers();
    const query = new URLSearchParams();
    const route = new Map();
    const form = mode === 'multipart' ? new FormData() : new URLSearchParams();
    const textKeys = {GET: new Set(), POST: new Set()};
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
            value = JSON.parse(value, (_, item) => {
                if (typeof item === 'number' && Math.abs(item) > Number.MAX_SAFE_INTEGER) {
                    throw new Error(key + ' 超出安全整数范围，请使用文本或原文模式提交');
                }
                return item;
            });
        }
        if (from === 'HEADER') headers.set(key, value);
        if (from === 'ROUTE') route.set(key, value);
        if (Object.hasOwn(data, from)) setField(data[from], keys, value);
        if (from === 'POST' || from === 'GET') {
            const name = key + keys.slice(1).map(k => '[' + k + ']').join('');
            append(from === 'POST' ? form : query, textKeys[from], name, value);
        }
    }
    path = path.replace(/\{([^{}]+)\}/g, (_, key) => {
        if (!route.has(key) || route.get(key) === '') throw new Error('请填写路径参数 ' + key);
        return encodeURIComponent(route.get(key));
    });
    const url = host + '/' + path.replace(/^\/+/, '') + (query.size ? (path.includes('?') ? '&' : '?') + query : '');
    const init = {method, headers, credentials: 'include'};
    if (mode === 'multipart') headers.delete('Content-Type');
    else if (mode !== 'none') {
        headers.set('Content-Type', {'json':'application/json', 'json-raw':'application/json', form:'application/x-www-form-urlencoded',
            xml:'application/xml', raw:media}[mode]);
    }
    if (raw) init.body = source;
    else if (mode === 'json') init.body = JSON.stringify(data.JSON);
    else if (mode === 'form' || mode === 'multipart') init.body = form;
    return {url, init};
}
page();
