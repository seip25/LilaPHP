<?php

declare(strict_types=1);

namespace Cli;

use Core\ServerStats;

/**
 * `deploy:stats`: did CPU, RAM or disk go up at some point? Runs on the server (DeployManage sends it over SSH).
 *
 * A systemd timer runs a small shell script once a minute and ends: no PHP, nothing stays in memory.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#consumo
 */
class DeployStats extends Command
{
    private const SCRIPT = '/usr/local/sbin/lilaphp-stats';
    private const UNIT = '/etc/systemd/system/lilaphp-stats';

    /**
     * Runs `php cli.php deploy:stats [--days=N] [--on|--off]`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php deploy:stats --days=7
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#consumo
     */
    public function run(array $args): int
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->error($this->t('Todavía no publicaste este proyecto por SSH: falta deploy/config.json (php cli.php deploy).', 'This project was not published over SSH yet: deploy/config.json is missing (php cli.php deploy).'));
            return 1;
        }

        $on = $this->hasFlag($args, 'on');
        if ($on || $this->hasFlag($args, 'off')) {
            if (!is_dir('/run/systemd/system')) {
                $this->error($this->t('El registro necesita un servidor Linux con systemd.', 'The log needs a Linux server with systemd.'));
                return 1;
            }
            if (!$this->isRoot()) {
                $this->error($this->t('Necesita root: sudo php cli.php deploy:stats --', 'Needs root: sudo php cli.php deploy:stats --') . ($on ? 'on' : 'off'));
                return 1;
            }
            return $on ? $this->install() : $this->uninstall();
        }

        $days = max(1, min(30, (int) ($this->option($args, 'days') ?: 1)));
        $stats = ServerStats::summary($days * 24);
        if ($stats === null) {
            $this->warning(is_file(self::UNIT . '.timer')
                ? $this->t('Todavía no hay datos: esperá un minuto.', 'No data yet: wait a minute.')
                : $this->t('El registro está apagado. Activalo con: php cli.php deploy:stats --on', 'The log is off. Turn it on with: php cli.php deploy:stats --on'));
            return 1;
        }
        $this->show($stats, $days);
        return 0;
    }

    /** @return bool */
    private function isRoot(): bool
    {
        return function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim((string) @shell_exec('id -u')) === '0';
    }

    /** @return int */
    private function install(): int
    {
        foreach ([self::SCRIPT => ServerScripts::STATS, self::UNIT . '.service' => ServerScripts::STATS_SERVICE, self::UNIT . '.timer' => ServerScripts::STATS_TIMER] as $file => $content) {
            if (@file_put_contents($file, str_replace("\r\n", "\n", $content)) === false) {
                $this->error($this->t('No se pudo escribir ', 'Could not write ') . $file);
                return 1;
            }
            chmod($file, $file === self::SCRIPT ? 0755 : 0644);
        }
        if ($this->execShell('systemctl daemon-reload && systemctl start lilaphp-stats.service && systemctl enable --now lilaphp-stats.timer') !== 0 || ServerStats::summary(1) === null) {
            $this->error($this->t('No arrancó: journalctl -u lilaphp-stats', 'It did not start: journalctl -u lilaphp-stats'));
            return 1;
        }
        $this->success($this->t('Registro activado: una medición por minuto, 30 días, en ', 'Log on: one sample per minute, 30 days, in ') . ServerStats::DIR);
        $this->line('  ' . $this->t('Para verlo: php cli.php deploy:stats [--days=7]', 'To see it: php cli.php deploy:stats [--days=7]'));
        return 0;
    }

    /** @return int */
    private function uninstall(): int
    {
        $this->execShell('systemctl disable --now lilaphp-stats.timer 2>/dev/null || true');
        $this->execShell('rm -f ' . self::SCRIPT . ' ' . self::UNIT . '.service ' . self::UNIT . '.timer && systemctl daemon-reload');
        $this->success($this->t('Registro apagado. El historial queda en ', 'Log off. The history stays in ') . ServerStats::DIR);
        return 0;
    }

    /**
     * @param array<string, mixed> $stats
     * @param int $days
     */
    private function show(array $stats, int $days): void
    {
        $this->banner($this->t('Consumo del servidor · ', 'Server usage · ') . ($days === 1 ? '24 h' : $days . $this->t(' días', ' days')));
        $row = fn (string ...$c): string => '  ' . mb_str_pad($c[0], 14) . mb_str_pad($c[1], 11) . mb_str_pad($c[2], 11) . mb_str_pad($c[3], 11) . $c[4];
        $this->line($row('', $this->t('ahora', 'now'), $this->t('promedio', 'average'), $this->t('pico', 'peak'), $this->t('cuándo', 'when')));

        $labels = ['cpu' => 'CPU', 'ram' => 'RAM', 'swap' => 'Swap', 'disk' => $this->t('Disco', 'Disk'), 'php' => 'PHP-FPM'];
        foreach ($stats['metrics'] as $key => $m) {
            $format = match ($key) {
                'cpu', 'disk' => static fn (float $v): string => $v . ' %',
                'php' => static fn (float $v): string => (string) round($v, 1),
                default => ServerStats::size(...),
            };
            $when = $m['max'] <= 0 ? '' : date('d/m H:i', $m['max_at']) . ($m['by'] !== '' ? $this->t(' · más usaba: ', ' · top: ') . $m['by'] : '');
            $this->line($row($labels[$key], $format($m['now']), $format($m['avg']), $format($m['max']), $when));
        }
        $grow = $stats['disk_growth'];
        $this->line('  ' . $this->t('Total: RAM ', 'Total: RAM ') . ServerStats::size($stats['ram_total']) . $this->t(' · disco ', ' · disk ') . ServerStats::size($stats['disk_total'])
            . $this->t(' · el disco cambió ', ' · disk changed ') . ($grow > 0 ? '+' : '') . ServerStats::size($grow));
        $this->line();

        $alerts = $this->alerts($stats);
        array_map($this->warning(...), $alerts);
        if ($alerts === []) {
            $this->success($this->t('Nada raro', 'Nothing unusual') . " ({$stats['samples']} " . $this->t('mediciones desde ', 'samples since ') . date('d/m H:i', $stats['from']) . ')');
        }
    }

    /**
     * @param array<string, mixed> $s
     * @return array<int, string>
     */
    private function alerts(array $s): array
    {
        $at = static fn (int $time): string => date('d/m H:i', $time);
        $out = [];
        if ($s['oom'] > 0) {
            $out[] = $this->t("Linux cerró {$s['oom']} proceso(s) por falta de RAM. El último: ", "Linux killed {$s['oom']} process(es) for lack of RAM. The last one: ") . $at($s['oom_at']);
        }
        if ($s['cpu_high'] > 0) {
            $out[] = $this->t("CPU al 90 % o más durante {$s['cpu_high']} min", "CPU at 90% or more for {$s['cpu_high']} min");
        }
        if ($s['ram_high'] > 0) {
            $out[] = $this->t("RAM al 90 % o más durante {$s['ram_high']} min", "RAM at 90% or more for {$s['ram_high']} min");
        }
        if ($s['metrics']['disk']['now'] >= 90) {
            $out[] = $this->t('Disco casi lleno: ', 'Disk almost full: ') . $s['metrics']['disk']['now'] . ' %';
        }
        if ($s['disk_growth'] >= max(1024, $s['disk_total'] * 0.05)) {
            $out[] = $this->t('El disco creció ', 'The disk grew ') . ServerStats::size($s['disk_growth']) . $this->t(' en el período', ' in the period');
        }
        foreach (array_slice($s['gaps'], -3) as [$from, $to]) {
            $out[] = $this->t('Sin mediciones (servidor apagado, trabado o registro apagado): ', 'No samples (server off, stuck, or log off): ') . $at($from) . ' → ' . $at($to);
        }
        if (time() - $s['to'] > 300) {
            $out[] = $this->t('El registro no mide desde ', 'The log has not measured since ') . $at($s['to']) . ': php cli.php deploy:stats --on';
        }
        return $out;
    }
}
