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
