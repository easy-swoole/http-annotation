'use strict';

const joinPath = (base, key) => !key || /[.\[\]]/.test(key)
    ? base + '[' + JSON.stringify(key) + ']' : base ? base + '.' + key : key;

function httpUrl(value) {
    if (!/^https?:\/\//i.test(value)) return null;
    try { return new URL(value); } catch { return null; }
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

// Leaves are complete JSON values. Only encode the parent objects created by setField().
function encodeJsonFields(node) {
    if (typeof node === 'string') return node;
    const entries = Object.entries(node).map(([key, value]) => JSON.stringify(key) + ':' + encodeJsonFields(value));
    return '{' + entries.join(',') + '}';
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
        let value = format.value === 'null' ? null : input.value;
        if (format.value === 'JSON') {
            try {
                const parsed = JSON.parse(value, (_, item) => {
                    if (typeof item === 'number' && Math.abs(item) > Number.MAX_SAFE_INTEGER) {
                        throw new Error('超出安全整数范围，请使用文本或原文模式提交');
                    }
                    return item;
                });
                // Expand query and form values, but keep the validated JSON body fragment verbatim.
                if (from !== 'JSON') value = parsed;
            } catch (error) {
                throw new Error(from + ' · ' + keys.reduce(joinPath, '') + ' 的 JSON 解析失败，' + error.message);
            }
        } else if (from === 'JSON') {
            value = JSON.stringify(value);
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
    else if (mode === 'json') init.body = encodeJsonFields(data.JSON);
    else if (mode === 'form' || mode === 'multipart') init.body = form;
    return {url, init};
}
