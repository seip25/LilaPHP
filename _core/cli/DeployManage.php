<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Day-to-day management of THIS app's deployment (uses SERVICE_NAME and APP_URL from .env):
 *
 *   php cli.php deploy:status          service state, memory, port check, log paths
 *   sudo php cli.php deploy:restart    restart the app (and its worker)
 *   sudo php cli.php deploy:stop|start
 *   php cli.php deploy:logs [--lines=100]
 *   sudo php cli.php deploy:remove [--yes] [--delete-cert]  remove services, Nginx site and (optionally) the certificate.
 *                                      Project files, database and backups are kept.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
 */
class DeployManage extends Command
{
    use ServerApp;

    private bool $deleteCert = false;

    /**
     * Runs `php cli.php deploy:status`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php deploy:status
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
     */
    public function run(array $args): int
    {
        $command = (string) ($_SERVER['argv'][1] ?? 'deploy:status');
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $this->deleteCert = $this->hasFlag($args, 'delete-cert');

        // Deployed with deploy:init/push from another machine (Windows/macOS/Linux): run the same command
        // on the VPS over SSH, with the release's own CLI and the server .env.
        $remote = $this->remoteConfig();
        if ($remote !== null) {
            return $this->runRemote($remote, $command, $args);
        }

        if ($command === 'deploy:stats') {
            return (new DeployStats())->run($args); // about the whole server, not about this app
        }

        $service = (string) Config::get('SERVICE_NAME', '');

        if ($service === '' || $service === 'lilaphp' && !is_file('/etc/systemd/system/lilaphp.service')) {
            $this->error($this->t('SERVICE_NAME no está en .env. ¿Corriste deploy:setup?', 'SERVICE_NAME is not in .env. Did you run deploy:setup?'));
            return 1;
        }

        $units = $this->units($service);
        // PHP-FPM apps have a pool instead of a systemd service (plus, optionally, worker and backup units).
        $pool = in_array("{$service}.service", $units, true) ? null : $this->fpmPool($service);
        if ($pool !== null) {
            return $this->fpm($command, $service, $pool, $units, $args);
        }
        if ($units === [] && $command !== 'deploy:remove') {
            $this->error($this->t("No existe /etc/systemd/system/{$service}.service", "/etc/systemd/system/{$service}.service does not exist"));
            return 1;
        }

        return match ($command) {
            'deploy:restart' => $this->systemctl('restart', $units),
            'deploy:stop' => $this->systemctl('stop', $units),
            'deploy:start' => $this->systemctl('start', $units),
            'deploy:logs' => $this->execShell('journalctl -u ' . escapeshellarg("{$service}.service") . ' -n ' . (int) ($this->option($args, 'lines') ?: 100) . ($this->interactive() ? ' -f' : ' --no-pager')),
            'deploy:remove' => $this->remove($service, $units),
            default => $this->status($service, $units),
        };
    }

    /**
     * deploy:* for a PHP-FPM pool (shared php<ver>-fpm service, one pool per app).
     *
     * @param string $command
     * @param string $service
     * @param array{file: string, version: string, user: string} $pool
     * @param array<int, string> $units
     * @param array<int, string> $args
     * @return int
     */
    private function fpm(string $command, string $service, array $pool, array $units, array $args): int
    {
        $fpmUnit = "php{$pool['version']}-fpm";
        $domain = $this->domain();
        if (in_array($command, ['deploy:stop', 'deploy:start'], true)) {
            $this->warning($this->t(
                "PHP-FPM comparte {$fpmUnit} entre apps: no se detiene un pool solo. Usá deploy:restart (reload sin cortes) o deploy:remove.",
                "PHP-FPM shares {$fpmUnit} between apps: a single pool cannot be stopped. Use deploy:restart (graceful reload) or deploy:remove."
            ));
            return 1;
        }
        if ($command === 'deploy:logs') {
            $log = Config::storage('logs/' . date('Y-m-d')) . '/error.log';
            return $this->execShell('tail -n ' . (int) ($this->option($args, 'lines') ?: 100) . ($this->interactive() ? ' -f ' : ' ') . escapeshellarg($log) . ' ' . escapeshellarg("/var/log/{$service}-slow.log") . ' 2>/dev/null; journalctl -u ' . escapeshellarg($fpmUnit) . ' -n 20 --no-pager');
        }
        if ($command === 'deploy:restart') {
            if (!$this->isRoot()) {
                $this->error($this->t('Necesita root: sudo php cli.php deploy:restart', 'Needs root: sudo php cli.php deploy:restart'));
                return 1;
            }
            $code = $this->execShell('systemctl reload ' . escapeshellarg($fpmUnit));
            foreach (array_intersect(["{$service}-worker.service", "{$service}-ws.service"], $units) as $unit) {
                $this->execShell('systemctl restart ' . escapeshellarg($unit));
            }
            return $code === 0 && $this->pingNginx($domain) ? 0 : 1;
        }
        if ($command === 'deploy:remove') {
            if (!$this->isRoot()) {
                $this->error($this->t('Necesita root: sudo php cli.php deploy:remove', 'Needs root: sudo php cli.php deploy:remove'));
                return 1;
            }
            $sites = $this->nginxFiles($domain);
            $this->banner($this->t("Quitar el deploy de {$service}", "Remove the {$service} deployment"));
            $this->line('  PHP-FPM: ' . $pool['file']);
            $this->line('  systemd: ' . ($units !== [] ? implode(', ', $units) : '-'));
            $this->line('  Nginx:   ' . ($sites !== [] ? implode(', ', $sites) : '-'));
            if (!$this->assumeYes && !$this->confirm($this->t('¿Quitar el pool y el sitio? (los demás no se tocan)', 'Remove the pool and the site? (others are not touched)'), false)) {
                return 1;
            }
            $this->removeUnits($units);
            $this->execShell('rm -f ' . escapeshellarg($pool['file']) . ' && systemctl reload ' . escapeshellarg($fpmUnit));
            $this->removeSite($domain, $sites);
            $this->success($this->t("Deploy quitado (archivos, .env, base y el usuario {$pool['user']} se conservan).", "Deployment removed (files, .env, database and the {$pool['user']} user are kept)."));
            return 0;
        }

        $this->banner("{$service} · " . Config::$APP_URL . ' · PHP-FPM ' . $pool['version']);
        $active = trim((string) @shell_exec('systemctl is-active ' . escapeshellarg($fpmUnit) . ' 2>/dev/null'));
        $active === 'active' ? $this->success("{$fpmUnit}: active") : $this->warning("{$fpmUnit}: {$active}");
        // pm = ondemand: 0 workers while idle is expected.
        $rss = trim((string) @shell_exec('ps -eo rss=,args= 2>/dev/null | grep -E ' . escapeshellarg("php-fpm: pool {$service}\$")
            . " | awk '{s+=\$1; n++} END {print n+0, s+0}'"));
        [$n, $kb] = array_map('intval', explode(' ', $rss . ' 0 0'));
        $this->info($this->t('Workers del pool: ', 'Pool workers: ') . "{$n} · " . round($kb / 1024, 1) . ' MB' . ($n === 0 ? $this->t(' (ondemand: 0 en reposo)', ' (ondemand: 0 while idle)') : ''));
        $this->info('Pool: ' . $pool['file'] . $this->t(' · usuario ', ' · user ') . $pool['user']);
        $this->unitStates($units);
        $this->pingNginx($domain);
        $site = $this->nginxFiles($domain);
        $this->info('Nginx: ' . ($site !== [] ? implode(', ', $site) : $this->t('sin sitio', 'no site')));
        $this->info('Logs: ' . Config::storage('logs/' . date('Y-m-d')) . '/error.log');
        return 0;
    }

    /**
     * deploy/config.json of a remote (deploy:push) deployment whose service is not installed on this machine.
     *
     * @return array<string, mixed>|null
     */
    private function remoteConfig(): ?array
    {
        $file = Config::$DIR_PROJECT . '/deploy/config.json';
        if (!is_file($file)) {
            return null;
        }
        $cfg = json_decode((string) file_get_contents($file), true);
        if (!is_array($cfg) || empty($cfg['ssh']) || empty($cfg['remote_dir'])) {
            return null;
        }
        $service = (string) ($cfg['service'] ?? '');
        return ($service !== '' && is_file("/etc/systemd/system/{$service}.service")) ? null : $cfg;
    }

    /**
     * @param array<string, mixed> $cfg
     * @param string $command
     * @param array<int, string> $args
     * @return int
     */
    private function runRemote(array $cfg, string $command, array $args): int
    {
        $ssh = (string) $cfg['ssh'];
        $port = (int) ($cfg['ssh_port'] ?? 22);
        $key = (string) ($cfg['ssh_key'] ?? '');
        $dir = rtrim((string) $cfg['remote_dir'], '/') . '/current';
        // Forward only known flags (single-quoted on the remote side; values are restricted to safe chars).
        $fwd = [];
        foreach ($args as $arg) {
            if (preg_match('/^--(yes|y|delete-cert|lines=\d+|on|off|days=\d+)$/', $arg) === 1) {
                $fwd[] = $arg;
            }
        }
        if ($command === 'deploy:remove' && $this->assumeYes && !in_array('--yes', $fwd, true)) {
            $fwd[] = '--yes';
        }
        // No double quotes: Windows escapeshellarg() would blank them. sudo only when the SSH user is not root.
        $remoteCmd = "S=''; [ \$(id -u) -ne 0 ] && S='sudo'; cd '{$dir}' || exit 1; "
            . "if command -v php >/dev/null 2>&1; then \$S php cli.php {$command} " . implode(' ', $fwd) . '; '
            . "else \$S frankenphp php-cli cli.php {$command} " . implode(' ', $fwd) . '; fi';
        $tty = ($command === 'deploy:logs' || ($command === 'deploy:remove' && !$this->assumeYes)) && $this->interactive();
        $cmd = 'ssh -o StrictHostKeyChecking=accept-new ' . ($tty ? '-t ' : '-n ') . '-p ' . $port . ' '
            . ($key !== '' ? '-i ' . escapeshellarg($key) . ' ' : '')
            . escapeshellarg($ssh) . ' ' . escapeshellarg($remoteCmd);
        $this->info($this->t("En el VPS ({$ssh}):", "On the VPS ({$ssh}):") . " {$command}");
        return $this->execShell($cmd, false);
    }

    /**
     * Units installed for this app (service, worker, backup timer).
     *
     * @param string $service
     * @return array<int, string>
     */
    private function units(string $service): array
    {
        $found = [];
        foreach (["{$service}.service", "{$service}-worker.service", "{$service}-ws.service", "{$service}-backup.timer", "{$service}-backup.service"] as $unit) {
            if (is_file("/etc/systemd/system/{$unit}")) {
                $found[] = $unit;
            }
        }
        return $found;
    }

    /**
     * @param string $action
     * @param array<int, string> $units
     * @return int
     */
    private function systemctl(string $action, array $units): int
    {
        if (!$this->isRoot()) {
            $this->error($this->t('Necesita root: sudo php cli.php deploy:' . $action, 'Needs root: sudo php cli.php deploy:' . $action));
            return 1;
        }
        // Timers and oneshot backup services are not restarted/stopped with the app.
        $targets = array_values(array_filter($units, static fn (string $u): bool => !str_contains($u, '-backup.')));
        $code = $this->execShell('systemctl ' . $action . ' ' . implode(' ', array_map('escapeshellarg', $targets)));
        if ($code === 0 && $action !== 'stop') {
            return $this->ping() ? 0 : 1;
        }
        return $code;
    }

    /**
     * @param string $service
     * @param array<int, string> $units
     * @return int
     */
    private function status(string $service, array $units): int
    {
        $this->banner("{$service} · " . Config::$APP_URL);
        $this->unitStates($units);
        $this->ping();
        $site = $this->nginxFiles($this->domain());
        $this->info('Nginx: ' . ($site !== [] ? implode(', ', $site) : $this->t('sin sitio', 'no site')));
        $this->info('Logs: journalctl -u ' . $service . ' -f   ·   ' . Config::storage('logs/' . date('Y-m-d')) . '/error.log');
        return 0;
    }

    /** @param array<int, string> $units */
    private function unitStates(array $units): void
    {
        foreach ($units as $unit) {
            $active = trim((string) @shell_exec('systemctl is-active ' . escapeshellarg($unit) . ' 2>/dev/null'));
            $mem = trim((string) @shell_exec('systemctl show -p MemoryCurrent --value ' . escapeshellarg($unit) . ' 2>/dev/null'));
            $memText = ctype_digit($mem) ? ' · ' . round(((int) $mem) / 1048576, 1) . ' MB' : '';
            ($active === 'active' || ($active === 'inactive' && str_contains($unit, '-backup.service')))
                ? $this->success("{$unit}: {$active}{$memText}")
                : $this->warning("{$unit}: {$active}");
        }
    }

    /**
     * @param string $service
     * @param array<int, string> $units
     * @return int
     */
    private function remove(string $service, array $units): int
    {
        if (!$this->isRoot()) {
            $this->error($this->t('Necesita root: sudo php cli.php deploy:remove', 'Needs root: sudo php cli.php deploy:remove'));
            return 1;
        }

        $domain = $this->domain();
        $sites = $this->nginxFiles($domain);

        $this->banner($this->t("Quitar el deploy de {$service}", "Remove the {$service} deployment"));
        $this->line('  systemd: ' . ($units !== [] ? implode(', ', $units) : '-'));
        $this->line('  Nginx:   ' . ($sites !== [] ? implode(', ', $sites) : '-'));
        $this->line('  ' . $this->t('Se conservan: archivos del proyecto, .env, base de datos y backups.', 'Kept: project files, .env, database and backups.'));
        $this->line();

        if (!$this->assumeYes && !$this->confirm($this->t('¿Quitar el servicio y el sitio? (los demás sitios no se tocan)', 'Remove the service and the site? (other sites are not touched)'), false)) {
            return 1;
        }

        $this->removeUnits($units);
        $this->removeSite($domain, $sites);

        $this->success($this->t('Deploy quitado. Para volver a publicarla: sudo php cli.php deploy:setup', 'Deployment removed. To publish it again: sudo php cli.php deploy:setup'));
        $this->line('  ' . $this->t('Para borrar todo el proyecto: ', 'To delete the whole project: ') . 'rm -rf ' . Config::$DIR_PROJECT);
        return 0;
    }

    /** @param array<int, string> $units */
    private function removeUnits(array $units): void
    {
        if ($units !== []) {
            $this->execShell('systemctl disable --now ' . implode(' ', array_map('escapeshellarg', $units)) . ' 2>/dev/null || true');
            foreach ($units as $unit) {
                $this->execShell('rm -f ' . escapeshellarg("/etc/systemd/system/{$unit}"));
            }
            $this->execShell('systemctl daemon-reload');
        }
    }

    /**
     * @param string $domain
     * @param array<int, string> $sites
     */
    private function removeSite(string $domain, array $sites): void
    {
        if ($sites !== []) {
            foreach ($sites as $file) {
                $this->execShell('rm -f ' . escapeshellarg($file));
            }
            if ($this->execShell('nginx -t') === 0) {
                $this->execShell('systemctl reload nginx');
            } else {
                $this->error($this->t('nginx -t falló después de quitar el sitio: revisá la configuración.', 'nginx -t failed after removing the site: check the configuration.'));
            }
        }

        if ($domain !== '' && is_dir("/etc/letsencrypt/live/{$domain}") && $this->which('certbot') !== null
            && ($this->deleteCert || $this->confirm($this->t("¿Borrar también el certificado HTTPS de {$domain}?", "Also delete the HTTPS certificate for {$domain}?"), false))) {
            $this->execShell('certbot delete --non-interactive --cert-name ' . escapeshellarg($domain));
        }
    }

    /**
     * Nginx files for this app's domain (sites-enabled, sites-available, conf.d).
     *
     * @param string $domain
     * @return array<int, string>
     */
    private function nginxFiles(string $domain): array
    {
        if ($domain === '' || in_array($domain, ['localhost', '127.0.0.1'], true)) {
            return [];
        }
        $files = [];
        foreach (["/etc/nginx/sites-enabled/{$domain}.conf", "/etc/nginx/sites-available/{$domain}.conf", "/etc/nginx/conf.d/{$domain}.conf"] as $file) {
            if (is_file($file) || is_link($file)) {
                $files[] = $file;
            }
        }
        return $files;
    }

    /**
     * True when the app answers.
     *
     * @return bool
     */
    private function ping(): bool
    {
        $port = Config::$PORT;
        for ($i = 0; $i < 10; $i++) {
            usleep(400000);
            $res = @file_get_contents("http://127.0.0.1:{$port}/_lila/ping", false, stream_context_create(['http' => ['timeout' => 2]]));
            if (is_string($res) && str_contains($res, '"ok"')) {
                $this->success($this->t("La app responde en 127.0.0.1:{$port}", "The app answers on 127.0.0.1:{$port}"));
                return true;
            }
        }
        $this->error($this->t("La app no responde en 127.0.0.1:{$port}", "The app is not answering on 127.0.0.1:{$port}"));
        return false;
    }

    /**
     * True when running as root.
     *
     * @return bool
     */
    private function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }
}
