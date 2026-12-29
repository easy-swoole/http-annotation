'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');

const asset = file => readFileSync(__dirname + '/../../src/Document/assets/' + file, 'utf8');
const page = {URL, Headers, URLSearchParams, FormData, File};
runInNewContext(asset('try-request.js'), page);
runInNewContext(asset('try-response.js'), page);

test('format JSON without changing numbers, repeated keys or string contents', () => {
    const raw = String.raw`{"id":9007199254740993,"amount":100.00,"id":[-0,1e+28,{},[ ]],"s":"  : [],\"{}  "}`;
    assert.equal(page.formatJson(raw), [
        '{', '  "id": 9007199254740993,', '  "amount": 100.00,', '  "id": [',
        '    -0,', '    1e+28,', '    {},', '    []', '  ],', String.raw`  "s": "  : [],\"{}  "`, '}',
    ].join('\n'));
    for (const text of ['', 'ok', ' {"id":', '<html>123</html>']) assert.equal(page.formatJson(text), null);
});

test('distinguish file responses from text, including UTF-8 filenames', () => {
    for (const type of ['text/plain', 'application/problem+json', 'application/xml']) {
        assert.equal(page.isDownload(new Headers({'Content-Type': type})), false);
        assert.equal(page.isDownload(new Headers({
            'Content-Type': type, 'Content-Disposition': 'inline; filename="message.json"',
        })), false);
    }
    for (const type of ['application/pdf', 'application/octet-stream', 'image/png']) {
        assert.equal(page.isDownload(new Headers({'Content-Type': type})), true);
    }
    const disposition = "attachment; filename=orders.csv; filename*=UTF-8''%E8%AE%A2%E5%8D%95.csv";
    assert.equal(page.isDownload(new Headers({'Content-Type': 'text/csv', 'Content-Disposition': disposition})), true);
    const url = new URL('https://example.test/report.pdf');
    assert.equal(page.downloadName(disposition, url), '订单.csv');
    assert.equal(page.downloadName('attachment; filename="team;a.csv"', url), 'team;a.csv');
    assert.equal(page.downloadName('', url), 'report.pdf');
});

test('combine extra headers with declared inputs and keep generated content types', () => {
    const headers = new Headers({'X-Tenant': '42'});
    page.addHeaders(headers, 'Authorization: Bearer test:123\r\n\nX-Trace: abc', 'json');
    assert.equal(headers.get('Authorization'), 'Bearer test:123');
    assert.equal(headers.get('X-Trace'), 'abc');
    assert.throws(() => page.addHeaders(headers, 'x-tenant: other'), /重复/);
    assert.throws(() => page.addHeaders(headers, 'Cookie: x=1'), /浏览器/);
    assert.throws(() => page.addHeaders(headers, 'Content-Type: text/plain', 'multipart'), /boundary/);
    assert.throws(() => page.addHeaders(headers, 'invalid header'), /第 1 行/);
});

function field(from, keys, value) {
    return {from, keys, check: {checked: true}, input: {value: JSON.stringify(value)}, format: {value: 'JSON'}};
}
function request(mode, inputs, raw = false, source = '') {
    return page.prepareRequest('POST', mode, '/save', inputs, raw, source, '');
}

test('keep the edited address, replace route values and append query fields before the fragment', () => {
    const route = {from: 'ROUTE', keys: ['id'], check: {checked: true}, input: {value: 'a/b'}, format: {value: ''}};
    const url = 'https://example.test/api/{id}.html?mode=short#client';
    const result = page.prepareRequest('GET', 'none', url, [route, field('GET', ['id'], 0)], false);
    assert.equal(result.url, 'https://example.test/api/a%2Fb.html?mode=short&id=0');
    assert.equal(result.init.method, 'GET');
    assert.equal(result.init.credentials, 'include');
});

test('consume selected ROUTE keys only in the path and keep a manually entered URL', () => {
    const route = field('ROUTE', ['id'], 0);
    route.format.value = '';
    const send = (url, inputs = [route]) => page.prepareRequest('GET', 'none', url, inputs, false).url;
    assert.equal(send('/orders/{id}/{id}.html?q={id}#fragment'), '/orders/0/0.html?q={id}');
    assert.equal(send('/orders/42', []), '/orders/42');
    for (const url of ['/orders/42', '/orders/42?ref={id}', '/orders/42#{id}']) {
        assert.throws(() => send(url), /ROUTE.*id.*占位符/);
    }
    assert.throws(() => send('/orders/{id}', []), /路径参数 id/);
    route.input.value = '';
    assert.throws(() => send('/orders/{id}'), /路径参数 id/);
});

test('check GET fields against decoded query keys without rewriting the original URL', () => {
    const send = (url, input) => page.prepareRequest('POST', 'form', url, [input], false);
    assert.throws(() => send('/save?%69d=42', field('GET', ['id'], 33)), /id.*重复/);
    assert.throws(() => send('/save?user%5Bname%5D=A', field('GET', ['user', 'name'], 'B')), /user\[name\].*重复/);
    const url = '/save?tag=a&tag=b&signed=A%20B%2fc';
    assert.equal(send(url + '#?page=1', field('GET', ['page'], 2)).url, url + '&page=2');
    assert.equal(send(url, field('POST', ['tag'], 1)).init.body.get('tag'), '1');
});

test('reject unsafe integers in JSON fields without rewriting text or raw input', () => {
    const id = field('JSON', ['id'], Number.MAX_SAFE_INTEGER);
    assert.equal(request('json', [id]).init.body, '{"id":9007199254740991}');
    id.input.value = '9007199254740993';
    assert.throws(() => request('json', [id]), /id.*安全整数/);
    const raw = '{"id":9007199254740993}';
    assert.equal(request('json', [id], true, raw).init.body, raw);
    id.format.value = '文本';
    assert.equal(request('json', [id]).init.body, '{"id":"9007199254740993"}');
    for (const [mode, from] of [['none', 'GET'], ['form', 'POST'], ['multipart', 'POST'], ['json', 'JSON']]) {
        const data = field(from, ['orders'], []);
        data.input.value = '[{"id":-9007199254740993}]';
        assert.throws(() => request(mode, [data]), /orders.*安全整数/);
    }
});

test('report the source and full external path for invalid or unsafe JSON', () => {
    const data = field('POST', ['settings', 'order.id'], null);
    for (const value of ['{', '9007199254740993']) {
        data.input.value = value;
        assert.throws(() => request('form', [data]), /POST · settings\["order\.id"\] 的 JSON 解析失败/);
    }
    data.format.value = 'null';
    data.from = 'JSON';
    assert.equal(request('json', [data]).init.body, '{"settings":{"order.id":null}}');
});

test('render XML keys per source and use the original PHP text for large numbers', () => {
    const labels = [];
    const node = {textContent: '{"doc":{"groups":[]}}', value: '', append() {}, replaceChildren() {}, querySelector() {}};
    const view = {
        document: {
            getElementById: () => node, querySelector: () => node,
            createElement: () => ({append() {}, set textContent(value) { labels.push(value); }}),
        },
        window: {}, location: {hash: ''},
    };
    runInNewContext(asset('try-request.js'), view);
    runInNewContext(asset('doc.js'), view);
    const id = {key: 'id', method: 'detail', sources: ['XML', 'GET'], examples: [], fields: []};
    const attribute = {...id, xml: {kind: 'attribute'}};
    const number = JSON.parse('{"value":9007199254740993,"text":"9007199254740993"}');
    view.fields(node, [
        {...attribute, enum: [{name: 'Sample', ...number}], hasDefault: true,
            default: number.value, defaultText: number.text},
        {...attribute, sources: ['XML']},
        {...id, key: 'amount', xml: {kind: 'text'}, sources: ['GET', 'XML']},
        {...id, key: 'order.id'},
    ], 'orders[]');
    assert.ok(labels.includes('XML.orders[].@id / GET.orders[].id'));
    assert.ok(labels.includes('随父级'));
    view.fields(node, [attribute]);
    assert.ok(labels.includes('XML.@id → GET.id'));
    assert.ok(labels.includes('orders[].@id'));
    assert.ok(labels.includes('GET.orders[].amount / XML.orders[].#text'));
    assert.ok(labels.includes('orders[]["order.id"]'));
    assert.ok(labels.includes('默认 9007199254740993'));
    assert.ok(labels.includes('Sample = 9007199254740993'));
});

test('reject values that would disappear or leave holes in a form', () => {
    for (const [mode, from] of [['none', 'GET'], ['form', 'POST'], ['multipart', 'POST']]) {
        for (const value of [null, [], {}, [null], [1, null, 2], {child: []}, {child: {}}]) {
            assert.throws(() => request(mode, [field(from, ['ids'], value)]), /ids/);
        }
    }
});

test('reject overlapping object and child inputs in either order', () => {
    for (const [mode, from] of [['none', 'GET'], ['form', 'POST'], ['multipart', 'POST'], ['json', 'JSON']]) {
        const parent = field(from, ['settings'], {name: 'A'});
        const child = field(from, ['settings', 'active'], false);
        assert.throws(() => request(mode, [parent, child]), /子字段/);
        assert.throws(() => request(mode, [child, parent]), /子字段/);
    }
});

test('keep siblings, distinct sources, zero, empty string and false', () => {
    const inputs = [
        field('GET', ['settings'], 0),
        field('POST', ['settings', 'name'], ''),
        field('POST', ['settings', 'active'], false),
        field('POST', ['ids'], [0, 1]),
    ];
    for (const mode of ['form', 'multipart']) {
        const {url, init} = request(mode, inputs);
        assert.equal(url, '/save?settings=0');
        const body = mode === 'form' ? new URLSearchParams(init.body) : init.body;
        assert.deepEqual([...body], [['settings[name]', ''], ['settings[active]', 'false'], ['ids[0]', '0'], ['ids[1]', '1']]);
    }
});

test('reject duplicate text keys after encoding, including nested values', () => {
    for (const [mode, from] of [['none', 'GET'], ['form', 'POST'], ['multipart', 'POST']]) {
        assert.throws(() => request(mode, [
            field(from, ['settings[name]'], 'a'), field(from, ['settings', 'name'], 'b'),
        ]), /重复提交/);
        assert.throws(() => request(mode, [
            field(from, ['meta'], {'a][b': 1, a: {b: 2}}),
        ]), /重复提交/);
    }
});

test('keep query, multipart text and file names separate for each request', () => {
    const upload = {from: 'FILE', keys: ['cover'], check: {checked: true}, input: {files: [new File(['x'], 'x.txt')]}};
    const inputs = [upload, field('POST', ['cover'], 'title'), field('GET', ['cover'], 'key')];
    const {init, url} = request('multipart', inputs);
    assert.equal(url, '/save?cover=key');
    assert.equal(init.body.getAll('cover')[0].name, 'x.txt');
    assert.equal(init.body.getAll('cover')[1], 'title');
    assert.doesNotThrow(() => request('multipart', inputs));
    assert.throws(() => request('multipart', [
        {...upload, keys: ['cover[name]']},
        field('POST', ['cover[name]'], 'a'), field('POST', ['cover', 'name'], 'b'),
    ]), /重复提交/);
});

test('keep validated JSON fragments and escape text and external keys independently', () => {
    const amount = field('JSON', ['order', 'amount'], 0);
    amount.input.value = '0.0';
    const lines = field('JSON', ['order', 'lines'], []);
    lines.input.value = '[{"qty":1e0, "price":1.20,"values":[-0,1.00,"0.0"]}]';
    const text = field('JSON', ['a"b'], '');
    text.format.value = '文本';
    text.input.value = '0.0\n"test"';
    const body = request('json', [amount, lines, text]).init.body;
    assert.equal(body, '{"order":{"amount":0.0,"lines":' + lines.input.value + '},"a\\"b":"0.0\\n\\"test\\""}');
    assert.equal(request('json', []).init.body, '{}');
});

test('only insert a single valid JSON value and skip field checks in raw mode', () => {
    const amount = field('JSON', ['order', 'amount'], 0);
    amount.input.value = '0,"extra":1';
    assert.throws(() => request('json', [amount]), /JSON · order\.amount.*解析失败/);
    const raw = ' { "amount": 1.00 }\n';
    assert.equal(request('json', [amount], true, raw).init.body, raw);
});

test('preserve JSON shapes and raw body bytes', () => {
    const json = request('json', [
        field('JSON', ['a.b'], null), field('JSON', ['a', 'b'], []), field('JSON', ['settings'], {}),
    ]);
    assert.deepEqual(JSON.parse(json.init.body), {'a.b': null, a: {b: []}, settings: {}});
    const raw = 'tag=a&tag=b&amount=0.00';
    assert.equal(request('form', [field('POST', ['ids'], [])], true, raw).init.body, raw);
    assert.throws(() => request('form', [field('GET', ['ids'], [])], true, raw), /ids/);
});

test('only accept absolute HTTP(S) targets including explicit ports', () => {
    for (const url of ['127.0.0.1:8000/path', 'example.test/api', '/path', '//example.test', 'file:///tmp', 'http://']) {
        assert.equal(page.httpUrl(url), null);
    }
    assert.equal(page.httpUrl('https://example.test:9000/orders/{id}').origin, 'https://example.test:9000');
});

test('declared and extra headers share browser restrictions and never overwrite body headers', () => {
    const header = key => ({from: 'HEADER', keys: [key], check: {checked: true},
        input: {value: 'test'}, format: {value: ''}});
    for (const key of ['cookie', 'Host', 'Origin', 'Content-Length', 'Set-Cookie']) {
        assert.throws(() => request('none', [header(key)]), /浏览器/);
        assert.throws(() => page.addHeaders(new Headers(), key + ': value'), /浏览器/);
    }
    for (const mode of ['json', 'form', 'xml', 'json-raw', 'raw', 'multipart']) {
        const error = mode === 'multipart' ? /boundary/ : /重复/;
        assert.throws(() => request(mode, [header('content-TYPE')]), error);
        assert.throws(() => page.addHeaders(request(mode, []).init.headers, 'content-type: test', mode), error);
    }
    assert.equal(request('none', [header('Content-Type')]).init.headers.get('content-type'), 'test');
});
