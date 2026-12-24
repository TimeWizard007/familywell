import assert from 'node:assert/strict';
import { test } from 'node:test';
import MarkdownIt from 'markdown-it';

// SEC-001 S1: markdown-it must keep HTML disabled so note/editor payloads stay text.
test('markdown-it does not emit raw script tags when html is disabled', () => {
    const md = new MarkdownIt({ html: false, linkify: true });
    const rendered = md.render('<script>alert(1)</script>\n\n[xss](javascript:alert(1))');

    assert.equal(rendered.includes('<script>'), false);
    assert.equal(rendered.includes('href="javascript:'), false);
    assert.match(rendered, /&lt;script&gt;/);
});

test('javascript: links are not emitted as hrefs when html is disabled', () => {
    const md = new MarkdownIt({ html: false, linkify: false });
    const rendered = md.render('[click](javascript:alert(1))');
    assert.equal(rendered.includes('href="javascript:'), false);
});
