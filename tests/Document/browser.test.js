'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {mkdtempSync, rmSync, writeFileSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join} = require('node:path');
const {pathToFileURL} = require('node:url');

// Run inside the generated document without a server or browser driver.
async function checkPage() {
    const find = selector => document.querySelector(selector);
    const all = selector => Array.from(document.querySelectorAll(selector));
    const checks = {};
    // Keep Chrome's virtual clock from skipping past pending Blob reads.
    const tick = setInterval(() => {}, 5);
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
    checks.trigger = trigger.textContent === '立即尝试' && !find('.debug').open;
    trigger.focus();
    trigger.click();
    checks.tryDialog = find('.debug').open && find('.try-address .verb').textContent === 'POST'
        && find('.try-address input').value.includes('/reconciliation/') && !find('.debug .primary').disabled && !sent;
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
    find('.debug .close').click();
    checks.tryClose = !find('.debug').open && document.activeElement === trigger;
    const fields = () => all('.field b').map(b => b.textContent).join();
    const inputs = () => all('.input input[type=text],.input textarea').map(n => n.ariaLabel).join();
    checks.all = fields() === 'X-Tenant,X-Token,name' && inputs() === 'HEADER · X-Tenant,HEADER · X-Token,JSON · name';
    open('login');
    checks.projectOnly = find('.try-address input').value === 'https://example.test/api/accounts/login'
        && !find('.try-headers textarea').value;
    checks.partial = fields() === 'X-Tenant,account' && inputs() === 'HEADER · X-Tenant,JSON · account';
    checks.isolated = !find('main').textContent.includes('修改名称');
    open('ping');
    checks.ignored = fields() === '' && inputs() === '';
    checks.noEmptyTable = !find('table.fields');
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
    clearInterval(tick);
    document.body.textContent = JSON.stringify(checks);
}

test('desktop Chrome renders the standalone document and switches actions', t => {
    const chrome = process.env.CHROME_BIN || (process.platform === 'darwin'
        ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : 'google-chrome');
    const dir = mkdtempSync(join(tmpdir(), 'annotation-doc-'));
    t.after(() => rmSync(dir, {recursive: true, force: true}));
    const html = execFileSync('php', ['-r', String.raw`
        require 'vendor/autoload.php';
        use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
        use EasySwoole\HttpAnnotation\Document\Document;
        use EasySwoole\HttpAnnotation\Tests\Document\Fixtures\Accounts;
        $doc = new Document('tests/Document/Fixtures', 'EasySwoole\HttpAnnotation\Tests\Document\Fixtures');
        $doc->getConfig()->setDescription(new Markdown('tests/Document/Fixtures/project.md'));
        $doc->getConfig()->setPathMap([Accounts::class => ['update' => '/reconciliation/' . str_repeat('x', 100)]]);
        echo $doc->scan2Html();
    `], {cwd: join(__dirname, '../..'), encoding: 'utf8'});
    const file = join(dir, 'index.html');
    writeFileSync(file, html.replace('</body>', '<script>(' + checkPage +
        ')().catch(e => { document.body.textContent = e.stack; });</script></body>'));
    const dom = execFileSync(chrome, [
        '--headless', '--disable-background-networking', '--no-first-run', '--window-size=960,800',
        '--user-data-dir=' + dir, '--virtual-time-budget=2000', '--dump-dom', pathToFileURL(file).href,
    ], {encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'pipe']});
    const result = dom.match(/<body>(.*?)<\/body>/s)[1].trim();
    assert.ok(result.startsWith('{'), result.slice(0, 500));
    for (const [name, passed] of Object.entries(JSON.parse(result))) assert.ok(passed, name);
});
