<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `lila react:init [--force]` — scaffolds optional React + Vite support for islands or `/dashboard`.
 *
 * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
 */
class ReactInit extends Command
{
    /**
     * Runs `php cli.php react:init`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php react:init
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
     */
    public function run(array $args): int
    {
        $force = $this->hasFlag($args, 'force');
        $root = Config::$DIR_PROJECT;

        $this->banner('react:init');

        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', Config::$APP_NAME), '-')) ?: 'lilaphp-app';

        $files = [
            'package.json' => $this->packageJson($slug),
            'vite.config.ts' => $this->viteConfig(),
            'tsconfig.json' => $this->tsconfig(),
            'resources/react/main.tsx' => $this->mainTsx(),
            'resources/react/App.tsx' => $this->appTsx(),
        ];

        foreach ($files as $rel => $content) {
            $path = $root . '/' . $rel;
            if (is_file($path) && !$force) {
                $this->warning($this->t("{$rel} ya existe (usá --force para sobrescribir).", "{$rel} already exists (use --force to overwrite)."));
                continue;
            }
            @mkdir(dirname($path), 0775, true);
            file_put_contents($path, $content);
            $this->success($rel);
        }

        $this->ensureTailwindReactSource($root);
        $this->updateGitignore($root . '/.gitignore');

        $this->line();
        $this->info($this->t('Siguiente paso:', 'Next steps:'));
        $this->line('  npm install');
        $this->line('  npm run dev      ' . $this->t('(en otra terminal junto a `php cli.php dev`)', '(in another terminal alongside `php cli.php dev`)'));
        $this->line('  npm run build    ' . $this->t('(compila en public/build/ para producción)', '(builds into public/build/ for production)'));
        $this->line();
        $this->line($this->t('En cualquier página PHP podés usar:', 'In any PHP page you can use:') . ' <x-react name="App" :props="[\'title\' => \'Panel\']" />');

        return 0;
    }

    /**
     * Text of package.json.
     *
     * @param string $name
     * @return string
     */
    private function packageJson(string $name): string
    {
        return json_encode([
            'name' => $name,
            'private' => true,
            'type' => 'module',
            'scripts' => [
                'dev' => 'vite',
                'build' => 'tsc --noEmit && vite build',
            ],
            'dependencies' => [
                'react' => '^19.0.0',
                'react-dom' => '^19.0.0',
            ],
            'devDependencies' => [
                '@types/react' => '^19.0.0',
                '@types/react-dom' => '^19.0.0',
                '@vitejs/plugin-react' => '^4.3.4',
                'typescript' => '^5.7.2',
                'vite' => '^6.0.0',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * Code of the Vite configuration.
     *
     * @return string
     */
    private function viteConfig(): string
    {
        return <<<'TS'
import fs from 'node:fs';
import path from 'node:path';
import { defineConfig, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';

function lilaHotPlugin(): Plugin {
  const hotFile = path.resolve(__dirname, 'public/hot');
  const cleanup = () => {
    try {
      if (fs.existsSync(hotFile)) fs.unlinkSync(hotFile);
    } catch {
      // ignore
    }
  };

  return {
    name: 'lila-hot-file',
    configureServer(server) {
      server.httpServer?.once('listening', () => {
        const address = server.httpServer?.address();
        const port = typeof address === 'object' && address ? address.port : 5173;
        const url = `http://localhost:${port}`;
        fs.mkdirSync(path.dirname(hotFile), { recursive: true });
        fs.writeFileSync(hotFile, url);
      });

      process.once('SIGINT', () => {
        cleanup();
        process.exit(0);
      });
      process.once('SIGTERM', () => {
        cleanup();
        process.exit(0);
      });
      process.once('exit', cleanup);
    },
  };
}

export default defineConfig({
  plugins: [react(), lilaHotPlugin()],
  base: '/build/',
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: 'resources/react/main.tsx',
    },
  },
  server: {
    origin: 'http://localhost:5173',
    cors: true,
  },
});
TS . "\n";
    }

    /**
     * Text of tsconfig.json.
     *
     * @return string
     */
    private function tsconfig(): string
    {
        return json_encode([
            'compilerOptions' => [
                'target' => 'ES2022',
                'useDefineForClassFields' => true,
                'lib' => ['ES2022', 'DOM', 'DOM.Iterable'],
                'module' => 'ESNext',
                'skipLibCheck' => true,
                'moduleResolution' => 'bundler',
                'allowImportingTsExtensions' => true,
                'isolatedModules' => true,
                'moduleDetection' => 'force',
                'noEmit' => true,
                'jsx' => 'react-jsx',
                'strict' => true,
            ],
            'include' => ['resources/react'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * Code of resources/react/main.tsx.
     *
     * @return string
     */
    private function mainTsx(): string
    {
        return <<<'TSX'
import React from 'react';
import { createRoot, type Root } from 'react-dom/client';
import App from './App';

export interface LilaClientContext {
  appName: string;
  lang: string;
  isDesktop: boolean;
  desktopVersion: string | null;
  csrf: string;
  user: Record<string, unknown> | null;
}

declare global {
  interface Window {
    __LILA__?: LilaClientContext;
  }
}

type IslandComponent = React.ComponentType<Record<string, unknown>>;

const registry: Record<string, IslandComponent> = {
  App,
};

const mountedRoots = new Map<HTMLElement, Root>();

function mountIslands(): void {
  // Unmount roots that were removed by SPA navigation or partial swaps
  for (const [el, root] of mountedRoots.entries()) {
    if (!document.body.contains(el)) {
      root.unmount();
      mountedRoots.delete(el);
    }
  }

  document.querySelectorAll<HTMLElement>('[data-lila-react]').forEach((el) => {
    if (mountedRoots.has(el)) return;

    const name = el.getAttribute('data-lila-react') || 'App';
    const Component = registry[name];
    if (!Component) {
      console.warn(`[LilaPHP] React component "${name}" is not registered in resources/react/main.tsx`);
      return;
    }

    let props: Record<string, unknown> = {};
    const rawProps = el.getAttribute('data-props');
    if (rawProps) {
      try {
        props = JSON.parse(rawProps);
      } catch (err) {
        console.error(`[LilaPHP] Invalid JSON props for <x-react name="${name}">`, err);
      }
    }

    const root = createRoot(el);
    root.render(
      <React.StrictMode>
        <Component {...props} />
      </React.StrictMode>
    );
    mountedRoots.set(el, root);
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mountIslands);
} else {
  mountIslands();
}

window.addEventListener('bluebird:page-load', mountIslands);
window.addEventListener('bluebird:partial-load', mountIslands);
TSX . "\n";
    }

    /**
     * Code of the example component.
     *
     * @return string
     */
    private function appTsx(): string
    {
        return <<<'TSX'
import { useState } from 'react';

interface AppProps {
  title?: string;
}

export default function App({ title = 'Panel React' }: AppProps) {
  const [count, setCount] = useState(0);
  const ctx = window.__LILA__;

  return (
    <div className="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-950">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h2 className="text-lg font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">{title}</h2>
          <p className="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            {ctx?.appName ?? 'LilaPHP'} · Modo: {ctx?.isDesktop ? 'Desktop' : 'Web'}
          </p>
        </div>
        <button
          type="button"
          onClick={() => setCount((c) => c + 1)}
          className="cursor-pointer rounded-md bg-zinc-900 px-4 py-2 text-sm font-medium text-zinc-50 shadow-xs hover:bg-zinc-900/90 dark:bg-zinc-50 dark:text-zinc-900 dark:hover:bg-zinc-50/90"
        >
          Clicks: {count}
        </button>
      </div>
    </div>
  );
}
TSX . "\n";
    }

    /**
     * Makes Tailwind scan resources/react.
     *
     * @param string $root
     */
    private function ensureTailwindReactSource(string $root): void
    {
        $candidates = [
            $root . '/app/ui/assets/app.css' => '@source "../../../resources/react";',
            $root . '/app/assets/app.css' => '@source "../../resources/react";',
        ];
        foreach ($candidates as $file => $directive) {
            if (!is_file($file)) {
                continue;
            }
            $css = (string) file_get_contents($file);
            if (str_contains($css, 'resources/react')) {
                return;
            }
            if (str_contains($css, '@import "tailwindcss";')) {
                $css = str_replace('@import "tailwindcss";', "@import \"tailwindcss\";\n\n{$directive}", $css);
            } else {
                $css = rtrim($css) . "\n{$directive}\n";
            }
            file_put_contents($file, $css);
            return;
        }
    }

    /**
     * Ignores node_modules and the Vite files.
     *
     * @param string $file
     */
    private function updateGitignore(string $file): void
    {
        $entries = ['node_modules/', 'public/build/', 'public/hot'];
        $existing = is_file($file) ? (string) file_get_contents($file) : '';
        $toAdd = [];
        foreach ($entries as $entry) {
            if (!preg_match('/^' . preg_quote($entry, '/') . '$/m', $existing)) {
                $toAdd[] = $entry;
            }
        }
        if ($toAdd !== []) {
            $content = rtrim($existing) . ($existing !== '' ? "\n\n" : '') . "# Vite / React\n" . implode("\n", $toAdd) . "\n";
            file_put_contents($file, $content);
        }
    }
}
