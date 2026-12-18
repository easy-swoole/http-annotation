const assert = require('node:assert/strict');
const vm = require('node:vm');
const template = require('./load-template.cjs')();
const source = template.slice(template.indexOf('    function formatJsonPreservingNumbers('), template.indexOf("    async function runTryRequest("));
const context = vm.createContext({Headers, URL, URLSearchParams, FormData, File, AbortController,
    setTimeout, clearTimeout, location: {href: 'http://localhost/docs/'}, tryController: null});
vm.runInContext(source, context);
const build = (method, fields, url = 'http://localhost/users') => context.buildTryRequest(url, method, fields);
const field = (name, source, value, type = 'STRING') => ({name, source, value, type});
(async () => {
    const query = build('GET', [field('q', 'GET', 'a & b'), field('X-Token', 'HEADER', 'token')]);
    assert.equal(query.url, 'http://localhost/users?q=a+%26+b');
    assert.equal(query.options.headers.get('X-Token'), 'token');
    assert.equal(query.options.body, undefined);
    const getArrayJson = build('GET', [field('ids', 'GET', '[1, 2]', 'array')]);
    assert.deepEqual(new URL(getArrayJson.url).searchParams.getAll('ids[]'), ['1', '2']);
    const getArrayCsv = build('GET', [field('tags', 'GET', 'a, b, c', 'ARRAY')]);
    assert.deepEqual(new URL(getArrayCsv.url).searchParams.getAll('tags[]'), ['a', 'b', 'c']);
    const postArray = build('POST', [field('ids', 'POST', '[10, 20]', 'array')], 'http://localhost/api');
    assert.deepEqual(postArray.options.body.getAll('ids[]'), ['10', '20']);

    // GET 与 POST 共用的数组编码表驱动回归用例（成功用例断言精确键值对，失败用例断言直接抛错）
    const arraySuccessCases = [
        ['ids', '[9007199254740993]', [['ids[]', '9007199254740993']]],
        ['items', '[{"id":7,"big":9007199254740993}]', [['items[0][id]', '7'], ['items[0][big]', '9007199254740993']]],
        ['matrix', '[[1,2],[3]]', [['matrix[0][]', '1'], ['matrix[0][]', '2'], ['matrix[1][]', '3']]],
    ];
    for (const [name, raw, expectedPairs] of arraySuccessCases) {
        const getReq = build('GET', [field(name, 'GET', raw, 'array')]);
        assert.deepEqual(Array.from(new URL(getReq.url).searchParams.entries()), expectedPairs);
        const postReq = build('POST', [field(name, 'POST', raw, 'array')], 'http://localhost/api');
        assert.deepEqual(Array.from(postReq.options.body.entries()), expectedPairs);
    }
    const arrayFailureCases = [
        ['items', '[]', /空数组/],
        ['items', '[{},{"id":7}]', /空对象/],
        ['items', '[[],[1]]', /空数组/],
        ['items', '[{"a]b":7}]', /安全编码的属性名/],
        ['items', '[{"a\\u0000b":7}]', /安全编码的属性名/],
        ['items', '[1,]', /JSON 数组格式错误/],
    ];
    for (const [name, raw, pattern] of arrayFailureCases) {
        assert.throws(() => build('GET', [field(name, 'GET', raw, 'array')]), pattern);
        assert.throws(() => build('POST', [field(name, 'POST', raw, 'array')], 'http://localhost/api'), pattern);
    }
    for (const method of ['GET', 'POST']) {
        for (const type of ['object', 'OBJECT']) {
            const objectRequest = raw => build(method, [field('user', method, raw, type)]);
            const request = objectRequest('{"id":9007199254740993,"address":{"city":"杭州"},"tags":[1,2]}');
            const pairs = method === 'GET' ? new URL(request.url).searchParams : request.options.body;
            assert.deepEqual([...pairs], [
                ['user[id]', '9007199254740993'], ['user[address][city]', '杭州'],
                ['user[tags][]', '1'], ['user[tags][]', '2'],
            ]);
            assert.throws(() => objectRequest('{broken'), /JSON 对象格式错误/);
            for (const raw of ['[]', 'null', '1']) {
                assert.throws(() => objectRequest(raw), /必须是有效的 JSON 对象/);
            }
            assert.throws(() => objectRequest('{}'), /空对象/);
        }
    }
    const headerRequest = build('GET', [field('testHeader', 'HEADER', 'test-value')], 'http://localhost/api/common/message/unRead');
    assert.equal(headerRequest.options.headers.get('testHeader'), 'test-value');
    assert.equal(new URL(headerRequest.url).search, '');
    assert.equal(headerRequest.options.body, undefined);
    const form = build('POST', [field('page', 'POST', '0')], 'http://localhost/api');
    assert.equal(form.options.body.toString(), 'page=0');
    const multipart = context.buildTryRequest('http://localhost/api', 'POST',
        [field('page', 'POST', '0'), field('Content-Type', 'HEADER', 'text/plain')], null, 'FORM_DATA');
    assert.ok(multipart.options.body instanceof FormData);
    assert.equal(multipart.options.body.get('page'), '0');
    assert.equal(multipart.options.headers.has('Content-Type'), false);
    const encoded = context.buildTryRequest('http://localhost/api', 'POST',
        [field('page', 'POST', '0')], null, 'FORM_URLENCODED');
    assert.ok(encoded.options.body instanceof URLSearchParams);
    assert.equal(encoded.options.body.toString(), 'page=0');
    assert.equal(encoded.options.headers.get('Content-Type'), 'application/x-www-form-urlencoded;charset=UTF-8');
    for (const [contentType, bodyClass] of [['FORM_DATA', FormData], ['FORM_URLENCODED', URLSearchParams]]) {
        const empty = context.buildTryRequest('http://localhost/api', 'POST', [], null, contentType);
        assert.ok(empty.options.body instanceof bodyClass);
        assert.equal(Array.from(empty.options.body).length, 0);
    }
    const json = build('POST', [field('count', 'JSON', '2', 'INT'), field('enabled', 'JSON', '0', 'BOOLEAN')], 'http://localhost/api');
    assert.equal(json.options.body, '{"count":2,"enabled":false}');
    const xml = build('POST', [field('name', 'XML', '<hi>')], 'http://localhost/api');
    assert.equal(xml.options.body, '<request><name>&lt;hi&gt;</name></request>');
    assert.throws(() => build('POST', [field('a', 'JSON', 'a'), field('b', 'POST', 'b')]), /不能混合/);
    assert.throws(() => build('GET', [field('a', 'JSON', 'a')]), /不能发送请求体/);
    const rawJson = '{ "msgId": "123" }';
    const directJson = context.buildTryRequest('http://localhost/api', 'POST', [field('testHeader', 'HEADER', 'token')], {type: 'JSON', value: rawJson});
    assert.equal(directJson.options.body, rawJson);
    assert.equal(directJson.options.headers.get('Content-Type'), 'application/json');
    assert.equal(directJson.options.headers.get('testHeader'), 'token');
    const rawText = context.buildTryRequest('http://localhost/api', 'POST', [], {type: 'RAW', value: 'raw content'});
    assert.equal(rawText.options.body, 'raw content');
    assert.equal(rawText.options.headers.get('Content-Type'), 'text/plain');
    assert.throws(() => context.buildTryRequest('http://localhost/api', 'POST', [], {type: 'JSON', value: '{'}), /JSON 格式错误/);
    assert.throws(() => context.buildTryRequest('http://localhost/api', 'GET', [], {type: 'JSON', value: '{}'}), /无法发送请求体/);
    const file = new File(['test'], 'test.txt');
    const upload = build('POST', [field('file', 'FILE', file), field('name', 'POST', 'test')], 'http://localhost/api');
    assert.equal(upload.options.body.get('file').name, 'test.txt');
    assert.equal(upload.options.headers.has('Content-Type'), false);
    const declaredUpload = context.buildTryRequest('http://localhost/api', 'POST',
        [field('file', 'FILE', file), field('name', 'POST', 'test')], null, 'FORM_DATA');
    assert.equal(declaredUpload.options.body.get('file').name, 'test.txt');
    assert.equal(declaredUpload.options.body.get('name'), 'test');
    assert.equal(declaredUpload.options.headers.has('Content-Type'), false);
    assert.throws(() => context.buildTryRequest('http://localhost/api', 'POST',
        [field('file', 'FILE', file)], null, 'FORM_URLENCODED'), /不支持文件上传/);
    for (const code of [200, 400, 404, 500]) {
        let status;
        context.fetch = async () => new Response('{"id":9007199254740993,"message":"response"}', {status: code});
        const result = await context.executeTryRequest(form, 1000, response => status = response.status);
        assert.equal(status, code);
        assert.equal(result.body, '{\n  "id": 9007199254740993,\n  "message": "response"\n}');
        assert.equal(result.error, null);
    }
    context.fetch = async () => new Response(null, {status: 204});
    assert.equal((await context.executeTryRequest(form, 1000, () => {})).body, '（空响应）');
    context.fetch = async () => { throw new TypeError('Failed to fetch'); };
    assert.match((await context.executeTryRequest(form, 1000, () => {})).error, /网络异常/);
    context.fetch = (_, options) => new Promise((resolve, reject) => {
        options.signal.addEventListener('abort', () => reject(new Error('aborted')));
    });
    assert.match((await context.executeTryRequest(form, 10, () => {})).error, /请求超时/);
    let received;
    context.fetch = async () => ({status: 502, text: async () => { throw new Error('stream failed'); }});
    const partial = await context.executeTryRequest(form, 1000, response => received = response.status);
    assert.equal(received, 502);
    assert.match(partial.error, /stream failed/);
    console.log('请求构建、文件上传、HTTP 状态、空响应、网络异常和超时测试通过');
})().catch(error => { console.error(error); process.exitCode = 1; });
