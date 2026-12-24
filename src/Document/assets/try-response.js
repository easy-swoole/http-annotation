'use strict';

// Indent the original tokens. Re-encoding a parsed number can change its value.
function formatJson(text) {
    if (!/^\s*[\[{]/.test(text)) return null;
    try {
        JSON.parse(text);
    } catch {
        return null;
    }
    let depth = 0;
    return text.replace(/"(?:\\.|[^"\\])*"|\s+|\{\s*\}|\[\s*\]|[{}[\],:]/g, token => {
        if (token.startsWith('"')) return token;
        if (token === ':') return ': ';
        if (!token.trim()) return '';
        if (token.length > 1) return token[0] + token.at(-1);
        if (token === '}' || token === ']') return '\n' + '  '.repeat(--depth) + token;
        if (token !== ',') depth++;
        return token + '\n' + '  '.repeat(depth);
    });
}

function isDownload(headers) {
    const disposition = headers.get('Content-Disposition') || '';
    if (/^attachment\b/i.test(disposition)) return true;
    const type = (headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
    return !!type && !type.startsWith('text/') && !/(?:\/|\+)(json|xml|javascript|x-www-form-urlencoded)$/.test(type);
}

function downloadName(disposition, url) {
    const encoded = /;\s*filename\*\s*=\s*UTF-8'[^']*'([^;]+)/i.exec(disposition);
    const plain = /;\s*filename\s*=\s*(?:"([^"]*)"|([^;]+))/i.exec(disposition);
    let name = plain?.[1] || plain?.[2] || url.pathname.split('/').pop();
    if (encoded) {
        try { name = decodeURIComponent(encoded[1]); } catch { /* Use the plain filename. */ }
    }
    return name?.trim().replace(/[\\/:*?"<>|\x00-\x1f]/g, '_') || 'download';
}

function clearResult(result) {
    const link = result.querySelector('a[download]');
    if (link) URL.revokeObjectURL(link.href);
    result.replaceChildren();
    result.hidden = true;
}

function responseHeaders(response, url) {
    const headers = el('details');
    headers.open = response.redirected;
    const lines = Array.from(response.headers, ([key, value]) => key + ': ' + value);
    headers.append(el('summary', '响应头'), el('pre', lines.join('\n') || '无可读取的响应头'),
        muted('浏览器不向页面提供 Set-Cookie。可在开发者工具的「网络」面板查看原始响应头。'));
    if (url.origin === location.origin && location.protocol !== 'file:') {
        const cookies = el('details');
        cookies.append(el('summary', '当前页面可读的 Cookie'),
            muted('仅显示当前页面可读取的值，不含 HttpOnly，也不能据此判断本次响应设置了哪些 Cookie。'));
        const values = el('pre');
        cookies.append(values);
        cookies.ontoggle = () => {
            values.textContent = cookies.open ? document.cookie.split(/;\s*/).join('\n') || '无可读取的 Cookie' : '';
        };
        headers.append(cookies);
    }
    return headers;
}

function textResult(result, text) {
    const formatted = formatJson(text);
    const payload = el('pre', formatted ?? (text || '（空响应）'), 'payload');
    if (formatted !== null && formatted !== text) {
        const toggle = el('button', '查看原文');
        toggle.onclick = () => {
            const showRaw = payload.textContent === formatted;
            payload.textContent = showRaw ? text : formatted;
            toggle.textContent = showRaw ? '格式化 JSON' : '查看原文';
        };
        result.append(toggle);
    }
    if (text) result.append(copyButton(payload));
    result.append(payload);
}

function downloadLink(result, body, name) {
    const link = el('a', '下载 ' + name);
    link.download = name;
    link.href = URL.createObjectURL(body.slice(0, body.size, 'application/octet-stream'));
    result.append(link, ' · ' + body.size.toLocaleString() + ' 字节');
}

async function largeText(result, body, signal) {
    // A preview may end in the middle of a UTF-8 character.
    const bytes = await body.slice(0, 16 * 1024).arrayBuffer();
    signal.throwIfAborted();
    const preview = new TextDecoder().decode(bytes, {stream: true});
    const payload = el('pre', preview, 'payload');
    const expand = el('button', '查看完整原文');
    expand.onclick = async () => {
        expand.disabled = true;
        payload.textContent = await body.text();
        summary.remove();
        expand.remove();
    };
    const summary = muted('正文超过 256 KiB，默认仅预览前 16 KiB。');
    result.append(summary, expand);
    downloadLink(result, body, 'response.txt');
    result.append(payload);
}

async function showResult(result, response, requestUrl, start, signal) {
    const elapsed = () => Math.round(performance.now() - start) + ' ms';
    if (response.type === 'opaqueredirect') {
        result.replaceChildren(el('span', '重定向 · 未跟随', 'status redirect'), elapsed(),
            muted('浏览器不提供本次跳转的状态码和响应头，请在开发者工具的「网络」面板查看。'));
        return;
    }
    const url = response.url ? new URL(response.url) : requestUrl;
    const time = el('span', '收到响应头 ' + elapsed());
    result.replaceChildren(httpStatus(response.status), time);
    if (response.redirected) {
        result.append(muted('已跟随重定向，以下为最终响应。中间状态和响应头请在开发者工具的「网络」面板查看。'),
            el('code', url.href));
    }
    const pending = el('div', '正在接收正文…', 'receiving');
    result.append(responseHeaders(response, url), pending);
    result.scrollIntoView({block: 'start'});
    const body = await response.blob();
    signal.throwIfAborted();
    time.textContent = elapsed();
    if (response.body !== null && isDownload(response.headers)) {
        downloadLink(result, body, downloadName(response.headers.get('Content-Disposition') || '', url));
    } else if (body.size > 256 * 1024) {
        await largeText(result, body, signal);
    } else {
        const text = await body.text();
        signal.throwIfAborted();
        textResult(result, text);
    }
    pending.remove();
}
