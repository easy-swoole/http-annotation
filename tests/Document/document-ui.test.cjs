const vm = require('node:vm');
const assert = require('node:assert/strict');

// 最小 DOM 替身，用于验证初始化、页面切换和动态表单。
class Element {
    constructor(tag = 'div') {
        this.tag = tag;
        this.children = [];
        this.dataset = {};
        this.style = {};
        this.listeners = {};
        this.value = '';
        this.innerHTML = '<h1>首页</h1>';
        this.classList = {add() {}, remove() {}};
    }
    append(...children) { this.children.push(...children); }
    replaceChildren() { this.children = []; }
    setAttribute() {}
    dispatchEvent(event) { if (this.listeners[event.type]) this.listeners[event.type](event); }
    add(option) {
        this.children.push(option);
        if (!this.value) this.value = option.value;
    }
    addEventListener(type, handler) {
        assert.equal(typeof handler, 'function');
        this.listeners[type] = handler;
    }
    querySelectorAll() { return []; }
    querySelector(selector) {
        for (const child of this.children) {
            if (child.className === selector.slice(1)) return child;
            const match = child.querySelector?.(selector);
            if (match) return match;
        }
        return null;
    }
    contains() { return true; }
    focus() { this.focused = true; }
    showModal() { this.open = true; }
    close() { this.open = false; if (this.listeners.close) this.listeners.close(); }
}

const param = (type, from) => ({type, from, validateRules: {}});
const group = {
    descriptionHtml: '<p>分组说明</p>', onRequestParams: {}, children: {},
    apiList: {
        upload: {apiName: 'upload', allowMethod: 'POST', requestPath: '/upload',
            acceptContentType: 'FORM_DATA', requestParams: {file: param('FILE', 'FILE')},
            requestExamples: [], responseExamples: {success: [], fail: []}},
        detail: {apiName: 'detail', description: '## 消息详情\n查询消息记录 Searchable Description', allowMethod: 'POST', requestPath: '/detail',
            acceptContentType: 'JSON', requestParams: {msgId: param('STRING', 'JSON')},
            requestExamples: [], responseExamples: {success: [], fail: []}},
    },
};
const template = require('./load-template.cjs')();
const script = template.split('<script>')[1].split('</script>')[0]
    .replace('{{$docData}}', JSON.stringify({Common: group}))
    .replace('{{$config}}', JSON.stringify({projectName: '文档', host: 'http://localhost', hasDescription: true}));
const elements = new Map();
const documentListeners = {};
const document = {
    addEventListener(type, handler, capture) {
        assert.equal(capture, true);
        documentListeners[type] = handler;
    },
    getElementById(id) {
        if (!elements.has(id)) elements.set(id, new Element());
        return elements.get(id);
    },
    createElement: tag => new Element(tag),
    createTextNode: text => text,
};
const context = vm.createContext({document, window: {scrollTo() {}, addEventListener: document.addEventListener}, location: {href: 'http://localhost/docs'},
    Event, URL, URLSearchParams, Headers, File: class {}, history: {pushState(_state, _title, hash) {context.location.hash = hash;}}, Option: class {constructor(text, value) {this.value = value;}}});
vm.runInContext(script, context);

function selectApi(name) {
    const target = new Element('a');
    target.dataset = {path: '["Common"]', api: name};
    target.matches = () => false;
    context.handleMenuClick({target: {closest: () => target}, preventDefault() {}});
    context.openTryDialog({target: {closest: () => target}});
}
selectApi('upload');
assert.match(elements.get('content').innerHTML, /立即尝试/);
assert.equal(elements.get('try-method').value, 'POST');
const row = elements.get('try-fields').children[0];
assert.equal(row.querySelector('.try-value').type, 'file');
assert.equal(row.querySelector('.try-value').disabled, false);
row.querySelector('.try-value').listeners.change();
assert.equal(row.children[0].children[0].checked, true);
selectApi('detail');
const fields = elements.get('try-fields').children;
assert.equal(fields.length, 1);
assert.equal(fields[0].children[1].tag, 'textarea');
assert.equal(fields[0].children[1].id, 'try-raw-body');
elements.get('projectName').listeners.click();
assert.equal(elements.get('content').innerHTML, '<h1>首页</h1>');
assert(elements.get('try-form').listeners.submit);
let prevented = false;
let aborted = false;
context.testController = {abort() { aborted = true; }};
vm.runInContext('tryController = testController;', context);
elements.get('try-dialog').listeners.cancel({preventDefault() { prevented = true; }});
assert.equal(prevented, true);
assert.equal(elements.get('try-dialog').open, false);
assert.equal(aborted, true);
// 模拟输入框有焦点时冒泡到文档的 Esc 键盘事件。
elements.get('try-dialog').showModal();
let stopped = false;
prevented = false;
documentListeners.keydown({key: 'Escape', target: new Element('textarea'),
    preventDefault() { prevented = true; }, stopPropagation() { stopped = true; }});
assert.equal(elements.get('try-dialog').open, false);
assert.equal(prevented, true);
assert.equal(stopped, true);
elements.get('try-dialog').showModal();
documentListeners.keydown({key: 'Enter'});
assert.equal(elements.get('try-dialog').open, true);
elements.get('try-dialog').close();
documentListeners.keydown({key: 'Escape'});
elements.get('try-dialog').showModal();
documentListeners.keyup({code: 'Escape', preventDefault() {}, stopPropagation() {}});
assert.equal(elements.get('try-dialog').open, false);
assert.equal(elements.get('try-close').focused, true);

console.log('页面初始化、菜单切换、文件控件、JSON 编辑器和返回首页检查通过');

assert.equal(context.searchDocuments('DETAIL')[0].apiName, 'detail');
assert.equal(context.searchDocuments('/upload')[0].apiName, 'upload');
assert.equal(context.searchDocuments('Common detail').length, 1);
assert.equal(context.searchDocuments('missing').length, 0);
assert.equal(context.searchDocuments('  ').length, 0);
context.openSearchResult(context.searchDocuments('detail')[0]);
assert.match(elements.get('content').innerHTML, /detail/);
assert.equal(elements.get('doc-search-results').hidden, true);
console.log('搜索分组、接口、路径与结果跳转检查通过');

assert.equal(context.searchDocuments('查询消息记录')[0].apiName, 'detail');
assert.equal(context.searchDocuments('消息详情')[0].apiName, 'detail');
assert.equal(context.searchDocuments('searchable description')[0].apiName, 'detail');
assert.equal(context.searchDocuments('Common 查询消息记录')[0].apiName, 'detail');
console.log('接口 description 与 Markdown 说明搜索检查通过');

const contextSnippet = context.buildSearchContext({description: '前文'.repeat(40) + '目标词' + '后文'.repeat(40)}, '目标词');
assert.match(contextSnippet, /前文<mark>目标词<\/mark>后文/);
assert(contextSnippet.startsWith('…') && contextSnippet.endsWith('…'));
assert.equal(context.buildSearchContext({description: null}, '目标词'), '');
assert.equal(context.highlightSearchText('<script>a.b</script>', 'a.b'), '&lt;script&gt;<mark>a.b</mark>&lt;/script&gt;');
assert.equal(context.highlightSearchText('a[b] c++', 'a[b] c++'), '<mark>a[b]</mark> <mark>c++</mark>');
assert.match(context.buildSearchContext({description: 'first ' + 'x'.repeat(100) + ' last'}, 'first last'), /<mark>first<\/mark>.*<mark>last<\/mark>/);
console.log('搜索上下文、关键词高亮及 HTML 转义检查通过');

// 参数来源兼容当前枚举名称以及多个来源的文档数据。
assert.match(context.parameterTable({token: {from: 'HEADER'}}), /<th>来源<\/th>/);
assert.match(context.parameterTable({token: {from: 'HEADER'}}), /<td>HEADER<\/td>/);
assert.match(context.parameterTable({id: {from: ['GET', 'POST']}}), /<td>GET, POST<\/td>/);
assert.match(context.parameterTable({id: {from: '<source>'}}), /&lt;source&gt;/);
console.log('请求参数来源展示检查通过');

// 表格和调试表单共用必填语义。默认值可以预选，但不决定必填标记。
for (const [validateRules, defaultValue, label, checked] of [
    [{Required: {}}, null, '必填', true],
    [{Required: {}, NotEmpty: {}}, 'default', '必填', true],
    [{NotEmpty: {msg: '不能为空'}}, null, '非空', false],
    [{NotEmpty: {}}, 0, '非空', true],
    [{NotEmpty: {}}, false, '非空', true],
    [{RequiredIf: {}}, null, '条件必填', false],
    [{RequiredWith: {}}, null, '条件必填', false],
    [{RequiredWithout: {}}, null, '条件必填', false],
    [{Required: {}, RequiredIf: {}}, null, '必填', true],
    [{WhenColumnValueInArray: {args: {then: {Required: []}, else: []}}}, null, '条件必填', false],
    [{WhenColumnValueInArray: {args: {
        then: {Optional: []},
        else: {WhenColumnValueInArray: {then: {Required: []}, else: []}},
    }}}, null, '条件必填', false],
    [{WhenColumnValueInArray: {args: {then: {Equal: []}, else: []}}}, null, '', false],
    [{Optional: {}}, null, '', false],
    [{}, 'default', '', true],
]) {
    const definition = {...param('STRING', 'GET'), validateRules, defaultValue};
    const table = context.parameterTable({ticket: definition});
    const badge = table.match(/ticket<span class="[^"]+">([^<]+)<\/span>/);
    assert.equal(badge?.[1] || '', label);
    const field = context.buildParameterField('ticket', definition, 'GET', null);
    const [include, text] = field.children[0].children;
    assert.equal(text, ' ticket' + (label ? '（' + label + '）' : ''));
    assert.equal(include.checked, checked);
}
console.log('必填、条件必填、非空标记和默认勾选检查通过');

// 当前 Param->from 是单个来源；兼容旧数组格式。
const headerField = context.buildParameterField('testHeader', param('STRING', 'HEADER'), 'GET', null);
assert.equal(headerField.querySelector('.try-source').value, 'HEADER');
assert.equal(headerField.querySelector('.try-value').disabled, false);
const getField = context.buildParameterField('id', param('STRING', 'GET'), 'GET', null);
assert.equal(getField.querySelector('.try-source').value, 'GET');
const postField = context.buildParameterField('name', param('STRING', 'POST'), 'POST', null);
assert.equal(postField.querySelector('.try-source').value, 'POST');
assert.equal(context.buildParameterField('msgId', param('STRING', 'JSON'), 'POST', 'JSON'), null);
assert.equal(context.buildParameterField('token', param('STRING', 'HEADER'), 'POST', 'JSON').querySelector('.try-source').value, 'HEADER');
assert.equal(context.buildParameterField('id', {from: ['GET', 'POST']}, 'POST', null).querySelector('.try-source').value, 'POST');
console.log('立即尝试的单个参数来源与旧数组格式检查通过');

context.openSearchResult({path: ['Common'], apiName: 'upload'});
assert.equal(new URLSearchParams(context.location.hash.slice(1)).get('api'), 'upload');
context.location.hash = '#group=Common&api=detail&section=' + encodeURIComponent('请求参数');
context.restoreDocumentHash();
assert.match(elements.get('content').innerHTML, /detail/);
context.location.hash = '#group=Common';
documentListeners.hashchange();
assert.match(elements.get('content').innerHTML, /分组说明/);
context.location.hash = '#';
documentListeners.popstate();
assert.equal(elements.get('content').innerHTML, '<h1>首页</h1>');
context.location.hash = '#group=Missing&api=detail';
assert.doesNotThrow(() => context.restoreDocumentHash());
const heading = {textContent: '请求参数', scrollIntoView() {this.scrolled = true;}};
elements.get('content').querySelectorAll = () => [heading];
context.location.hash = '#group=Common&api=detail&section=' + encodeURIComponent('请求参数');
context.restoreDocumentHash();
assert.equal(heading.scrolled, true);
const chapterLink = elements.get('right-menu').children[0].children[0];
assert.equal(new URLSearchParams(chapterLink.href.slice(1)).get('api'), 'detail');
assert.equal(new URLSearchParams(chapterLink.href.slice(1)).get('section'), '请求参数');
console.log('哈希菜单、章节定位、历史导航及无效链接检查通过');

const cookieField = context.buildParameterField('ticket', param('STRING', 'COOKIE'), 'GET', null);
assert.equal(cookieField.querySelector('.try-source').value, 'COOKIE');
assert.equal(cookieField.querySelector('.try-value').disabled, false);
assert(context.buildParameterField('ticket', param('STRING', 'COOKIE'), 'POST', 'JSON'));
context.applyTryCookies({url: 'http://localhost/api/logout'}, [{source: 'COOKIE', name: 'ticket', value: 'a b'}]);
assert.match(document.cookie, /ticket=a%20b/);
assert.throws(() => context.applyTryCookies({url: 'http://other.test/logout'}, [{source: 'COOKIE', name: 'ticket', value: 'abc'}]), /同源/);
assert.throws(() => context.applyTryCookies({url: 'http://localhost/logout'}, [{source: 'COOKIE', name: 'bad;name', value: 'abc'}]), /无效/);
console.log('COOKIE 表单、设置及跨域提示检查通过');

const multiSourceRow = context.buildParameterField('id', {from: ['GET', 'POST'], type: 'STRING'}, 'POST', null);
const multiSourceSelect = multiSourceRow.querySelector('.try-source');
assert.equal(multiSourceSelect.children.map(option => option.value).join(','), 'GET,POST');
assert.equal(multiSourceSelect.disabled, false);
multiSourceSelect.value = 'GET';
multiSourceSelect.listeners.change();
assert.match(multiSourceRow.querySelector('.try-hint').textContent, /URL 查询参数/);
multiSourceSelect.value = 'POST';
multiSourceSelect.listeners.change();
assert.match(multiSourceRow.querySelector('.try-hint').textContent, /表单参数/);
const fileSources = context.buildParameterField('upload', {from: ['POST', 'FILE'], type: 'STRING'}, 'POST', null);
fileSources.querySelector('.try-source').value = 'FILE';
fileSources.querySelector('.try-source').listeners.change();
assert.equal(fileSources.querySelector('.try-value').type, 'file');
fileSources.querySelector('.try-source').value = 'POST';
fileSources.querySelector('.try-source').listeners.change();
assert.equal(fileSources.querySelector('.try-value').type, 'text');
console.log('多来源选项和输入控件切换检查通过');

for (const from of ['GET', 'POST', 'HEADER', 'COOKIE', 'FILE']) {
    const fixed = context.buildParameterField('input', {from: [from], type: from === 'FILE' ? 'FILE' : 'STRING'}, 'POST', null);
    assert.equal(fixed.querySelector('.try-source').disabled, true);
    assert.equal(fixed.querySelector('.try-source').value, from);
    assert.equal(fixed.querySelector('.try-value').disabled, false);
}
assert.equal(context.buildParameterField('input', {from: ['GET', 'POST']}, 'POST', null).querySelector('.try-source').disabled, false);
console.log('单一来源固定、多来源可选检查通过');

selectApi('upload');
elements.get('try-dialog').close();
selectApi('detail');
elements.get('try-raw-body').value = '{"msgId":"remember"}';
elements.get('try-form').listeners.input();
elements.get('try-dialog').close();
selectApi('detail');
assert.equal(elements.get('try-raw-body').value, '{"msgId":"remember"}');
console.log('立即尝试请求体记忆和恢复检查通过');

const responseFields = [
    {name: 'code', exampleValue: 0, type: 'int', description: '响应码'},
    {name: 'result.enabled', exampleValue: false, type: 'bool', description: null},
    {name: 'result.items', exampleValue: [{id: 1}], type: 'array', description: '数据列表'},
    {name: 'msg', exampleValue: '<script>alert(1)</script>', type: 'string', description: '<img src=x>'},
];
const responseTable = context.responseParameterTable(responseFields);
assert.ok(responseTable.includes('<th>参数名</th><th>参数值</th><th>参数类型</th><th>描述说明</th>'));
assert.ok(responseTable.includes('<td>0</td>'));
assert.ok(responseTable.includes('<td>false</td>'));
assert.ok(responseTable.includes('result.enabled'));
assert.ok(responseTable.includes('<td>array</td>'));
assert.ok(responseTable.includes('[{&quot;id&quot;:1}]'));
assert.ok(responseTable.includes('&lt;script&gt;'));
assert.ok(!responseTable.includes('<script>'));
assert.ok(!responseTable.includes('<img'));
assert.ok(context.responseParameterTable([]).includes('暂无示例'));
assert.ok(context.responseParameterTable(undefined).includes('暂无示例'));
context.renderApi({...group.apiList.detail, responseParams: responseFields}, {});
const responsePage = elements.get('content').innerHTML;
assert.ok(responsePage.indexOf('<h3>响应参数</h3>') > responsePage.indexOf('<h3>请求参数</h3>'));
assert.ok(responsePage.indexOf('<h3>响应参数</h3>') < responsePage.indexOf('<h3>请求示例</h3>'));
console.log('响应参数表、章节顺序、空值和 HTML 转义检查通过');

const nestedParams = {
    boxes: {...param('array', ['JSON']), items: {
        ...param('object', ['JSON']), children: {
            id: {...param('INT', ['JSON']), defaultValue: 0, deprecated: true},
            detail: {...param('object', ['JSON']), children: {
                name: {...param('STRING', ['JSON']), description: '<script>unsafe</script>'},
            }},
        },
    }},
    codes: {...param('array', ['JSON']), items: {...param(null, ['JSON']), validateRules: {Required: {msg: '必填'}}}},
};
const nestedTable = context.parameterTable(nestedParams);
for (const name of ['boxes', 'boxes[]', 'boxes[].id', 'boxes[].detail', 'boxes[].detail.name', 'codes[]']) {
    assert.ok(nestedTable.includes('>' + name + '<'), name);
}
assert.ok(nestedTable.includes('&lt;script&gt;unsafe&lt;/script&gt;'));
assert.ok(!nestedTable.includes('<script>'));
assert.ok(nestedTable.includes('<td>0</td>'));
assert.ok(nestedTable.includes('codes[]<span class="param-required-badge">必填</span>'));
context.testNestedParams = nestedParams;
vm.runInContext("activeTryApi = {allowMethod: 'POST', acceptContentType: 'JSON'}; activeTryParams = Object.entries(testNestedParams); buildTryFields();", context);
assert.equal(elements.get('try-fields').children.length, 1);
assert.equal(elements.get('try-fields').children[0].children[1].id, 'try-raw-body');
assert.deepEqual(Object.keys(nestedParams), ['boxes', 'codes']);
console.log('嵌套参数路径、类型、转义及 JSON 调试输入框兼容检查通过');

// 公共 HEADER 与根 DTO、根列表的同名字段都要保留，普通参数仍由 action 覆盖。
const rootApi = {...group.apiList.detail, apiName: 'login', isRootParam: true,
    requestParams: {token: param('STRING', 'JSON')}};
const loginGroup = {onRequestParams: {
    token: param('STRING', 'HEADER'),
    unused: {...param('STRING', 'HEADER'), ignoreAction: ['login']},
}};
context.renderApi(rootApi, loginGroup);
const loginHtml = elements.get('content').innerHTML;
assert.equal(loginHtml.match(/<td>token<\/td>/g).length, 2);
assert.match(loginHtml, /公共请求参数.*HEADER.*请求参数.*JSON/);
assert.doesNotMatch(loginHtml, /unused/);
context.buildTryFields();
const [editor, tokenRow] = elements.get('try-fields').children;
assert.deepEqual(JSON.parse(editor.children[1].value), {token: ''});
tokenRow.querySelector('.try-value').value = 'header-value';
tokenRow.querySelector('.try-include').checked = true;
const loginRequest = context.buildTryRequest('/login', 'POST', context.collectTryFields(),
    {type: 'JSON', value: '{"token":"body-value"}'});
assert.equal(loginRequest.options.headers.get('token'), 'header-value');
assert.equal(loginRequest.options.body, '{"token":"body-value"}');

context.renderApi({...rootApi, requestParams: {body: {...param('array', 'JSON'), isRoot: true}}},
    {onRequestParams: {body: param('STRING', 'HEADER')}});
context.buildTryFields();
assert.equal(context.defaultBodyTemplate('JSON'), '[]');
assert.equal(elements.get('try-fields').children[1].dataset.name, 'body');

const queryApi = {...rootApi, allowMethod: 'GET', acceptContentType: null, requestParams: {token: param('STRING', 'GET')}};
context.renderApi(queryApi, loginGroup);
context.buildTryFields();
vm.runInContext("tryDraftKey = 'root-field-collision'", context);
const queryFields = elements.get('try-fields').children;
assert.equal(queryFields.length, 2);
for (const field of queryFields) {
    field.querySelector('.try-value').value = field.querySelector('.try-source').value + '-value';
    field.querySelector('.try-include').checked = true;
}
context.saveTryDraft();
context.buildTryFields();
context.restoreTryDraft();
const queryRequest = context.buildTryRequest('/login', 'GET', context.collectTryFields());
assert.equal(queryRequest.options.headers.get('token'), 'HEADER-value');
assert.equal(new URL(queryRequest.url).searchParams.get('token'), 'GET-value');

context.renderApi({...queryApi, isRootParam: false}, loginGroup);
context.buildTryFields();
assert.equal(elements.get('try-fields').children.length, 1);
assert.equal(elements.get('try-fields').children[0].querySelector('.try-source').value, 'GET');
console.log('根对象、根列表同名参数分离、草稿恢复和普通参数覆盖检查通过');
