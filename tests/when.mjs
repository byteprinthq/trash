// node tests/when.mjs (Node 22.18 or newer reads TypeScript itself)
import assert from 'node:assert/strict';
import { when } from '../src/when.ts';

const now = Date.parse('2026-12-23T12:00:00Z');
const at = (seconds) => new Date(now + seconds * 1000).toISOString();
assert.equal(when(at(-10), 'en', now), 'now');
assert.equal(when(at(-3 * 3600), 'en', now), '3 hours ago');
assert.equal(when(at(-119), 'en', now), '1 minute ago');
assert.equal(when(at(14 * 86400 - 5), 'en', now), 'in 14 days');
assert.equal(when(at(3 * 86400), 'de', now), 'in 3 Tagen');
for (const locale of ['ar', 'fr', 'es', 'ru', 'zh-Hans']) assert.ok(when(at(-86400 * 40), locale, now));
console.log('when: fine');

const { fill, short } = await import('../src/texts.ts');
assert.equal(short('zh-Hans'), 'zh');
assert.equal(fill(undefined, 'title'), '');
assert.equal(fill({ a: '{{count}} von {{all}} {{x}}' }, 'a', { count: 2, all: 3 }), '2 von 3 {{x}}');
assert.equal(fill({}, 'a'), 'a');
const days = { a: 'x', a_one: 'one', a_few: '{{count}} few', a_many: 'many' };
assert.deepEqual([1, 2, 3, 14, 100].map((count) => fill(days, 'a', { count }, 'ar')), ['one', 'x', '3 few', 'many', 'x']);
assert.deepEqual([1, 21, 22, 25].map((count) => fill(days, 'a', { count }, 'ru')), ['one', 'one', '22 few', 'many']);
assert.equal(fill(days, 'a', { count: 5 }, 'en'), 'x');
console.log('texts: fine');
