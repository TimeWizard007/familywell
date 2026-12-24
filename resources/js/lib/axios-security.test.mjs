import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import process from 'node:process';
import { test } from 'node:test';
import axios from 'axios';

// Isolated SEC-001 S2.2 Axios regressions. Local HTTP only. No production targets.

const installed = JSON.parse(readFileSync(new URL('../../../node_modules/axios/package.json', import.meta.url), 'utf8'));

function listen(handler) {
    const server = createServer(handler);
    return new Promise((resolve) => {
        server.listen(0, '127.0.0.1', () => {
            const { port } = server.address();
            resolve({ server, url: `http://127.0.0.1:${port}` });
        });
    });
}

function close(server) {
    return new Promise((resolve, reject) => server.close((err) => (err ? reject(err) : resolve())));
}

test('installed Axios is the 1.22.0 security release', () => {
    assert.equal(installed.version, '1.22.0');
    assert.equal(axios.VERSION, '1.22.0');
    assert.deepEqual(axios.defaults.adapter, ['xhr', 'http', 'fetch']);
});

test('HTTP adapter completes a local request and surfaces HTTP errors', async () => {
    const { server, url } = await listen((req, res) => {
        if (req.url === '/missing') {
            res.writeHead(404, { 'content-type': 'text/plain' });
            res.end('nope');
            return;
        }
        res.writeHead(200, { 'content-type': 'text/plain' });
        res.end('ok');
    });
    try {
        const ok = await axios.get(`${url}/ok`, { adapter: 'http' });
        assert.equal(ok.status, 200);
        assert.equal(ok.data, 'ok');
        await assert.rejects(() => axios.get(`${url}/missing`, { adapter: 'http' }), (err) => err.response?.status === 404);
    } finally {
        await close(server);
    }
});

test('Fetch adapter completes a local request', async () => {
    const { server, url } = await listen((_req, res) => {
        res.writeHead(200, { 'content-type': 'text/plain' });
        res.end('fetch-ok');
    });
    try {
        const ok = await axios.get(`${url}/ok`, { adapter: 'fetch' });
        assert.equal(ok.status, 200);
        assert.equal(ok.data, 'fetch-ok');
    } finally {
        await close(server);
    }
});

test('AbortSignal cancels an in-flight HTTP request', async () => {
    const { server, url } = await listen((_req, res) => {
        setTimeout(() => {
            res.writeHead(200, { 'content-type': 'text/plain' });
            res.end('late');
        }, 500);
    });
    const controller = new AbortController();
    try {
        const pending = axios.get(`${url}/slow`, { adapter: 'http', signal: controller.signal });
        controller.abort();
        await assert.rejects(pending, (err) => axios.isCancel(err) || err.code === 'ERR_CANCELED');
    } finally {
        await close(server);
    }
});

test('AbortSignal cancels an in-flight Fetch request', async () => {
    const { server, url } = await listen((_req, res) => {
        setTimeout(() => {
            res.writeHead(200, { 'content-type': 'text/plain' });
            res.end('late');
        }, 500);
    });
    const controller = new AbortController();
    try {
        const pending = axios.get(`${url}/slow`, { adapter: 'fetch', signal: controller.signal });
        controller.abort();
        await assert.rejects(pending, (err) => axios.isCancel(err) || err.code === 'ERR_CANCELED');
    } finally {
        await close(server);
    }
});

test('Fetch adapter ignores a prototype-polluted unsubscribe during AbortSignal cleanup', async () => {
    const { server, url } = await listen((_req, res) => {
        res.writeHead(200, { 'content-type': 'text/plain' });
        res.end('ok');
    });
    const controller = new AbortController();
    let uncaught = null;
    const onUncaught = (err) => {
        uncaught = err;
    };
    process.on('uncaughtException', onUncaught);
    Object.prototype.unsubscribe = 'polluted-data';
    try {
        const ok = await axios.get(`${url}/ok`, { adapter: 'fetch', signal: controller.signal });
        assert.equal(ok.data, 'ok');
        await new Promise((resolve) => setTimeout(resolve, 30));
        assert.equal(uncaught, null);
    } finally {
        delete Object.prototype.unsubscribe;
        process.off('uncaughtException', onUncaught);
        await close(server);
    }
});

test('proxy environment lookup ignores inherited Object.prototype values', async () => {
    const seen = [];
    const { server, url } = await listen((req, res) => {
        seen.push(req.url);
        res.writeHead(200, { 'content-type': 'text/plain' });
        res.end('direct');
    });
    const previous = {
        HTTP_PROXY: process.env.HTTP_PROXY,
        http_proxy: process.env.http_proxy,
        HTTPS_PROXY: process.env.HTTPS_PROXY,
        https_proxy: process.env.https_proxy,
        ALL_PROXY: process.env.ALL_PROXY,
        all_proxy: process.env.all_proxy,
    };
    for (const key of Object.keys(previous)) {
        delete process.env[key];
    }
    Object.prototype.HTTP_PROXY = 'http://127.0.0.1:1';
    try {
        const ok = await axios.get(`${url}/direct`, { adapter: 'http' });
        assert.equal(ok.data, 'direct');
        assert.deepEqual(seen, ['/direct']);
    } finally {
        delete Object.prototype.HTTP_PROXY;
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) {
                delete process.env[key];
            } else {
                process.env[key] = value;
            }
        }
        await close(server);
    }
});
