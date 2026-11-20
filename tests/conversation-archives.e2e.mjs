import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';
import { extname, resolve, sep } from 'node:path';
import process from 'node:process';

const { chromium } = createRequire(import.meta.url)('playwright');
const root = resolve('public');
const manifest = JSON.parse(
    await readFile(resolve(root, 'build/manifest.json'), 'utf8'),
);
const server = createServer(async (req, res) => {
    const path = new URL(req.url, 'http://localhost').pathname;

    if (path.startsWith('/app/')) {
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="id"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/build/${manifest['resources/css/app.css'].file}"><div id="app"></div><script type="module" src="/build/${manifest['resources/js/spa/main.tsx'].file}"></script></html>`,
        );

        return;
    }

    const target = resolve(root, '.' + path);

    if (!target.startsWith(root + sep)) {
        res.writeHead(403).end();

        return;
    }

    try {
        res.setHeader(
            'Content-Type',
            {
                '.js': 'text/javascript',
                '.css': 'text/css',
                '.woff2': 'font/woff2',
            }[extname(target)] ?? 'application/octet-stream',
        );
        res.end(await readFile(target));
    } catch {
        res.writeHead(404).end();
    }
});
await new Promise((done) => server.listen(0, '127.0.0.1', done));
const origin = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({
    headless: true,
    channel: process.env.PLAYWRIGHT_CHANNEL || 'msedge',
});
await mkdir('output/playwright', { recursive: true });

try {
    for (const width of [375, 1280]) {
        const context = await browser.newContext({
            viewport: { width, height: 900 },
            serviceWorkers: 'block',
        });
        await context.routeWebSocket('**/*', (socket) => socket.close());
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        let archive = null;
        let submission = null;
        await page.route('**/*', (route) =>
            new URL(route.request().url()).origin === origin
                ? route.continue()
                : route.abort(),
        );
        await page.route('**/archive-fixture.zip', (route) =>
            route.fulfill({
                contentType: 'application/zip',
                headers: {
                    'Content-Disposition':
                        'attachment; filename="Arsip_Percakapan.zip"',
                },
                body: 'R2 ZIP fixture',
            }),
        );
        await page.route('**/api/**', async (route) => {
            const path = new URL(route.request().url()).pathname;
            const json = (body, status = 200) =>
                route.fulfill({
                    status,
                    contentType: 'application/json',
                    body: JSON.stringify(body),
                });

            if (path === '/api/auth/refresh') {
                return json({ access_token: 'archive-test-access' });
            }

            if (path === '/api/push/config') {
                return json({ enabled: false });
            }

            if (path.endsWith('/download')) {
                assert.equal(
                    route.request().headers().authorization,
                    'Bearer archive-test-access',
                );

                if (width === 1280) {
                    return json({ url: origin + '/archive-fixture.zip' });
                }
                return route.fulfill({
                    contentType: 'application/zip',
                    body: 'ZIP browser fixture',
                });
            }

            if (path.includes('/conversation-archives/attachments/')) {
                return json({
                    file_name: 'foto.jpg',
                    url: 'https://example.invalid/foto.jpg',
                });
            }

            if (path === '/api/spv/conversation-archives') {
                if (route.request().method() === 'POST') {
                    submission = route.request().postDataJSON();
                    archive = {
                        id: 'archive-demo',
                        period: submission.period,
                        email: submission.email,
                        status: 'pending',
                        email_status: 'pending',
                        message_count: 0,
                        size_bytes: 0,
                        start_at: '2025-12-31T17:00:00Z',
                        until_at: '2026-11-19T03:00:00Z',
                        created_at: '2026-11-19T03:00:00Z',
                        expires_at: null,
                        filename: 'Arsip_Percakapan.zip',
                    };

                    return json({ data: archive }, 202);
                }

                return json({
                    data: archive ? [archive] : [],
                    meta: { page: 1, last_page: 1 },
                });
            }

            errors.push(`Unexpected API ${path}`);

            return json({ data: [] });
        });
        await page.addInitScript(() => {
            localStorage.setItem(
                'helpdesk_user',
                JSON.stringify({
                    id: 'spv-demo',
                    name: 'Supervisor Demo',
                    role: 'spv',
                }),
            );
            localStorage.setItem(
                'helpdesk_refresh_token',
                'archive-test-refresh',
            );
        });
        await page.goto(origin + '/app/spv/archives');
        await page.getByText('Belum ada permintaan arsip.').waitFor();
        await page.getByLabel('Tahun ini', { exact: true }).check();
        await page
            .getByLabel('Email pemberitahuan (wajib)')
            .fill('supervisor@example.test');
        await page
            .getByRole('button', { name: 'Buat arsip percakapan' })
            .click();
        await page.getByText('Menunggu proses', { exact: true }).waitFor();
        assert.deepEqual(submission, {
            period: 'year',
            email: 'supervisor@example.test',
        });
        archive.status = 'ready';
        archive.email_status = 'failed';
        archive.message_count = 6093;
        archive.size_bytes = 2097152;
        archive.expires_at = '2026-11-26T03:00:00Z';
        await page
            .getByRole('button', { name: 'Muat ulang', exact: true })
            .click();
        await page
            .getByText(
                'Email pemberitahuan gagal dikirim. Arsip tetap bisa diunduh di sini.',
            )
            .waitFor();
        const event = page.waitForEvent('download');
        await page
            .getByRole('button', { name: 'Unduh Arsip_Percakapan.zip' })
            .click();
        const download = await event;
        assert.equal(download.suggestedFilename(), 'Arsip_Percakapan.zip');
        assert.equal(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
            true,
        );
        await page.evaluate(() => window.scrollTo(0, 0));
        await page.screenshot({
            path: `output/playwright/conversation-archives-${width}.png`,
            fullPage: true,
        });
        await page.reload();
        await page.getByText('Siap diunduh', { exact: true }).waitFor();
        archive.status = 'expired';
        await page
            .getByRole('button', { name: 'Muat ulang', exact: true })
            .click();
        await page
            .getByText(
                'Masa unduh sudah berakhir. Anda dapat membuat arsip baru.',
            )
            .waitFor();
        assert.equal(
            await page
                .getByRole('button', { name: 'Unduh Arsip_Percakapan.zip' })
                .count(),
            0,
        );
        await page.goto(
            origin + '/app/spv/archives/attachments/attachment-demo',
        );
        await page.getByRole('link', { name: 'Buka lampiran' }).waitFor();
        assert.equal(
            await page
                .getByRole('link', { name: 'Buka lampiran' })
                .getAttribute('href'),
            'https://example.invalid/foto.jpg',
        );
        assert.deepEqual(errors, []);
        await context.close();
    }

    const context = await browser.newContext({ serviceWorkers: 'block' });
    const page = await context.newPage();
    await context.routeWebSocket('**/*', (socket) => socket.close());
    await page.route('**/*', (route) =>
        new URL(route.request().url()).origin === origin
            ? route.continue()
            : route.abort(),
    );
    await page.route('**/api/**', (route) => {
        const path = new URL(route.request().url()).pathname;
        const json = (body) =>
            route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify(body),
            });

        if (path.endsWith('/auth/login')) {
            return json({
                access_token: 'login-test',
                refresh_token: 'refresh-test',
                user: { id: 'spv', name: 'SPV', role: 'spv' },
            });
        }

        if (path.includes('/attachments/')) {
            return json({
                file_name: 'foto.jpg',
                url: 'https://example.invalid/foto.jpg',
            });
        }

        return json({ enabled: false });
    });
    await page.goto(origin + '/app/spv/archives/attachments/attachment-demo');
    await page
        .getByRole('heading', { name: 'Selamat Datang', exact: true })
        .waitFor();
    await page.getByLabel('Nomor HP').fill('081200000000');
    await page.getByLabel('Password', { exact: true }).fill('test-password');
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await page.getByRole('heading', { name: 'Lampiran Arsip' }).waitFor();
    assert.equal(
        new URL(page.url()).pathname,
        '/app/spv/archives/attachments/attachment-demo',
    );
    await context.close();
    process.stdout.write(
        'Arsip: desktop, mobile, unduh, refresh, kedaluwarsa, lampiran, dan login lulus.\n',
    );
} finally {
    await browser.close();
    server.close();
}
