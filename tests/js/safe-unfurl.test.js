// Tests for the address detection and the DOM helpers in public/safe-unfurl.js. Run: node --test tests/js/*.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

require(path.join(__dirname, '../../public/safe-unfurl.js'));
const { split, firstUrl } = globalThis.SafeUnfurl;

const urls = (text) => split(text).filter((part) => part.url !== undefined).map((part) => part.url);

test('an address in the middle of a sentence, the final full stop is not part of it', () => {
    assert.deepEqual(split('See https://example.org/a.'), [{ text: 'See ' }, { url: 'https://example.org/a' }, { text: '.' }]);
});

test('trailing punctuation and commas stay out, parameters stay in', () => {
    assert.deepEqual(urls('More: http://a.de/x?y=1&z=2, and https://b.de!'), ['http://a.de/x?y=1&z=2', 'https://b.de']);
    assert.deepEqual(urls('https://a.de/x...'), ['https://a.de/x']);
});

test('brackets: balanced ones belong to the address, an enclosing one does not', () => {
    assert.deepEqual(urls('(see https://example.org/a_(b))'), ['https://example.org/a_(b)']);
    assert.deepEqual(urls('(https://example.org/a)'), ['https://example.org/a']);
    assert.deepEqual(urls('<https://a.de/y>'), ['https://a.de/y']);
});

test('only http and https become a link', () => {
    assert.deepEqual(urls('javascript:alert(1) data:text/html,x ftp://x.de file:///etc/passwd'), []);
    assert.deepEqual(urls('HTTPS://EXAMPLE.ORG/X'), ['HTTPS://EXAMPLE.ORG/X']);
});

test('without a host name it is not an address', () => {
    assert.deepEqual(urls('https:// and http:///x'), []);
});

test('umlauts and several addresses in one message', () => {
    assert.deepEqual(urls('https://example.org/Straße-ü?x=ä and\nhttps://b.de/zwei'), ['https://example.org/Straße-ü?x=ä', 'https://b.de/zwei']);
});

test('text without an address stays unchanged, and the parts add up to the original', () => {
    assert.deepEqual(split('nothing'), [{ text: 'nothing' }]);
    assert.equal(split('a https://x.de/b c').map((part) => part.text ?? part.url).join(''), 'a https://x.de/b c');
    assert.deepEqual(split(''), []);
});

test('firstUrl returns the first address or null', () => {
    assert.equal(firstUrl('x https://a.de y https://b.de'), 'https://a.de');
    assert.equal(firstUrl('nothing'), null);
});

// A minimal DOM: just enough for nodes() and card().
const fakeDocument = () => {
    const make = (tag) => ({
        tag, className: '', textContent: '', children: [], listeners: {}, removed: false,
        append(...items) { this.children.push(...items); },
        addEventListener(type, handler) { this.listeners[type] = handler; },
        remove() { this.removed = true; },
    });

    return { createElement: make, createTextNode: (text) => ({ tag: '#text', textContent: text }) };
};

test('nodes() builds text nodes and safe links', () => {
    globalThis.document = fakeDocument();
    const nodes = globalThis.SafeUnfurl.nodes('see https://a.de/x now');

    assert.deepEqual(nodes.map((node) => node.tag), ['#text', 'a', '#text']);
    assert.equal(nodes[1].href, 'https://a.de/x');
    assert.equal(nodes[1].textContent, 'https://a.de/x');
    assert.equal(nodes[1].className, 'unfurl-link');
    assert.equal(nodes[1].target, '_blank');
    assert.equal(nodes[1].rel, 'noopener noreferrer nofollow');
});

test('card() shows the data as text and drops a broken image', () => {
    globalThis.document = fakeDocument();
    const card = globalThis.SafeUnfurl.card({ url: 'https://a.de/x', title: '<b>Title</b>', description: 'Text', siteName: 'a.de', image: '/img/1' });

    assert.equal(card.className, 'unfurl');
    assert.equal(card.rel, 'noopener noreferrer nofollow');
    const [image, body] = card.children;
    assert.equal(image.src, '/img/1');
    assert.deepEqual(body.children.map((child) => [child.className, child.textContent]), [['unfurl__site', 'a.de'], ['unfurl__title', '<b>Title</b>'], ['unfurl__text', 'Text']]);
    image.listeners.error();
    assert.equal(image.removed, true);
});

test('card() without image, site name and description', () => {
    globalThis.document = fakeDocument();
    const card = globalThis.SafeUnfurl.card({ url: 'https://a.de/x', title: 'Only a title', description: '', siteName: '', image: null });

    assert.equal(card.children.length, 1);
    assert.deepEqual(card.children[0].children.map((child) => child.className), ['unfurl__title']);
});
