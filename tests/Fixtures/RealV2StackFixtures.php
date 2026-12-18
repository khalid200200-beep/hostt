<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use InvalidArgumentException;

/**
 * Generates real, self-contained, buildable & runnable application ZIP archives
 * across all 14 DeployPilot V2 technologies + Full-Stack Multi-Service monorepo.
 * Zero placeholder mocks: every project compiles and runs inside real Docker containers.
 */
class RealV2StackFixtures
{
    /**
     * @return array<int, string>
     */
    public static function allFourteenStacks(): array
    {
        return [
            'html-static',
            'react-vite',
            'vuejs',
            'angular',
            'nextjs',
            'node-express',
            'laravel-mysql',
            'wordpress',
            'python-fastapi',
            'python-django',
            'go-http',
            'aspnet-core',
            'java-spring',
            'custom-dockerfile',
        ];
    }

    /**
     * Build a real ZIP archive for any of the 14 stacks in variant 'v1', 'v2', or 'broken'.
     */
    public static function buildStackZip(string $stack, string $variant = 'v1'): string
    {
        $files = match ($stack) {
            'html-static' => self::htmlStaticFiles($variant),
            'react-vite' => self::reactViteFiles($variant),
            'vuejs' => self::vuejsFiles($variant),
            'angular' => self::angularFiles($variant),
            'nextjs' => self::nextjsFiles($variant),
            'node-express' => self::nodeExpressPgFiles($variant),
            'laravel-mysql' => self::laravelMysqlFiles($variant),
            'wordpress' => self::wordpressMysqlFiles($variant),
            'python-fastapi' => self::pythonFastApiFiles($variant),
            'python-django' => self::pythonDjangoFiles($variant),
            'go-http' => self::goHttpFiles($variant),
            'aspnet-core' => self::aspnetCoreFiles($variant),
            'java-spring' => self::javaSpringFiles($variant),
            'custom-dockerfile' => self::customDockerfileFiles($variant),
            default => throw new InvalidArgumentException("Unknown V2 stack fixture: {$stack}"),
        };

        return FixtureArchiveBuilder::createZipFromMap($files);
    }

    /**
     * Build a real Full-Stack Multi-Service Monorepo archive containing:
     * - frontend (Node/Express UI + reverse BFF calling internal DNS api:4000 and websocket:4001)
     * - api (Node/Express REST API connected to PostgreSQL + MongoDB + Redis + Persistent Volume /app/storage/shared)
     * - websocket (Node WebSocket & HTTP service on port 4001)
     * - worker (Background queue processor writing heartbeat proofs into Redis)
     * - scheduler (Background periodic cron writing tick proofs into Redis)
     */
    public static function buildFullStackMultiServiceZip(string $variant = 'v1'): string
    {
        $manifest = [
            'schema_version' => 2,
            'framework' => 'node-express',
            'runtime' => 'node-22',
            'root_dir' => 'frontend',
            'port' => 3000,
            'health_path' => '/health',
            'build_profile' => 'node-lockfile',
            'start_profile' => 'npm-start',
            'services' => [
                ['type' => 'postgresql', 'name' => 'pgmain'],
                ['type' => 'mongodb', 'name' => 'mongodocs'],
                ['type' => 'redis', 'name' => 'rediscache'],
            ],
            'required_env' => ['DATABASE_URL', 'MONGODB_URI', 'REDIS_URL'],
            'persistent_paths' => ['/app/storage/shared'],
            'components' => [
                [
                    'name' => 'frontend',
                    'role' => 'frontend',
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'root_dir' => 'frontend',
                    'port' => 3000,
                    'health_path' => '/health',
                    'build_profile' => 'node-lockfile',
                    'start_profile' => 'npm-start',
                    'ram_limit_mb' => 256,
                ],
                [
                    'name' => 'api',
                    'role' => 'api',
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'root_dir' => 'api',
                    'port' => 4000,
                    'health_path' => '/health',
                    'build_profile' => 'node-lockfile',
                    'start_profile' => 'npm-start',
                    'ram_limit_mb' => 256,
                ],
                [
                    'name' => 'websocket',
                    'role' => 'websocket',
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'root_dir' => 'websocket',
                    'port' => 4001,
                    'health_path' => '/health',
                    'build_profile' => 'node-lockfile',
                    'start_profile' => 'node-websocket',
                    'ram_limit_mb' => 192,
                ],
                [
                    'name' => 'worker',
                    'role' => 'worker',
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'root_dir' => 'worker',
                    'port' => null,
                    'health_path' => null,
                    'build_profile' => 'node-lockfile',
                    'start_profile' => 'node-worker',
                    'ram_limit_mb' => 192,
                ],
                [
                    'name' => 'scheduler',
                    'role' => 'scheduler',
                    'framework' => 'node-express',
                    'runtime' => 'node-22',
                    'root_dir' => 'scheduler',
                    'port' => null,
                    'health_path' => null,
                    'build_profile' => 'node-lockfile',
                    'start_profile' => 'node-scheduler',
                    'ram_limit_mb' => 192,
                ],
            ],
        ];

        $files = [
            'deploypilot.json' => json_encode($manifest, JSON_PRETTY_PRINT),
            'frontend/package.json' => json_encode([
                'name' => 'dp-fullstack-frontend',
                'version' => '1.0.0',
                'dependencies' => ['express' => '^4.21.1'],
                'scripts' => ['start' => 'node server.js'],
            ], JSON_PRETTY_PRINT),
            'frontend/server.js' => <<<JS
const express = require('express');
const app = express();
const PORT = Number(process.env.PORT || 3000);
const VERSION = '{$variant}';

app.get('/health', (_req, res) => {
  res.json({ ok: true, role: 'frontend', version: VERSION });
});

app.get('/topology', async (_req, res) => {
  try {
    const apiRes = await fetch('http://api:4000/verify-all');
    const apiJson = await apiRes.json();
    const wsRes = await fetch('http://websocket:4001/health');
    const wsJson = await wsRes.json();
    res.json({
      ok: apiJson.ok && wsJson.ok,
      version: VERSION,
      frontend: 'online',
      api: apiJson,
      websocket: wsJson
    });
  } catch (err) {
    res.status(502).json({ ok: false, error: String(err.message || err) });
  }
});

app.listen(PORT, '0.0.0.0');
JS,
            'api/package.json' => json_encode([
                'name' => 'dp-fullstack-api',
                'version' => '1.0.0',
                'dependencies' => [
                    'express' => '^4.21.1',
                    'pg' => '^8.13.1',
                    'mongodb' => '^6.10.0',
                    'redis' => '^4.7.0',
                ],
                'scripts' => ['start' => 'node server.js'],
            ], JSON_PRETTY_PRINT),
            'api/server.js' => <<<JS
const express = require('express');
const fs = require('fs');
const path = require('path');
const { Pool } = require('pg');
const { MongoClient } = require('mongodb');
const { createClient } = require('redis');

const app = express();
const PORT = Number(process.env.PORT || 4000);
const pgPool = new Pool({ connectionString: process.env.DATABASE_URL });
const storageFile = '/app/storage/shared/marker.txt';

app.get('/health', async (_req, res) => {
  try {
    await pgPool.query('SELECT 1');
    res.json({ ok: true, role: 'api' });
  } catch (e) {
    res.status(500).json({ ok: false, error: e.message });
  }
});

app.get('/verify-all', async (_req, res) => {
  let mongo;
  let redis;
  try {
    await pgPool.query('CREATE TABLE IF NOT EXISTS events (id SERIAL PRIMARY KEY, tag TEXT)');
    await pgPool.query('INSERT INTO events (tag) VALUES ($1)', ['{$variant}']);
    const pgCount = Number((await pgPool.query('SELECT COUNT(*) AS c FROM events')).rows[0].c);

    mongo = new MongoClient(process.env.MONGODB_URI);
    await mongo.connect();
    const col = mongo.db().collection('docs');
    await col.insertOne({ tag: '{$variant}', ts: Date.now() });
    const mongoCount = await col.countDocuments();

    redis = createClient({ url: process.env.REDIS_URL });
    await redis.connect();
    await redis.incr('api:hits');
    const workerBeat = await redis.get('worker:heartbeat');
    const schedulerTick = await redis.get('scheduler:tick');

    fs.mkdirSync(path.dirname(storageFile), { recursive: true });
    const prev = fs.existsSync(storageFile) ? fs.readFileSync(storageFile, 'utf8').trim() : '';
    const updated = prev ? (prev + ',{$variant}') : '{$variant}';
    fs.writeFileSync(storageFile, updated, 'utf8');

    res.json({
      ok: true,
      pg_rows: pgCount,
      mongo_docs: mongoCount,
      worker_heartbeat: workerBeat,
      scheduler_tick: schedulerTick,
      persistent_storage: updated
    });
  } catch (e) {
    res.status(500).json({ ok: false, error: e.message });
  } finally {
    if (mongo) await mongo.close().catch(() => {});
    if (redis) await redis.disconnect().catch(() => {});
  }
});

app.listen(PORT, '0.0.0.0');
JS,
            'websocket/package.json' => json_encode([
                'name' => 'dp-fullstack-ws',
                'version' => '1.0.0',
                'dependencies' => ['ws' => '^8.18.0'],
                'scripts' => ['start' => 'node ws-server.js'],
            ], JSON_PRETTY_PRINT),
            'websocket/ws-server.js' => <<<'JS'
const http = require('http');
const { WebSocketServer } = require('ws');
const PORT = Number(process.env.PORT || 4001);

const server = http.createServer((req, res) => {
  if (req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ ok: true, role: 'websocket', protocol: 'ws' }));
    return;
  }
  res.writeHead(404);
  res.end();
});

const wss = new WebSocketServer({ server });
wss.on('connection', (socket) => {
  socket.send(JSON.stringify({ event: 'connected', service: 'deploypilot-ws' }));
  socket.on('message', (msg) => socket.send(`echo:${msg}`));
});

server.listen(PORT, '0.0.0.0');
JS,
            'worker/package.json' => json_encode([
                'name' => 'dp-fullstack-worker',
                'version' => '1.0.0',
                'dependencies' => ['redis' => '^4.7.0'],
                'scripts' => ['start' => 'node worker.js'],
            ], JSON_PRETTY_PRINT),
            'worker/worker.js' => <<<'JS'
const { createClient } = require('redis');
async function main() {
  const client = createClient({ url: process.env.REDIS_URL });
  await client.connect();
  const beat = async () => {
    await client.set('worker:heartbeat', `alive:${Date.now()}`);
  };
  await beat();
  setInterval(() => { beat().catch(() => {}); }, 1000);
}
main().catch((err) => { console.error(err); process.exit(1); });
JS,
            'scheduler/package.json' => json_encode([
                'name' => 'dp-fullstack-scheduler',
                'version' => '1.0.0',
                'dependencies' => ['redis' => '^4.7.0'],
                'scripts' => ['start' => 'node scheduler.js'],
            ], JSON_PRETTY_PRINT),
            'scheduler/scheduler.js' => <<<'JS'
const { createClient } = require('redis');
async function main() {
  const client = createClient({ url: process.env.REDIS_URL });
  await client.connect();
  const tick = async () => {
    await client.set('scheduler:tick', `scheduled:${Date.now()}`);
  };
  await tick();
  setInterval(() => { tick().catch(() => {}); }, 1000);
}
main().catch((err) => { console.error(err); process.exit(1); });
JS,
        ];

        return FixtureArchiveBuilder::createZipFromMap($files);
    }

    /**
     * @return array<string, string>
     */
    private static function htmlStaticFiles(string $variant): array
    {
        if ($variant === 'broken') {
            return [
                'index.html' => '<h1>Broken Static Release</h1>',
                'deploypilot.json' => json_encode([
                    'schema_version' => 2,
                    'framework' => 'html-static',
                    'runtime' => 'nginx-static-1.27',
                    'port' => 8080,
                    'health_path' => '/nonexistent-broken-health-probe',
                    'build_profile' => 'static-copy',
                    'start_profile' => 'nginx-unprivileged',
                ]),
            ];
        }

        return [
            'index.html' => "<!doctype html><html lang=\"ar\" dir=\"rtl\"><head><meta charset=\"utf-8\"><title>DeployPilot Static {$variant}</title><link rel=\"stylesheet\" href=\"/style.css\"></head><body><main data-stack=\"html-static\" data-version=\"{$variant}\"><h1>DeployPilot HTML Static {$variant}</h1></main><script src=\"/app.js\"></script></body></html>",
            'style.css' => 'body { font-family: system-ui, sans-serif; margin: 2rem; }',
            'app.js' => "window.__DP_VERSION__ = '{$variant}';",
            'api.json' => json_encode(['stack' => 'html-static', 'version' => $variant, 'ok' => true]),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function reactViteFiles(string $variant): array
    {
        $jsxBody = $variant === 'broken'
            ? "export default function App() { const syntaxErr = ; return <div>Broken</div>; }\n"
            : "import React from 'react';\nexport default function App() {\n  return <main data-stack=\"react-vite\"><h1>React Vite Release {$variant}</h1></main>;\n}\n";

        return [
            'package.json' => json_encode([
                'name' => 'dp-react-vite',
                'private' => true,
                'version' => '1.0.0',
                'type' => 'module',
                'scripts' => ['build' => 'vite build'],
                'dependencies' => [
                    'react' => '^18.3.1',
                    'react-dom' => '^18.3.1',
                ],
                'devDependencies' => [
                    'vite' => '^5.4.10',
                    '@vitejs/plugin-react' => '^4.3.3',
                ],
            ], JSON_PRETTY_PRINT),
            'vite.config.js' => "import { defineConfig } from 'vite';\nimport react from '@vitejs/plugin-react';\nexport default defineConfig({ plugins: [react()] });\n",
            'index.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><title>React Vite {$variant}</title></head><body><div id=\"root\" data-version=\"{$variant}\"></div><script type=\"module\" src=\"/src/main.jsx\"></script></body></html>",
            'public/meta.json' => json_encode(['stack' => 'react-vite', 'version' => $variant, 'ok' => true]),
            'src/main.jsx' => "import React from 'react';\nimport { createRoot } from 'react-dom/client';\nimport App from './App.jsx';\ncreateRoot(document.getElementById('root')).render(<App />);\n",
            'src/App.jsx' => $jsxBody,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function vuejsFiles(string $variant): array
    {
        $vueSfc = $variant === 'broken'
            ? "<template><div>Broken</div></template>\n<script setup>\nconst broken = ;\n</script>\n"
            : "<template><main data-stack=\"vuejs\"><h1>Vue 3 SPA Release {{ version }}</h1></main></template>\n<script setup>\nconst version = '{$variant}';\n</script>\n";

        return [
            'package.json' => json_encode([
                'name' => 'dp-vue-spa',
                'private' => true,
                'version' => '1.0.0',
                'type' => 'module',
                'scripts' => ['build' => 'vite build'],
                'dependencies' => [
                    'vue' => '^3.5.12',
                ],
                'devDependencies' => [
                    'vite' => '^5.4.10',
                    '@vitejs/plugin-vue' => '^5.1.4',
                ],
            ], JSON_PRETTY_PRINT),
            'vite.config.js' => "import { defineConfig } from 'vite';\nimport vue from '@vitejs/plugin-vue';\nexport default defineConfig({ plugins: [vue()] });\n",
            'index.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><title>VueJS {$variant}</title></head><body><div id=\"app\" data-version=\"{$variant}\"></div><script type=\"module\" src=\"/src/main.js\"></script></body></html>",
            'public/meta.json' => json_encode(['stack' => 'vuejs', 'version' => $variant, 'ok' => true]),
            'src/main.js' => "import { createApp } from 'vue';\nimport App from './App.vue';\ncreateApp(App).mount('#app');\n",
            'src/App.vue' => $vueSfc,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function angularFiles(string $variant): array
    {
        $mainTs = $variant === 'broken'
            ? "import { bootstrapApplication } from '@angular/platform-browser';\nconst broken: number = 'not-a-number-compile-err';\nbootstrapApplication();\n"
            : <<<TS
import 'zone.js';
import { Component } from '@angular/core';
import { bootstrapApplication } from '@angular/platform-browser';

@Component({
  selector: 'app-root',
  standalone: true,
  template: `<main data-stack="angular"><h1>Angular 18 Release {$variant}</h1></main>`
})
export class AppComponent {}

bootstrapApplication(AppComponent).catch((err) => console.error(err));
TS;

        return [
            'package.json' => json_encode([
                'name' => 'dp-angular-app',
                'version' => '1.0.0',
                'private' => true,
                'scripts' => [
                    'build' => 'ng build --configuration production',
                ],
                'dependencies' => [
                    '@angular/common' => '^18.2.0',
                    '@angular/compiler' => '^18.2.0',
                    '@angular/core' => '^18.2.0',
                    '@angular/platform-browser' => '^18.2.0',
                    'rxjs' => '~7.8.0',
                    'tslib' => '^2.6.0',
                    'zone.js' => '~0.14.10',
                ],
                'devDependencies' => [
                    '@angular-devkit/build-angular' => '^18.2.0',
                    '@angular/cli' => '^18.2.0',
                    '@angular/compiler-cli' => '^18.2.0',
                    'typescript' => '~5.5.4',
                ],
            ], JSON_PRETTY_PRINT),
            'angular.json' => json_encode([
                '$schema' => './node_modules/@angular/cli/lib/config/schema.json',
                'version' => 1,
                'cli' => ['analytics' => false],
                'projects' => [
                    'dp-ng' => [
                        'projectType' => 'application',
                        'root' => '',
                        'sourceRoot' => 'src',
                        'architect' => [
                            'build' => [
                                'builder' => '@angular-devkit/build-angular:application',
                                'options' => [
                                    'outputPath' => 'dist/dp-ng',
                                    'index' => 'src/index.html',
                                    'browser' => 'src/main.ts',
                                    'tsConfig' => 'tsconfig.app.json',
                                    'assets' => [['glob' => '**/*', 'input' => 'public']],
                                ],
                                'configurations' => [
                                    'production' => ['outputHashing' => 'all'],
                                ],
                            ],
                        ],
                    ],
                ],
            ], JSON_PRETTY_PRINT),
            'tsconfig.json' => json_encode([
                'compilerOptions' => [
                    'target' => 'ES2022',
                    'module' => 'ES2022',
                    'moduleResolution' => 'bundler',
                    'experimentalDecorators' => true,
                    'skipLibCheck' => true,
                    'strict' => true,
                    'lib' => ['ES2022', 'dom'],
                ],
            ], JSON_PRETTY_PRINT),
            'tsconfig.app.json' => json_encode([
                'extends' => './tsconfig.json',
                'files' => ['src/main.ts'],
            ], JSON_PRETTY_PRINT),
            'src/index.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><title>Angular {$variant}</title><base href=\"/\"></head><body><app-root data-version=\"{$variant}\"></app-root></body></html>",
            'public/meta.json' => json_encode(['stack' => 'angular', 'version' => $variant, 'ok' => true]),
            'src/main.ts' => $mainTs,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function nextjsFiles(string $variant): array
    {
        $pageJs = $variant === 'broken'
            ? "export const dynamic = 'force-dynamic';\nexport default function Page() { throw new Error('Intentional Next.js SSR failure in broken release'); }\n"
            : <<<JS
export const dynamic = 'force-dynamic';

export default function HomePage() {
  const renderedAt = new Date().toISOString();
  return (
    <main data-stack="nextjs" data-version="{$variant}">
      <h1>Next.js SSR Release {$variant}</h1>
      <p>Server Rendered At: {renderedAt}</p>
    </main>
  );
}
JS;

        return [
            'package.json' => json_encode([
                'name' => 'dp-nextjs-ssr',
                'version' => '1.0.0',
                'private' => true,
                'scripts' => [
                    'build' => 'next build',
                    'start' => 'next start',
                ],
                'dependencies' => [
                    'next' => '14.2.15',
                    'react' => '18.3.1',
                    'react-dom' => '18.3.1',
                ],
            ], JSON_PRETTY_PRINT),
            'next.config.mjs' => "/** @type {import('next').NextConfig} */\nconst nextConfig = { reactStrictMode: true };\nexport default nextConfig;\n",
            'app/layout.js' => "export default function RootLayout({ children }) { return (<html lang=\"en\"><body>{children}</body></html>); }\n",
            'app/page.js' => $pageJs,
            'app/api/meta/route.js' => "import { NextResponse } from 'next/server';\nexport const dynamic = 'force-dynamic';\nexport async function GET() { return NextResponse.json({ ok: true, stack: 'nextjs', ssr: true, version: '{$variant}' }); }\n",
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function nodeExpressPgFiles(string $variant): array
    {
        $healthHandler = $variant === 'broken'
            ? "app.get('/health', (_req, res) => res.status(503).json({ ok: false, version: 'broken' }));"
            : <<<JS
app.get('/health', async (_req, res) => {
  try {
    await pool.query('SELECT 1');
    res.json({ ok: true, stack: 'node-express', version: '{$variant}', db: 'postgresql' });
  } catch (e) {
    res.status(500).json({ ok: false, error: e.message });
  }
});
JS;

        return [
            'package.json' => json_encode([
                'name' => 'dp-node-express-pg',
                'version' => '1.0.0',
                'private' => true,
                'scripts' => ['start' => 'node server.js'],
                'dependencies' => [
                    'express' => '^4.21.1',
                    'pg' => '^8.13.1',
                ],
            ], JSON_PRETTY_PRINT),
            '.env.example' => "DATABASE_URL=\n",
            'server.js' => <<<JS
const express = require('express');
const { Pool } = require('pg');

const app = express();
app.use(express.json());

const PORT = Number(process.env.PORT || 3000);
const pool = new Pool({ connectionString: process.env.DATABASE_URL });

async function initSchema() {
  await pool.query('CREATE TABLE IF NOT EXISTS dp_items (id SERIAL PRIMARY KEY, title TEXT NOT NULL, created_at TIMESTAMPTZ DEFAULT NOW())');
}

{$healthHandler}

app.get('/', (_req, res) => {
  res.json({ ok: true, stack: 'node-express', version: '{$variant}' });
});

app.post('/api/items', async (req, res) => {
  try {
    await initSchema();
    const title = String(req.body?.title || 'item');
    const ins = await pool.query('INSERT INTO dp_items (title) VALUES ($1) RETURNING id, title', [title]);
    res.status(201).json({ ok: true, version: '{$variant}', item: ins.rows[0] });
  } catch (e) {
    res.status(500).json({ ok: false, error: e.message });
  }
});

app.get('/api/items', async (_req, res) => {
  try {
    await initSchema();
    const rows = (await pool.query('SELECT id, title FROM dp_items ORDER BY id ASC')).rows;
    res.json({ ok: true, version: '{$variant}', count: rows.length, items: rows });
  } catch (e) {
    res.status(500).json({ ok: false, error: e.message });
  }
});

app.listen(PORT, '0.0.0.0');
JS,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function laravelMysqlFiles(string $variant): array
    {
        $upBlock = $variant === 'broken'
            ? "if (\$uri === '/up') { http_response_code(503); echo json_encode(['ok' => false, 'version' => 'broken']); exit; }"
            : <<<PHP
if (\$uri === '/up') {
    \$pdo = connectMysql();
    \$pdo->query('SELECT 1');
    echo json_encode([
        'ok' => true,
        'stack' => 'laravel-mysql',
        'laravel_version' => \\Illuminate\\Foundation\\Application::VERSION,
        'version' => '{$variant}',
    ]);
    exit;
}
PHP;

        return [
            'composer.json' => json_encode([
                'name' => 'deploypilot/laravel-mysql-demo',
                'type' => 'project',
                'require' => [
                    'php' => '^8.2',
                    'laravel/framework' => '^11.0',
                ],
                'config' => [
                    'optimize-autoloader' => true,
                    'sort-packages' => true,
                ],
            ], JSON_PRETTY_PRINT),
            'artisan' => "#!/usr/bin/env php\n<?php\nrequire __DIR__.'/vendor/autoload.php';\necho 'Laravel Artisan Ready'.PHP_EOL;\n",
            'database/migrations/2026_01_01_000001_create_dp_notes_table.php' => "<?php\n// Forward migration marker requiring explicit operator approval\nreturn new class {};\n",
            'public/index.php' => <<<PHP
<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

header('Content-Type: application/json');
\$uri = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
\$method = \$_SERVER['REQUEST_METHOD'] ?? 'GET';

function connectMysql(): PDO {
    \$host = getenv('DB_HOST') ?: '127.0.0.1';
    \$port = getenv('DB_PORT') ?: '3306';
    \$db   = getenv('DB_DATABASE') ?: 'deploypilot';
    \$user = getenv('DB_USERNAME') ?: 'root';
    \$pass = getenv('DB_PASSWORD') ?: '';
    \$pdo = new PDO("mysql:host={\$host};port={\$port};dbname={\$db};charset=utf8mb4", \$user, \$pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    \$pdo->exec('CREATE TABLE IF NOT EXISTS dp_notes (id INT AUTO_INCREMENT PRIMARY KEY, body VARCHAR(190) NOT NULL)');
    return \$pdo;
}

try {
    {$upBlock}

    if (\$uri === '/api/notes' && \$method === 'POST') {
        \$pdo = connectMysql();
        \$input = json_decode((string) file_get_contents('php://input'), true) ?: [];
        \$body = (string) (\$input['body'] ?? 'note');
        \$stmt = \$pdo->prepare('INSERT INTO dp_notes (body) VALUES (?)');
        \$stmt->execute([\$body]);
        http_response_code(201);
        echo json_encode(['ok' => true, 'version' => '{$variant}', 'id' => (int) \$pdo->lastInsertId(), 'body' => \$body]);
        exit;
    }

    if (\$uri === '/api/notes' && \$method === 'GET') {
        \$pdo = connectMysql();
        \$rows = \$pdo->query('SELECT id, body FROM dp_notes ORDER BY id ASC')->fetchAll();
        echo json_encode(['ok' => true, 'version' => '{$variant}', 'count' => count(\$rows), 'notes' => \$rows]);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'stack' => 'laravel-mysql',
        'laravel_version' => \\Illuminate\\Foundation\\Application::VERSION,
        'version' => '{$variant}',
    ]);
} catch (Throwable \$e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => \$e->getMessage()]);
}
PHP,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function wordpressMysqlFiles(string $variant): array
    {
        if ($variant === 'broken') {
            return [
                'wp-config.php' => "<?php\nhttp_response_code(500);\necho 'Intentional WordPress v3 broken config';\nexit(1);\n",
                'wp-content/themes/dp-theme/style.css' => "/* Theme Name: DP Broken */\n",
            ];
        }

        return [
            'wp-content/themes/dp-theme/style.css' => "/* Theme Name: DeployPilot WP {$variant} */\n",
            'dp-api.php' => <<<PHP
<?php
declare(strict_types=1);
header('Content-Type: application/json');

\$rawHost = getenv('WORDPRESS_DB_HOST') ?: '127.0.0.1:3306';
\$parts = explode(':', \$rawHost, 2);
\$host = \$parts[0];
\$port = isset(\$parts[1]) ? (int) \$parts[1] : 3306;
\$db   = getenv('WORDPRESS_DB_NAME') ?: '';
\$user = getenv('WORDPRESS_DB_USER') ?: '';
\$pass = getenv('WORDPRESS_DB_PASSWORD') ?: '';

\$mysqli = new mysqli(\$host, \$user, \$pass, \$db, \$port);
if (\$mysqli->connect_errno) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => \$mysqli->connect_error]);
    exit;
}

\$mysqli->query('CREATE TABLE IF NOT EXISTS wp_dp_posts (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(190) NOT NULL)');
if ((\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    \$payload = json_decode((string) file_get_contents('php://input'), true) ?: [];
    \$title = \$mysqli->real_escape_string((string) (\$payload['title'] ?? 'Hello WP'));
    \$mysqli->query("INSERT INTO wp_dp_posts (title) VALUES ('{\$title}')");
}
\$res = \$mysqli->query('SELECT id, title FROM wp_dp_posts ORDER BY id ASC');
\$rows = \$res ? \$res->fetch_all(MYSQLI_ASSOC) : [];

require_once __DIR__.'/wp-includes/version.php';

echo json_encode([
    'ok' => true,
    'stack' => 'wordpress',
    'wp_core_version' => \$wp_version ?? '6.7',
    'version' => '{$variant}',
    'posts_count' => count(\$rows),
    'posts' => \$rows,
]);
PHP,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function pythonFastApiFiles(string $variant): array
    {
        $healthFn = $variant === 'broken'
            ? "@app.get('/health')\ndef health():\n    raise HTTPException(status_code=503, detail='Broken FastAPI v3')\n"
            : "@app.get('/health')\ndef health():\n    return {'ok': True, 'stack': 'python-fastapi', 'version': '{$variant}'}\n";

        return [
            'requirements.txt' => "fastapi==0.115.5\nuvicorn==0.32.1\npydantic==2.10.2\n",
            'main.py' => <<<PY
from fastapi import FastAPI, HTTPException
from pydantic import BaseModel

app = FastAPI(title="DeployPilot FastAPI {$variant}")

class CalcInput(BaseModel):
    a: int
    b: int

{$healthFn}

@app.get("/")
def root():
    return {"ok": True, "stack": "python-fastapi", "version": "{$variant}"}

@app.post("/api/sum")
def compute_sum(payload: CalcInput):
    return {"ok": True, "version": "{$variant}", "sum": payload.a + payload.b}
PY,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function pythonDjangoFiles(string $variant): array
    {
        $healthView = $variant === 'broken'
            ? "def health(_request):\n    return JsonResponse({'ok': False, 'version': 'broken'}, status=503)\n"
            : "def health(_request):\n    return JsonResponse({'ok': True, 'stack': 'python-django', 'version': '{$variant}'})\n";

        return [
            'requirements.txt' => "Django==5.1.3\ngunicorn==23.0.0\n",
            'manage.py' => <<<'PY'
#!/usr/bin/env python
import os
import sys

if __name__ == "__main__":
    os.environ.setdefault("DJANGO_SETTINGS_MODULE", "settings")
    from django.core.management import execute_from_command_line
    execute_from_command_line(sys.argv)
PY,
            'wsgi.py' => <<<'PY'
import os
from django.core.wsgi import get_wsgi_application

os.environ.setdefault("DJANGO_SETTINGS_MODULE", "settings")
application = get_wsgi_application()
PY,
            'settings.py' => <<<'PY'
import os
BASE_DIR = os.path.dirname(os.path.abspath(__file__))
SECRET_KEY = os.environ.get("DJANGO_SECRET_KEY", "dp-ephemeral-django-test-key-non-prod")
DEBUG = False
ALLOWED_HOSTS = ["*"]
INSTALLED_APPS = ["django.contrib.contenttypes"]
MIDDLEWARE = ["django.middleware.common.CommonMiddleware"]
ROOT_URLCONF = "urls"
DATABASES = {
    "default": {
        "ENGINE": "django.db.backends.sqlite3",
        "NAME": "/app/storage/django.sqlite3",
    }
}
PY,
            'urls.py' => <<<PY
import json
from django.db import connection
from django.http import JsonResponse
from django.urls import path

{$healthView}

def home(_request):
    return JsonResponse({"ok": True, "stack": "python-django", "version": "{$variant}"})

def records(request):
    with connection.cursor() as cursor:
        cursor.execute("CREATE TABLE IF NOT EXISTS dp_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT)")
        if request.method == "POST":
            body = json.loads(request.body.decode("utf-8") or "{}")
            cursor.execute("INSERT INTO dp_entries (label) VALUES (%s)", [str(body.get("label", "entry"))])
        cursor.execute("SELECT id, label FROM dp_entries ORDER BY id ASC")
        rows = [{"id": r[0], "label": r[1]} for r in cursor.fetchall()]
    return JsonResponse({"ok": True, "version": "{$variant}", "count": len(rows), "entries": rows})

urlpatterns = [
    path("", home),
    path("health/", health),
    path("api/records/", records),
]
PY,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function goHttpFiles(string $variant): array
    {
        if ($variant === 'broken') {
            return [
                'go.mod' => "module deploypilot/goapp\n\ngo 1.23\n",
                'main.go' => "package main\nfunc main() { brokenCompileError := }\n",
            ];
        }

        return [
            'go.mod' => "module deploypilot/goapp\n\ngo 1.23\n",
            'main.go' => <<<GO
package main

import (
	"encoding/json"
	"net/http"
	"os"
)

func main() {
	port := os.Getenv("PORT")
	if port == "" {
		port = "8080"
	}

	mux := http.NewServeMux()
	mux.HandleFunc("/health", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{"ok": true, "stack": "go-http", "version": "{$variant}"})
	})
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{"ok": true, "stack": "go-http", "version": "{$variant}", "path": r.URL.Path})
	})
	mux.HandleFunc("/api/echo", func(w http.ResponseWriter, r *http.Request) {
		var in map[string]any
		_ = json.NewDecoder(r.Body).Decode(&in)
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{"ok": true, "version": "{$variant}", "echo": in})
	})

	_ = http.ListenAndServe("0.0.0.0:"+port, mux)
}
GO,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function aspnetCoreFiles(string $variant): array
    {
        $programCs = $variant === 'broken'
            ? "var app = WebApplication.CreateBuilder(args).Build();\nint compileError = \"not-an-int\";\napp.Run();\n"
            : <<<CS
using Microsoft.AspNetCore.Builder;
using Microsoft.AspNetCore.Http;

var builder = WebApplication.CreateBuilder(args);
var app = builder.Build();

app.MapGet("/health", () => Results.Json(new { ok = true, stack = "aspnet-core", version = "{$variant}" }));
app.MapGet("/", () => Results.Json(new { ok = true, stack = "aspnet-core", version = "{$variant}" }));
app.MapGet("/api/multiply/{x:int}/{y:int}", (int x, int y) => Results.Json(new { ok = true, version = "{$variant}", product = x * y }));

app.Run();
CS;

        return [
            'DeployPilotDemo.csproj' => <<<'XML'
<Project Sdk="Microsoft.NET.Sdk.Web">
  <PropertyGroup>
    <TargetFramework>net8.0</TargetFramework>
    <Nullable>enable</Nullable>
    <ImplicitUsings>enable</ImplicitUsings>
  </PropertyGroup>
</Project>
XML,
            'Program.cs' => $programCs,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function javaSpringFiles(string $variant): array
    {
        $healthMethod = $variant === 'broken'
            ? "@GetMapping(\"/health\")\n    public ResponseEntity<Map<String, Object>> health() { return ResponseEntity.status(503).body(Map.of(\"ok\", false)); }"
            : "@GetMapping(\"/health\")\n    public Map<String, Object> health() { return Map.of(\"ok\", true, \"stack\", \"java-spring\", \"version\", \"{$variant}\"); }";

        return [
            'pom.xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<project xmlns="http://maven.apache.org/POM/4.0.0"
         xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:schemaLocation="http://maven.apache.org/POM/4.0.0 https://maven.apache.org/xsd/maven-4.0.0.xsd">
  <modelVersion>4.0.0</modelVersion>
  <parent>
    <groupId>org.springframework.boot</groupId>
    <artifactId>spring-boot-starter-parent</artifactId>
    <version>3.3.5</version>
    <relativePath/>
  </parent>
  <groupId>com.deploypilot</groupId>
  <artifactId>demo</artifactId>
  <version>0.0.1-SNAPSHOT</version>
  <properties>
    <java.version>21</java.version>
  </properties>
  <dependencies>
    <dependency>
      <groupId>org.springframework.boot</groupId>
      <artifactId>spring-boot-starter-web</artifactId>
    </dependency>
  </dependencies>
  <build>
    <plugins>
      <plugin>
        <groupId>org.springframework.boot</groupId>
        <artifactId>spring-boot-maven-plugin</artifactId>
      </plugin>
    </plugins>
  </build>
</project>
XML,
            'src/main/java/com/deploypilot/demo/DemoApplication.java' => <<<JAVA
package com.deploypilot.demo;

import org.springframework.boot.SpringApplication;
import org.springframework.boot.autoconfigure.SpringBootApplication;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.*;
import java.util.Map;

@SpringBootApplication
@RestController
public class DemoApplication {
    public static void main(String[] args) {
        SpringApplication.run(DemoApplication.class, args);
    }

    {$healthMethod}

    @GetMapping("/")
    public Map<String, Object> index() {
        return Map.of("ok", true, "stack", "java-spring", "version", "{$variant}");
    }

    @PostMapping("/api/greet")
    public Map<String, Object> greet(@RequestBody Map<String, Object> payload) {
        String name = String.valueOf(payload.getOrDefault("name", "Developer"));
        return Map.of("ok", true, "version", "{$variant}", "greeting", "Hello " + name);
    }
}
JAVA,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function customDockerfileFiles(string $variant): array
    {
        $healthStatus = $variant === 'broken' ? '503' : '200';

        return [
            'Dockerfile' => <<<'DOCKER'
FROM python:3.12-alpine
WORKDIR /app
COPY --chown=65532:65532 server.py /app/server.py
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
ENV PORT=8080 PYTHONUNBUFFERED=1
EXPOSE 8080
USER 65532:65532
CMD ["python", "/app/server.py"]
DOCKER,
            'server.py' => <<<PY
import json
import os
from http.server import BaseHTTPRequestHandler, HTTPServer

PORT = int(os.environ.get("PORT", "8080"))

class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == "/health":
            self.send_response({$healthStatus})
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(json.dumps({"ok": {$healthStatus} == 200, "stack": "custom-dockerfile", "version": "{$variant}"}).encode())
            return
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(json.dumps({"ok": True, "stack": "custom-dockerfile", "version": "{$variant}", "uid": os.getuid()}).encode())

    def log_message(self, format, *args):
        return

HTTPServer(("0.0.0.0", PORT), Handler).serve_forever()
PY,
        ];
    }
}
