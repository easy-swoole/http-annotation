'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');

// Load the standalone page without a browser or network requests.
const node = {textContent: '{"doc":{"groups":[]}}', append() {}, replaceChildren() {}};
const page = {
    document: {getElementById: () => node, querySelector: () => node, createElement: () => ({})},
    window: {}, location: {hash: ''}, Headers, URLSearchParams, FormData, File,
};
runInNewContext(readFileSync(__dirname + '/../../src/Document/assets/doc.js', 'utf8'), page);

function field(from, keys, value) {
    return {from, keys, check: {checked: true}, input: {value: JSON.stringify(value)}, format: {value: 'JSON'}};
}
function request(mode, inputs, raw = false, source = '') {
    return page.prepareRequest('POST', mode, '', '/save', inputs, raw, source, '');
}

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

test('render XML keys per source and use the original PHP text for large numbers', t => {
    const labels = [];
    t.mock.method(page.document, 'createElement', () => ({
        append() {}, set textContent(value) { labels.push(value); },
    }));
    const id = {key: 'id', method: 'detail', sources: ['XML', 'GET'], examples: [], fields: []};
    const attribute = {...id, xml: {kind: 'attribute'}};
    const number = JSON.parse('{"value":9007199254740993,"text":"9007199254740993"}');
    page.fields(node, [
        {...attribute, enum: [{name: 'Sample', ...number}], hasDefault: true,
            default: number.value, defaultText: number.text},
        {...attribute, sources: ['XML']},
        {...id, key: 'amount', xml: {kind: 'text'}, sources: ['GET', 'XML']},
        {...id, key: 'order.id'},
    ], 'orders[]');
    assert.ok(labels.includes('XML.orders[].@id → GET.orders[].id'));
    assert.ok(labels.includes('orders[].@id'));
    assert.ok(labels.includes('GET.orders[].amount → XML.orders[].#text'));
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

test('preserve JSON shapes and raw body bytes', () => {
    const json = request('json', [
        field('JSON', ['a.b'], null), field('JSON', ['a', 'b'], []), field('JSON', ['settings'], {}),
    ]);
    assert.deepEqual(JSON.parse(json.init.body), {'a.b': null, a: {b: []}, settings: {}});
    const raw = 'tag=a&tag=b&amount=0.00';
    assert.equal(request('form', [field('POST', ['ids'], [])], true, raw).init.body, raw);
    assert.throws(() => request('form', [field('GET', ['ids'], [])], true, raw), /ids/);
});
