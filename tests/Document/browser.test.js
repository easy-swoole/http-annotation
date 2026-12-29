'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync, spawn} = require('node:child_process');
const {once} = require('node:events');
const {mkdtempSync, rmSync, writeFileSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join} = require('node:path');
const {pathToFileURL} = require('node:url');

// Run inside the generated document without a server or browser driver.
async function checkPage() {
    const find = selector => document.querySelector(selector);
    const all = selector => Array.from(document.querySelectorAll(selector));
    const checks = {};
    function visit(hash) {
        history.replaceState(null, '', hash);
        window.dispatchEvent(new HashChangeEvent('hashchange'));
    }
    function open(action) {
        const link = all('nav a').find(a => a.lastChild.textContent === action);
        visit(link.hash);
        return link;
    }
    checks.home = find('nav a.active').hash === '#project' && find('main strong').textContent === '商户服务'
        && !find('.try-open') && !find('.fields');
    const [groupLink, actionLink] = all('main a').map(link => link.hash);
    checks.links = decodeURIComponent(groupLink) === '#group/后台.账户'
        && decodeURIComponent(actionLink) === '#api/后台.账户/update';
    const admin = all('nav details').find(folder => folder.firstChild.textContent === '后台');
    checks.parentFirst = decodeURIComponent(admin.children[1].hash) === '#group/后台'
        && decodeURIComponent(admin.children[2].hash) === '#api/后台/overview' && admin.lastElementChild.matches('details')
        && all('nav details').find(folder => folder.firstChild.textContent === '业务').children[1].matches('details');
    visit(groupLink);
    checks.group = find('nav a.active').hash === groupLink && find('main strong').textContent === '账户管理'
        && !find('main').textContent.includes('后台公共说明') && !find('.try-open');
    visit('#0');
    checks.unknown = find('h1').textContent === '页面不存在' && !find('nav a.active') && !find('.try-open');
    visit(actionLink);
    checks.detail = find('nav a.active').hash === actionLink && find('main a').hash === groupLink;
    visit('#project');
    const orders = all('nav details').find(group => group.firstChild.textContent === '订单');
    orders.open = false;
    const update = open('update');
    checks.navigation = orders.isConnected && !orders.open && update.matches('.active') && update.offsetHeight < 50;
    checks.path = update.title.includes('/reconciliation/') && find('h1').textContent.includes('/reconciliation/');
    const search = find('#search');
    search.value = 'reconciliation';
    search.dispatchEvent(new Event('input'));
    checks.search = update.hash === location.hash && all('nav a').length === 1 && find('nav .active').lastChild.textContent === 'update';
    const detail = find('.endpoint');
    search.value = '项目说明';
    search.dispatchEvent(new Event('input'));
    checks.filter = all('nav a').length === 1 && find('nav a').hash === '#project' && detail.isConnected;
    for (const [term, hash] of [['接入指南', '#project'], ['登录和更新接口', groupLink]]) {
        search.value = term;
        search.dispatchEvent(new Event('input'));
        checks[term] = all('nav a').length === 1 && find('nav a').hash === hash && detail.isConnected;
    }
    search.value = '';
    search.dispatchEvent(new Event('input'));
    checks.restored = !all('nav details').find(group => group.firstChild.textContent === '订单').open;
    checks.markdown = all('main strong').map(n => n.textContent).join() === '修改名称';
    const params = all('.example pre');
    checks.examples = params.length === 2 && params.every(p => p.textContent.includes('9007199254740993'));
    checks.requestOnly = find('.example summary .status').textContent === '仅请求';
    const sample = find('.request .sample');
    const code = sample.querySelector('code');
    checks.truncated = code.scrollWidth > code.clientWidth && getComputedStyle(code).textOverflow === 'ellipsis';
    sample.click();
    checks.fullText = find('dialog[open] pre').textContent === code.textContent
        && sample.title === code.textContent && sample.title.includes('第一营业部');
    let copied;
    Object.defineProperty(navigator, 'clipboard', {value: {writeText: async text => { copied = text; }}});
    await find('dialog[open] .copy').onclick();
    checks.copySample = copied === code.textContent;
    find('dialog[open] header button').click();
    checks.close = !find('dialog[open]');
    const trigger = find('.endpoint .try-open');
    let sent;
    window.fetch = async (url, init) => {
        sent = {url, init};
        return new Response('{"id":9007199254740993}', {status: 422, headers: {'X-Test': 'visible'}});
    };
    checks.trigger = trigger.textContent === '立即尝试' && !find('.debug');
    trigger.focus();
    trigger.click();
    const dialog = find('.debug');
    checks.tryDialog = dialog.open && find('.try-address .verb').textContent === 'POST'
        && find('.try-address input').value.includes('/reconciliation/') && !find('.debug .primary').disabled && !sent;
    const headerSection = find('[data-source="HEADER"]');
    checks.headerFirst = headerSection.innerText.includes('取首值') && !headerSection.innerText.includes('curl');
    const format = find('select[aria-label="JSON · name 格式"]');
    const input = find('textarea[aria-label="JSON · name"]');
    checks.format = format.offsetWidth >= 90 && document.documentElement.scrollWidth <= innerWidth;
    format.value = 'null';
    format.dispatchEvent(new Event('change'));
    checks.null = input.disabled && find('input[aria-label="发送 JSON · name"]').checked;
    await find('.debug .primary').onclick();
    checks.fileAddress = !sent && find('.try-result').textContent.includes('HTTP 或 HTTPS');
    const project = find('.try-project input');
    project.value = 'https://example.test/api/';
    project.dispatchEvent(new Event('input'));
    checks.project = find('.try-address input').value.startsWith('https://example.test/api/reconciliation/');
    find('.try-address input').value = 'https://example.test/accounts';
    const extra = find('.try-headers textarea');
    extra.value = 'X-Trace: test';
    extra.dispatchEvent(new Event('input'));
    checks.headerCount = find('.try-headers summary').textContent.includes('1 项');
    find('input[aria-label="HEADER · X-Tenant"]').value = '123';
    find('input[aria-label="HEADER · X-Tenant"]').dispatchEvent(new Event('input'));
    await find('.debug .primary').onclick();
    checks.send = sent.url.href === 'https://example.test/accounts' && sent.init.method === 'POST'
        && sent.init.body === '{"name":null}' && sent.init.headers.get('X-Tenant') === '123'
        && sent.init.headers.get('X-Trace') === 'test' && sent.init.redirect === 'manual';
    checks.result = find('.try-result .failure').textContent.includes('422')
        && find('.try-result details').textContent.includes('x-test: visible')
        && find('.payload').textContent === '{\n  "id": 9007199254740993\n}';
    find('.try-result button').click();
    await find('.try-result .copy').onclick();
    checks.copyResponse = copied === '{"id":9007199254740993}';
    checks.raw = find('.payload').textContent === '{"id":9007199254740993}';
    format.value = '文本';
    format.dispatchEvent(new Event('change'));
    input.value = '大字段'.repeat(1000);
    input.dispatchEvent(new InputEvent('input', {inputType: 'insertFromPaste', bubbles: true}));
    checks.grows = input.clientHeight > 80 && input.clientHeight < 300;
    input.value = '第一行\n第二行';
    const address = find('.try-address input');
    address.value = 'https://example.test:443/edit';
    address.dispatchEvent(new Event('change'));
    await find('.debug .primary').onclick();
    checks.multiline = input.rows === 1 && JSON.parse(sent.init.body).name === input.value
        && input.value.includes('\n') && sent.init.headers.get('X-Trace') === 'test';
    window.fetch = async () => new Response('<b>plain text</b>');
    await find('.debug .primary').onclick();
    checks.text = !find('.payload b') && find('.payload').textContent === '<b>plain text</b>';
    window.fetch = async () => new Response('data', {headers: {'Content-Disposition': 'attachment; filename="report.csv"'}});
    await find('.debug .primary').onclick();
    const download = find('.try-result a[download]');
    checks.download = !find('.payload') && download.download === 'report.csv' && download.href.startsWith('blob:');
    window.fetch = async () => ({type: 'opaqueredirect'});
    await find('.debug .primary').onclick();
    checks.manual = !download.isConnected && find('.try-result').innerText.includes('未跟随')
        && !find('.try-result').innerText.includes('HTTP 0');
    find('.follow').checked = true;
    window.fetch = async (url, init) => {
        checks.follow = init.redirect === 'follow';
        const response = new Response('done');
        Object.defineProperties(response, {
            redirected: {value: true}, url: {value: 'https://example.test/final'},
        });
        return response;
    };
    await find('.debug .primary').onclick();
    checks.redirect = !download.isConnected && find('.try-result details').open
        && find('.try-result code').textContent === 'https://example.test/final'
        && !find('.try-result details details') && find('.payload').textContent === 'done';
    address.value = 'https://example.test:444/edit';
    address.dispatchEvent(new Event('change'));
    checks.clearedCount = find('[data-source="HEADER"] > summary').textContent.includes('0 / 2');
    checks.origin = !extra.value && !find('.follow').checked && !find('.origin-notice').hidden
        && !find('input[aria-label="发送 HEADER · X-Tenant"]').checked;
    window.fetch = async () => ({
        status: 200, headers: new Headers({'X-Trace': 'slow'}),
        blob: async () => { throw new Error('interrupted'); },
    });
    await find('.debug .primary').onclick();
    const failed = find('.try-result').textContent;
    checks.interrupted = failed.includes('HTTP 200') && failed.includes('slow') && failed.includes('接收正文失败');
    const boundary = '["' + 'a'.repeat(256 * 1024 - 4) + '"]';
    window.fetch = async () => new Response(boundary);
    await find('.debug .primary').onclick();
    checks.boundary = !find('.try-result a[download]') && find('.payload').textContent.startsWith('[\n  "');
    const large = 'a'.repeat(16383) + '长'.repeat(83000);
    window.fetch = async () => new Response(large);
    await find('.debug .primary').onclick();
    const link = find('.try-result a[download]');
    checks.preview = !find('.try-result .copy') && find('.payload').textContent === 'a'.repeat(16383) && link.download === 'response.txt';
    await find('.try-result button').onclick();
    checks.full = find('.payload').textContent === large && !find('.try-result').innerText.includes('仅预览');
    format.value = 'JSON';
    format.dispatchEvent(new Event('change'));
    checks.editable = !input.disabled && input.rows === 3;
    input.value = '"保留输入"';
    extra.value = 'X-Trace: update';
    const closed = new Promise(resolve => dialog.addEventListener('close', resolve, {once: true}));
    find('.debug .close').click();
    await closed;
    checks.tryClose = !dialog.open && document.activeElement === trigger && !link.isConnected
        && find('.try-result').hidden && !find('.try-result').textContent;
    trigger.click();
    checks.reuseDialog = find('.debug[open]') === dialog && all('.debug').length === 1
        && find('textarea[aria-label="JSON · name"]').value === '"保留输入"'
        && format.value === 'JSON' && extra.value === 'X-Trace: update';
    const fields = () => all('.field b').map(b => b.textContent).join();
    const inputs = () => all('.input input[type=text],.input textarea').map(n => n.ariaLabel).join();
    checks.all = fields() === 'X-Tenant,X-Token,name' && inputs() === 'HEADER · X-Tenant,HEADER · X-Token,JSON · name';
    let requestSignal;
    window.fetch = (url, {signal}) => new Promise((_, reject) => {
        requestSignal = signal;
        signal.addEventListener('abort', () => reject(signal.reason), {once: true});
    });
    const pending = find('.debug .primary').onclick();
    open('login');
    await pending;
    checks.abortOnSwitch = requestSignal.aborted && requestSignal.reason.name === 'AbortError';
    checks.discardDialog = !dialog.isConnected && !find('.debug');
    find('.try-open').click();
    checks.projectOnly = find('.try-address input').value === 'https://example.test/api/accounts/login'
        && !find('.try-headers textarea').value;
    checks.partial = fields() === 'X-Tenant,account' && inputs() === 'HEADER · X-Tenant,JSON · account';
    checks.isolated = !find('main').textContent.includes('修改名称');
    open('ping');
    find('.try-open').click();
    checks.ignored = fields() === '' && inputs() === '';
    checks.noEmptyTable = !find('table.fields');
    open('update');
    find('.try-open').click();
    checks.freshDialog = find('.debug[open]') !== dialog && !find('textarea[aria-label="JSON · name"]').value
        && !find('.try-headers textarea').value;
    open('filter');
    checks.automatic = find('.field:nth-child(2) .tag').textContent === '自动创建'
        && find('.request').innerText.includes('filter.id') && !!find('.nested-hint');
    find('.try-open').click();
    const form = find('.try-fields details[data-source="POST"]');
    const query = find('textarea[aria-label="GET · filter"]');
    checks.preHandler = inputs() === 'ROUTE · id,GET · filter,POST · filter'
        && find('select[aria-label="POST · filter 格式"]').value === '文本'
        && query.closest('.control').textContent.includes('COOKIE → GET → POST')
        && query.closest('.control').textContent.includes('筛选条件');
    checks.fallback = !form.open && query.offsetWidth > 0;
    // Another method can bind the same location as a structured object.
    const api = pages.get(location.hash).api;
    const filter = api.request.fields.find(field => field.key === 'filter');
    const structured = {...filter, method: 'guard', preHandler: false, sources: ['POST']};
    const shared = find('#try-template').content.firstElementChild.cloneNode(true);
    debugFields(shared, {...api, request: {...api.request, fields: [structured, filter]}});
    const parent = shared.querySelector('[aria-label="POST · filter"]');
    checks.shared = shared.querySelectorAll('[aria-label="POST · filter"]').length === 1
        && parent.closest('.control').textContent.includes('guard')
        && parent.closest('.control').textContent.includes('预处理')
        && shared.querySelector('[aria-label="POST · filter 格式"]').value === '文本'
        && !!shared.querySelector('[aria-label="POST · filter.id"]')
        && shared.querySelector('details[data-source="POST"]').open;
    form.open = true;
    const post = find('textarea[aria-label="POST · filter"]');
    post.value = '{"id":2}';
    post.dispatchEvent(new Event('input', {bubbles:true}));
    form.open = false;
    checks.counter = form.querySelector('summary').textContent.includes('1 / 1');
    query.value = '{"id":1}';
    query.dispatchEvent(new Event('input', {bubbles:true}));
    const route = find('input[aria-label="ROUTE · id"]');
    route.value = '42';
    route.dispatchEvent(new Event('input'));
    sent = null;
    window.fetch = async (url, init) => { sent = {url, init}; return new Response('ok'); };
    await find('.debug .primary').onclick();
    checks.routeConflict = !sent && find('.try-result').textContent.includes('占位符');
    find('.try-address input').value += '/{id}';
    await find('.debug .primary').onclick();
    checks.multi = sent.url.pathname.endsWith('/42') && sent.url.searchParams.get('filter') === query.value
        && sent.init.body.get('filter') === post.value;
    // Plain arrays have no ListItems metadata. Exercise the generated controls through fetch.
    function fill(label, value) {
        const field = find('textarea[aria-label="' + label + '"]');
        field.value = value;
        field.dispatchEvent(new Event('input'));
    }
    open('notify');
    checks.rawBody = find('.request .tag').textContent === '受规则限制'
        && find('.request .notes').textContent.includes('空正文按空字符串处理');
    open('overview');
    find('.try-open').click();
    const tags = find('input[aria-label="HEADER · X-Tag"]');
    const stores = find('input[aria-label="HEADER · X-Store-Id"]');
    const headers = find('[data-source="HEADER"]');
    checks.headerValues = headers.innerText.includes('逗号不会拆分') && headers.innerText.includes('curl')
        && tags.closest('.control').innerText.includes('取全部值') && stores.closest('.control').innerText.includes('int[]')
        && tags.placeholder === '单个请求头值' && stores.placeholder === tags.placeholder && !headers.querySelector('select');
    tags.value = 'a,b';
    tags.dispatchEvent(new Event('input'));
    fill('GET · ids', '[1,2]');
    await find('.debug .primary').onclick();
    checks.singleHeader = sent.init.headers.get('X-Tag') === 'a,b' && !sent.init.headers.has('X-Store-Id');
    checks.queryArray = sent.init.method === 'GET' && sent.url.searchParams.get('ids[0]') === '1'
        && sent.url.searchParams.get('ids[1]') === '2';
    open('export');
    find('.try-open').click();
    fill('POST · columns', '["id","name"]');
    await find('.debug .primary').onclick();
    checks.formArray = sent.init.body.get('columns[0]') === 'id' && sent.init.body.get('columns[1]') === 'name';
    open('inspect');
    checks.lastDeclaration = fields() === 'id,codes,X-TOKEN'
        && all('.request .tag').at(-1).textContent === '可省略'
        && !find('.request .sample') && !find('.request').textContent.includes('凭证');
    find('.try-open').click();
    checks.finalGuides = all('.try-fields .input-name,.try-fields .input-guide').length === 3
        && !find('.try-fields').textContent.includes('预处理')
        && find('select[aria-label="JSON · codes 格式"]').value === 'JSON';
    const token = find('input[aria-label="HEADER · X-TOKEN"]');
    token.value = 'abc';
    token.dispatchEvent(new Event('input'));
    fill('JSON · id', '7');
    fill('JSON · codes', '["1","2"]');
    await find('.debug .primary').onclick();
    checks.onePayload = sent.init.headers.get('X-Token') === 'abc'
        && sent.init.body === '{"id":"7","codes":["1","2"]}';
    open('bothGuards');
    find('.try-open').click();
    checks.lastGuard = fields() === 'x-token,id,codes' && find('.request').textContent.includes('登录凭证')
        && !find('.request').textContent.includes('租户凭证')
        && find('select[aria-label="JSON · codes 格式"]').value === '文本';
    open('tenantOnly');
    find('.try-open').click();
    checks.firstGuard = fields() === 'X-Token' && inputs() === 'HEADER · X-Token'
        && find('.try-fields').textContent.includes('租户凭证');
    open('noGuards');
    find('.try-open').click();
    checks.noGuards = fields() === '' && inputs() === '';
    open('partialMatch');
    find('.try-open').click();
    checks.partialMatch = fields() === 'x-token,id,codes,id'
        && all('textarea[aria-label="JSON · id"]').length === 1
        && all('textarea[aria-label="GET · id"]').length === 1;
    open('searchOrders');
    checks.flattenedRoots = fields() === 'page,X-Shop,id,filter,filter.id,note'
        && all('.request .source').map(n => n.textContent).join() === 'GET,HEADER,JSON,GET → JSON,随父级,JSON';
    find('.try-open').click();
    const parentGuide = find('[aria-label="GET · filter"]').closest('.control').textContent;
    const nestedGuide = find('[aria-label="GET · filter.id"]').closest('.control').textContent;
    checks.objectPriority = parentGuide.includes('GET → JSON') && parentGuide.includes('不跨来源合并')
        && !nestedGuide.includes('→') && !nestedGuide.includes('首个存在');
    const shop = find('input[aria-label="HEADER · X-Shop"]');
    shop.value = '22';
    shop.dispatchEvent(new Event('input'));
    fill('GET · page', '3');
    fill('JSON · id', '7');
    fill('JSON · filter.id', '9');
    await find('.debug .primary').onclick();
    checks.mixedPayload = sent.url.search === '?page=3' && sent.init.headers.get('X-Shop') === '22'
        && sent.init.body === '{"id":"7","filter":{"id":"9"}}';
    open('saveFilter');
    find('.try-open').click();
    fill('JSON · filter', '{"id":7}');
    const settings = '{"compact":false,"amount":0.0,"items":[{"qty":1e0,"price":1.20}]}';
    fill('JSON · settings', settings);
    await find('.debug .primary').onclick();
    const data = JSON.parse(sent.init.body);
    checks.jsonObject = data.filter.id === 7 && data.settings.compact === false;
    checks.jsonNumbers = sent.init.body.includes('"settings":' + settings);
    sent = null;
    fill('JSON · settings', '{"id":9007199254740993}');
    await find('.debug .primary').onclick();
    checks.unsafeJson = !sent && find('.try-result').textContent.includes('安全整数');
    const settingsFormat = find('select[aria-label="JSON · settings 格式"]');
    settingsFormat.value = '文本';
    settingsFormat.dispatchEvent(new Event('change'));
    fill('JSON · settings', '');
    await find('.debug .primary').onclick();
    checks.arrayAsText = JSON.parse(sent.init.body).settings === '';
    open('create');
    const badges = all('.example summary .status');
    checks.status = badges.map(b => b.textContent).join() ===
        '请求与响应,HTTP 204,HTTP 422,HTTP 503,HTTP 302,HTTP 200';
    checks.httpOnly = badges[5].parentNode.textContent.includes('业务失败')
        && find('.response-block .status').textContent === 'HTTP 200' && badges[4].classList.contains('redirect');
    checks.collapsed = !find('.example[open]') && badges.every(b => b.offsetWidth > 0);
    badges[2].click();
    checks.expand = find('.example[open] h3').textContent === '响应 · HTTP 422';
    const request = find('table.request');
    const responses = all('table.response');
    checks.columns = Array.from(request.tHead.rows[0].cells, cell => cell.textContent).join() === '字段,类型,来源,必填性,说明与约束,示例';
    const quantity = Array.from(request.tBodies[0].rows).find(row => row.cells[0].textContent === 'items[].quantity');
    checks.list = quantity.cells[1].textContent === 'int' && quantity.cells[2].textContent === 'JSON'
        && quantity.cells[4].textContent.includes('最小值为 1') && quantity.cells[5].textContent.includes('0.0');
    checks.compact = request.querySelector('tbody tr').offsetHeight < 60;
    checks.responses = responses.length === 2 && responses[0].innerText.includes('[].status')
        && responses[1].innerText.includes('可空性未知') && !responses[1].innerText.includes('示例');
    const notes = quantity.querySelector('.notes');
    notes.textContent = '订单说明'.repeat(100);
    window.dispatchEvent(new Event('resize'));
    const toggle = notes.nextElementSibling;
    const height = notes.clientHeight;
    toggle.click();
    checks.longNotes = height <= 84 && notes.clientHeight > height && toggle.textContent === '收起';
    toggle.click();
    checks.collapseNotes = height === notes.clientHeight;
    find('.try-open').click();
    const footer = find('.try-actions');
    const content = find('.try-content');
    content.style.maxHeight = '150px';
    const top = footer.getBoundingClientRect().top;
    content.scrollTop = content.scrollHeight;
    checks.footer = content.scrollTop > 0 && footer.getBoundingClientRect().top === top
        && footer.getBoundingClientRect().bottom <= innerHeight;
    checks.width = document.documentElement.scrollWidth <= innerWidth;
    const section = find('[data-source="JSON"]');
    const switcher = section.querySelector('.control > input[type=checkbox]');
    switcher.click();
    checks.rawMode = section.querySelector('summary').textContent.includes('原文模式')
        && !find('[aria-label="请求原文"]').hidden && !find('[aria-label="JSON · order_type"]').offsetWidth;
    switcher.click();
    checks.fieldsAgain = find('[aria-label="请求原文"]').hidden && find('[aria-label="JSON · order_type"]').offsetWidth > 0;
    return checks;
}

// Chrome's debugging pipe carries NUL-delimited JSON on descriptors 3 and 4.
async function* messages(stream) {
    let buffer = '';
    for await (const chunk of stream.setEncoding('utf8')) {
        const frames = (buffer + chunk).split('\0');
        buffer = frames.pop();
        for (const frame of frames) yield JSON.parse(frame);
    }
}

async function runChecks(chrome, dir, file) {
    const browser = spawn(chrome, [
        '--headless', '--disable-background-networking', '--no-first-run', '--window-size=960,800',
        '--user-data-dir=' + dir, '--remote-debugging-pipe',
    ], {stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe'], timeout: 30000});
    await once(browser, 'spawn');
    const closed = once(browser, 'close');
    const replies = messages(browser.stdio[4]);
    try {
        let id = 0;
        let sessionId;
        // Commands are sequential. Chrome can also send page events between replies.
        async function receive(method, matches) {
            while (true) {
                const {value, done} = await replies.next();
                if (done) throw new Error('Chrome closed while waiting for ' + method);
                if (matches(value)) return value;
            }
        }
        async function send(method, params = {}) {
            const command = {id: ++id, sessionId, method, params};
            browser.stdio[3].write(JSON.stringify(command) + '\0');
            const reply = await receive(method, message => message.id === command.id);
            if (reply.error) throw new Error(method + ': ' + reply.error.message);
            return reply.result;
        }

        const {targetId} = await send('Target.createTarget', {url: 'about:blank'});
        ({sessionId} = await send('Target.attachToTarget', {targetId, flatten: true}));
        await send('Page.enable');
        await send('Page.navigate', {url: pathToFileURL(file).href});
        await receive('page load', event => event.method === 'Page.loadEventFired' && event.sessionId === sessionId);

        // Await the actual Blob reads and click handlers instead of advancing a virtual clock.
        const {result, exceptionDetails} = await send('Runtime.evaluate', {
            expression: '(' + checkPage + ')()', awaitPromise: true, returnByValue: true,
        });
        if (exceptionDetails) throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);
        return result.value;
    } finally {
        browser.kill();
        await replies.return();
        await closed;
    }
}

test('desktop Chrome renders the standalone document and switches actions', async t => {
    const chrome = process.env.CHROME_BIN || (process.platform === 'darwin'
        ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : 'google-chrome');
    const dir = mkdtempSync(join(tmpdir(), 'annotation-doc-'));
    // Chrome helpers may finish writing the temporary profile after the browser exits.
    t.after(() => rmSync(dir, {recursive: true, force: true, maxRetries: 3}));
    const html = execFileSync('php', ['-r', String.raw`
        require 'vendor/autoload.php';
        use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
        use EasySwoole\HttpAnnotation\Document\Document;
        use EasySwoole\HttpAnnotation\Language\ChineseMap;
        use EasySwoole\HttpAnnotation\Tests\Document\Fixtures\Accounts;
        $doc = new Document('tests/Document/Fixtures', 'EasySwoole\HttpAnnotation\Tests\Document\Fixtures');
        $doc->getConfig()->setDescription(new Markdown('tests/Document/Fixtures/project.md'));
        $doc->getConfig()->setRuleDescriptions(ChineseMap::RULES);
        $doc->getConfig()->setPathMap([Accounts::class => ['update' => '/reconciliation/' . str_repeat('x', 100)]]);
        echo $doc->scan2Html();
    `], {cwd: join(__dirname, '../..'), encoding: 'utf8'});
    const file = join(dir, 'index.html');
    writeFileSync(file, html);
    const checks = await runChecks(chrome, dir, file);
    for (const [name, passed] of Object.entries(checks)) assert.ok(passed, name);
});
