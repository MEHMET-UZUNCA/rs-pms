#!/usr/bin/env node
// Tarayıcı duman testi (docs/15 §15.13): `npm run e2e`.
// Atılabilir bir SQLite veritabanı açar, E2eSeeder ile doldurur, uygulamayı PHP'nin yerleşik sunucusuyla başlatır ve tests/e2e/flows/*.mjs
// akışlarını sırayla Playwright (önceden kurulu chromium; kurulum adımı yok) ile çalıştırır. Gerçek kimlik bilgisi yoktur: test kullanıcısının
// şifresi E2E_PASSWORD'den gelir, yoksa her çalıştırmada rastgele üretilir. Canlı .env'e, canlı veritabanına ve config önbelleğine dokunmaz.
//
// Ortam değişkenleri: E2E_PORT (varsayılan 8765), E2E_PASSWORD, E2E_CSP_ENFORCE (varsayılan 1: sunucu CSP_ENFORCE=true ile, CSP uygulanır;
// 0: yalnız rapor kipi), E2E_HEADED=1 (pencere açık), E2E_ONLY=<akış adı parçası>,
// E2E_KEEP=1 (geçici klasörü silme), E2E_CHROMIUM=<chromium yolu>, E2E_SLOW_MS (her adımdan sonra bekleme).
import { spawn, spawnSync, execSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdtempSync, rmSync, writeFileSync, existsSync, readdirSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { randomBytes } from 'node:crypto';
import { createSmoke } from './lib/smoke.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const started = Date.now();

function loadPlaywright() {
    const req = createRequire(join(root, 'package.json'));
    try {
        return req('playwright');
    } catch {
        const globalRoot = execSync('npm root -g', { encoding: 'utf8' }).trim();
        return createRequire(join(globalRoot, 'noop.js'))('playwright');
    }
}

const { chromium } = loadPlaywright();
const port = Number(process.env.E2E_PORT || 8765);
const base = `http://127.0.0.1:${port}`;
const tmp = mkdtempSync(join(tmpdir(), 'rs-pms-e2e-'));
const password = process.env.E2E_PASSWORD || randomBytes(15).toString('base64url');
const env = {
    PATH: process.env.PATH, HOME: process.env.HOME, LANG: 'C.UTF-8',
    APP_ENV: 'local', APP_DEBUG: 'true', APP_URL: base, APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
    APP_CONFIG_CACHE: join(tmp, 'config.php'), APP_ROUTES_CACHE: join(tmp, 'routes.php'), APP_EVENTS_CACHE: join(tmp, 'events.php'),
    DB_CONNECTION: 'sqlite', DB_DATABASE: join(tmp, 'e2e.sqlite'), DB_FOREIGN_KEYS: 'true',
    // 4 işçi tek SQLite dosyasına yazar: DEFERRED işlem okurken yazmaya geçemez ("database is locked", bekleme de işe yaramaz); IMMEDIATE sırayı baştan alır
    DB_TRANSACTION_MODE: 'IMMEDIATE', DB_BUSY_TIMEOUT: '10000',
    CACHE_STORE: 'database', SESSION_DRIVER: 'database', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array', BROADCAST_CONNECTION: 'log',
    LOG_CHANNEL: 'stderr', LOG_LEVEL: 'error', BACKUP_PATH: join(tmp, 'backups'),
    E2E_PASSWORD: password, PHP_CLI_SERVER_WORKERS: '4',
    // CSP canlıda uygulanmadan önceki kapı: varsayılan olarak uygulanır (ihlal tarayıcıda engellenir, konsola düşer → adım kırılır)
    CSP_ENFORCE: (process.env.E2E_CSP_ENFORCE ?? '1') === '0' ? 'false' : 'true',
};
writeFileSync(env.DB_DATABASE, '');

let server = null;
const cleanup = () => {
    if (server && server.exitCode === null) {
        try {
            process.kill(-server.pid, 'SIGTERM');   // süreç grubu: PHP_CLI_SERVER_WORKERS işçileri de
        } catch {
            server.kill('SIGTERM');
        }
    }
    if (!process.env.E2E_KEEP) {
        rmSync(tmp, { recursive: true, force: true });
    }
};
process.on('SIGINT', () => { cleanup(); process.exit(130); });

function run(cmd, args, label) {
    const t = Date.now();
    const r = spawnSync(cmd, args, { cwd: root, env, encoding: 'utf8' });
    if (r.status !== 0) {
        console.error(`${label} başarısız:\n${r.stdout}\n${r.stderr}`);
        cleanup();
        process.exit(1);
    }
    console.log(`· ${label} (${((Date.now() - t) / 1000).toFixed(1)} sn)`);
}

async function waitForServer() {
    let last = '';
    for (let i = 0; i < 150; i++) {
        try {
            const r = await fetch(base + '/login');
            if (r.status === 200) {
                return;
            }
            last = 'HTTP ' + r.status;
        } catch (e) {
            last = e.cause?.code || e.message;
        }
        await new Promise((ok) => setTimeout(ok, 100));
    }
    console.error(serverLog.split('\n').slice(-25).join('\n'));
    cleanup();
    throw new Error(`Sunucu açılmadı: ${base} (${last})`);
}

// Ekran dosyaları yoksa ya da resources/ (css, js, görünümler: Tailwind sınıfları) derlemeden yeniyse derlenir
const manifest = join(root, 'public', 'build', 'manifest.json');
const newest = (dir) => readdirSync(dir, { withFileTypes: true }).reduce((m, e) => Math.max(m, e.isDirectory() ? newest(join(dir, e.name)) : statSync(join(dir, e.name)).mtimeMs), 0);
if (!existsSync(manifest) || ['css', 'js', 'views'].some((d) => newest(join(root, 'resources', d)) > statSync(manifest).mtimeMs)) {
    run('npm', ['run', 'build'], 'Ekran dosyaları (npm run build)');
}
run('php', ['artisan', 'migrate:fresh', '--seed', '--seeder=Database\\Seeders\\E2eSeeder', '--force'], 'Veritabanı ve E2E verisi');

try {
    await fetch(base + '/login');
    console.error(`${base} kullanımda (başka bir sunucu çalışıyor). E2E_PORT ile başka bir port verin.`);
    cleanup();
    process.exit(1);
} catch { /* port boş */ }
// Laravel'in sunucu yönlendiricisi public klasöründen çalışır (artisan serve gibi; .env'deki değerler buradaki ortamı ezmez)
server = spawn('php', ['-S', `127.0.0.1:${port}`, join(root, 'vendor', 'laravel', 'framework', 'src', 'Illuminate', 'Foundation', 'resources', 'server.php')],
    { cwd: join(root, 'public'), env, stdio: ['ignore', 'ignore', 'pipe'], detached: true });
let serverLog = '';
// Erişim satırları (Accepted / Closing / [200] …) atılır; PHP uyarıları ve uygulama günlüğü (LOG_CHANNEL=stderr) kalır
server.stderr.on('data', (d) => {
    const keep = String(d).split('\n').filter((l) => l.trim() && !/ (Accepted|Closing|Failed to poll event)$| \[[1-4]\d\d\]: /.test(l));
    serverLog = (serverLog + keep.join('\n') + (keep.length ? '\n' : '')).slice(-20000);
});
await waitForServer();

const browser = await chromium.launch({ headless: !process.env.E2E_HEADED, executablePath: process.env.E2E_CHROMIUM || undefined });
const smoke = createSmoke({ browser, base, user: 'E2E', password, slowMs: Number(process.env.E2E_SLOW_MS || 0) });

const flowsDir = join(root, 'tests', 'e2e', 'flows');
const only = process.env.E2E_ONLY || '';
let failed = 0;
try {
    await smoke.open();
    for (const file of readdirSync(flowsDir).filter((f) => f.endsWith('.mjs')).sort()) {
        const flow = (await import(pathToFileURL(join(flowsDir, file)).href)).default;
        for (const [name, fn] of Object.entries(flow)) {
            if (only && !file.startsWith('01-') && !only.split(',').some((x) => `${file} ${name}`.includes(x))) {   // giriş her zaman; virgülle birden çok
                continue;
            }
            failed += (await smoke.step(`${file.replace(/\.mjs$/, '')} › ${name}`, fn)) ? 0 : 1;
        }
    }
} finally {
    await browser.close();
    if (failed) {
        console.error('\nSunucu çıktısı ve günlük (son satırlar):\n' + [...serverLog.split('\n').filter((l) => /\.(ERROR|CRITICAL|EMERGENCY):/.test(l)).map((l) => l.slice(0, 1000)), ...serverLog.split('\n').slice(-5)].join('\n'));
    }
    cleanup();
}
const secs = ((Date.now() - started) / 1000).toFixed(0);
console.log(`\n${smoke.passed} adım geçti, ${failed} adım başarısız, ${smoke.pages.size} farklı sayfa (${secs} sn; CSP ${env.CSP_ENFORCE === 'true' ? 'uygulanıyor' : 'yalnız rapor'}).`);
process.exit(failed ? 1 : 0);
