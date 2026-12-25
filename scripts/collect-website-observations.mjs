#!/usr/bin/env node
// Read-only website observations for the profile assessment: GET requests only, public hosts only,
// no clicks, form submissions or bookings. Usage: node scripts/collect-website-observations.mjs targets.json out.json
// ("-" reads stdin and writes stdout). Every browser connection goes through a local proxy that resolves the
// name itself and connects to the checked address, so redirects and DNS changes cannot reach private hosts.
import fs from 'node:fs';
import dns from 'node:dns/promises';
import http from 'node:http';
import net from 'node:net';
import { chromium } from 'playwright';

const [, , input, output] = process.argv;
const targets = JSON.parse(fs.readFileSync(input === '-' ? 0 : input, 'utf8'));
const PRIVATE = new net.BlockList();
for (const [address, bits] of [['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['224.0.0.0', 4], ['240.0.0.0', 4]]) PRIVATE.addSubnet(address, bits);
// Node matches IPv4 addresses against IPv4-mapped rules, so "::..." addresses are refused by their text.
for (const [address, bits] of [['64:ff9b::', 96], ['2002::', 16], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8]]) PRIVATE.addSubnet(address, bits, 'ipv6');
const SOCIAL = /^https?:\/\/(www\.)?(facebook\.com|instagram\.com|x\.com|twitter\.com|linkedin\.com|youtube\.com|tiktok\.com|pinterest\.com)\//i;
const BOOKING = /\b(book|reserve|reservation|appointment|schedule|order online|order now|get a quote|free estimate|request (a )?(quote|estimate|service))\b/i;

const hosts = new Map();
/** The address to connect to, only when every address of the host is public. */
async function resolve(host) {
    host = host.replace(/^\[|\]$/g, '');
    if (!hosts.has(host)) {
        hosts.set(host, (async () => {
            const addresses = net.isIP(host) ? [host] : (await dns.lookup(host, { all: true })).map((a) => a.address);
            return addresses.length > 0 && addresses.every((a) => !a.startsWith('::') && !PRIVATE.check(a, net.isIPv6(a) ? 'ipv6' : 'ipv4')) ? addresses[0] : null;
        })().catch(() => null));
    }
    return hosts.get(host);
}
async function isPublic(url) {
    let parsed;
    try { parsed = new URL(url); } catch { return false; }
    return ['http:', 'https:'].includes(parsed.protocol) && (await resolve(parsed.hostname)) !== null;
}

const proxy = http.createServer(async (request, response) => {
    let target;
    try { target = new URL(request.url); } catch { return response.destroy(); }
    const address = request.method === 'GET' && target.protocol === 'http:' && ['', '80'].includes(target.port) ? await resolve(target.hostname) : null;
    if (address === null) { response.writeHead(403); return response.end(); }
    const upstream = http.request({ host: address, port: 80, path: target.pathname + target.search, headers: request.headers }, (answer) => {
        response.writeHead(answer.statusCode, answer.headers);
        answer.pipe(response);
    });
    upstream.on('error', () => response.destroy());
    upstream.end();
});
proxy.on('connect', async (request, socket, head) => {
    socket.on('error', () => {});
    const [, host, port] = request.url.match(/^(.*):(\d+)$/) ?? [];
    const address = port === '443' ? await resolve(host) : null;
    if (address === null) return socket.end('HTTP/1.1 403 Forbidden\r\n\r\n');
    const upstream = net.connect(443, address, () => {
        socket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
        upstream.write(head);
        upstream.pipe(socket);
        socket.pipe(upstream);
    });
    upstream.on('error', () => socket.destroy());
});
await new Promise((ready) => proxy.listen(0, '127.0.0.1', ready));

const browser = await chromium.launch({
    executablePath: process.env.CHROMIUM || undefined,
    // Loopback goes through the proxy too, where it is refused.
    proxy: { server: `http://127.0.0.1:${proxy.address().port}`, bypass: '<-loopback>' },
    args: ['--force-webrtc-ip-handling-policy=disable_non_proxied_udp'],
});
const results = {};
for (const target of targets) {
    const result = { url: target.url, collected_at: new Date().toISOString(), pages: [], links: [], social: [] };
    results[target.type] = result;
    if (!target.url || !(await isPublic(target.url))) { result.error = 'no public website address'; continue; }
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, locale: 'en-US', serviceWorkers: 'block' });
    await context.route('**/*', async (route) => {
        const request = route.request();
        return request.method() === 'GET' && (await isPublic(request.url())) ? route.continue() : route.abort();
    });
    const page = await context.newPage();
    const open = async (url) => {
        const started = Date.now();
        const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });
        await page.waitForLoadState('load', { timeout: 15000 }).catch(() => {});
        const ms = Date.now() - started;
        await page.waitForTimeout(800);
        const data = await page.evaluate(() => {
            const anchors = [...document.querySelectorAll('a[href]')].map((a) => ({ href: a.href, text: (a.innerText || a.getAttribute('aria-label') || '').trim().slice(0, 80) }));
            const texts = [...document.querySelectorAll('p,li,a,span,td')].filter((el) => el.offsetParent && [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim().length > 2));
            return {
                title: document.title,
                text: (document.body?.innerText || '').replace(/\s+/g, ' ').slice(0, 6000),
                viewport_meta: /width\s*=\s*device-width/.test(document.querySelector('meta[name=viewport]')?.content || ''),
                overflow: document.documentElement.scrollWidth - window.innerWidth,
                small_text: texts.length ? texts.filter((el) => parseFloat(getComputedStyle(el).fontSize) < 12).length / texts.length : 0,
                menu: !!document.querySelector('nav, [class*=menu i], [aria-label*=menu i]'),
                forms: [...document.querySelectorAll('form')].filter((f) => f.querySelector('textarea, input[type=email], input[type=tel]')).length,
                anchors,
            };
        });
        return { status: response?.status() ?? 0, ms, url: page.url(), ...data };
    };
    try {
        const home = await open(target.url);
        Object.assign(result, { status: home.status, load_ms: home.ms, final_url: home.url, https: home.url.startsWith('https://'), viewport_meta: home.viewport_meta, overflow: home.overflow, small_text: home.small_text, menu: home.menu });
        const origin = new URL(home.url).host;
        const seen = new Set([home.url.split('#')[0]]);
        const wanted = home.anchors.filter((a) => { try { return new URL(a.href).host === origin; } catch { return false; } })
            .filter((a) => !seen.has(a.href.split('#')[0]) && !/\.(pdf|jpe?g|png|zip)$/i.test(a.href) && seen.add(a.href.split('#')[0]))
            .sort((a, b) => Number(/service|contact|about|menu|book|room|shop|treatment/i.test(b.href)) - Number(/service|contact|about|menu|book|room|shop|treatment/i.test(a.href)))
            .slice(0, 5);
        const all = [home];
        for (const link of wanted) {
            try {
                const next = await open(link.href);
                result.links.push({ url: link.href, status: next.status });
                if (next.status < 400) all.push(next);
            } catch { result.links.push({ url: link.href, status: 0 }); }
        }
        const anchors = all.flatMap((p) => p.anchors);
        result.pages = all.filter((p) => p.status < 400).map((p) => ({ url: p.url, title: p.title, text: p.text }));
        result.tel_links = [...new Set(anchors.filter((a) => a.href.startsWith('tel:')).map((a) => a.href.slice(4)))];
        result.mail_links = anchors.some((a) => a.href.startsWith('mailto:'));
        result.forms = all.reduce((n, p) => n + p.forms, 0);
        result.booking_links = [...new Set(anchors.filter((a) => BOOKING.test(a.text) && /^https?:/.test(a.href)).map((a) => a.href))].slice(0, 5);
        const social = [...new Set(anchors.map((a) => a.href).filter((h) => SOCIAL.test(h) && !/share|intent|sharer/i.test(h)))].slice(0, 6);
        for (const url of social) {
            const status = await context.request.get(url, { timeout: 15000, maxRedirects: 0 }).then((r) => r.status()).catch(() => 0);
            result.social.push({ url, status });
        }
    } catch (error) {
        result.error = String(error.message).split('\n')[0].slice(0, 200);
    }
    await context.close();
    console.error(target.type, result.error ?? `status=${result.status} pages=${result.pages.length} tel=${result.tel_links?.length} booking=${result.booking_links?.length} social=${result.social.length} overflow=${result.overflow} ms=${result.load_ms}`);
}
await browser.close();
proxy.closeAllConnections();
proxy.close();
fs.writeFileSync(output === '-' ? 1 : output, JSON.stringify(results, null, 1));
