#!/usr/bin/env node
// Read-only website observations for the profile assessment: GET requests only, public hosts only,
// no clicks, form submissions or bookings. Usage: node scripts/collect-website-observations.mjs targets.json out.json
import fs from 'node:fs';
import dns from 'node:dns/promises';
import net from 'node:net';
import { chromium } from 'playwright';

const [, , input, output] = process.argv;
const targets = JSON.parse(fs.readFileSync(input, 'utf8'));
const PRIVATE = /^(10\.|127\.|0\.|169\.254\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|::1$|f[cd]|fe80|::ffff:)/i;
const SOCIAL = /^https?:\/\/(www\.)?(facebook\.com|instagram\.com|x\.com|twitter\.com|linkedin\.com|youtube\.com|tiktok\.com|pinterest\.com)\//i;
const BOOKING = /\b(book|reserve|reservation|appointment|schedule|order online|order now|get a quote|free estimate|request (a )?(quote|estimate|service))\b/i;

const hosts = new Map();
async function isPublic(url) {
    let parsed;
    try { parsed = new URL(url); } catch { return false; }
    if (!['http:', 'https:'].includes(parsed.protocol)) return false;
    const host = parsed.hostname.replace(/^\[|\]$/g, '');
    if (!hosts.has(host)) {
        hosts.set(host, (async () => {
            const addresses = net.isIP(host) ? [host] : (await dns.lookup(host, { all: true })).map((a) => a.address);
            return addresses.length > 0 && addresses.every((a) => !PRIVATE.test(a));
        })().catch(() => false));
    }
    return hosts.get(host);
}

const browser = await chromium.launch();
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
    console.log(target.type, result.error ?? `status=${result.status} pages=${result.pages.length} tel=${result.tel_links?.length} booking=${result.booking_links?.length} social=${result.social.length} overflow=${result.overflow} ms=${result.load_ms}`);
}
await browser.close();
fs.writeFileSync(output, JSON.stringify(results, null, 1));
