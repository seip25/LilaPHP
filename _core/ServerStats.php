<?php

declare(strict_types=1);

namespace Core;

/**
 * Peaks of CPU, RAM and disk of the server, from the log that `deploy:stats --on` keeps (one line per minute, 30 days).
 * Nothing is measured during a request: this class only reads the log.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#consumo
 */
final class ServerStats
{
    /** Folder of the log. One per server: every LilaPHP app reads the same one. */
    public const DIR = '/var/log/lilaphp-stats';

    /** Minutes without a sample that count as "the server was off or stuck". */
    private const GAP_MINUTES = 5;

    /**
     * Current value, average and peak of each metric, plus whatever looks wrong.
     *
     * Metrics (`cpu` and `disk` in %, `ram` and `swap` in MB, `php` in processes): `now`, `avg`, `max`, `max_at` (timestamp)
     * and, for `cpu` and `ram`, `by`: the program that was using the most at the peak.
     *
     * @param int $hours Hours to look back (up to 720).
     * @param string $dir Folder of the log.
     * @return array{samples: int, from: int, to: int, metrics: array<string, array{now: float, avg: float, max: float, max_at: int, by: string}>, ram_total: int, disk_total: int, disk_growth: int, oom: int, oom_at: int, cpu_high: int, ram_high: int, gaps: array<int, array{0: int, 1: int}>}|null null without samples.
     *
     * @example
     * ```php
     * $peaks = ServerStats::summary(24);
     * echo $peaks['metrics']['cpu']['max'] ?? 'sin registro';
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#consumo
     */
    public static function summary(int $hours = 24, string $dir = self::DIR): ?array
    {
        $since = time() - max(1, min(720, $hours)) * 3600;
        $files = is_dir($dir) ? (glob($dir . '/*.log') ?: []) : [];
        $keys = ['cpu', 'ram', 'swap', 'disk', 'php'];
        $metrics = array_fill_keys($keys, ['now' => 0.0, 'avg' => 0.0, 'max' => -1.0, 'max_at' => 0, 'by' => '']);
        $out = ['samples' => 0, 'from' => 0, 'to' => 0, 'metrics' => [], 'ram_total' => 0, 'disk_total' => 0, 'disk_growth' => 0,
            'oom' => 0, 'oom_at' => 0, 'cpu_high' => 0, 'ram_high' => 0, 'gaps' => []];
        $firstDisk = 0;

        foreach ($files as $file) {
            if ((int) @filemtime($file) < $since || ($handle = @fopen($file, 'r')) === false) {
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                // time, cpu %, ram, ram total, swap, disk, disk total (MB), php processes, out-of-memory kills, top cpu, top ram
                $row = explode("\t", rtrim($line, "\n"));
                $time = (int) $row[0];
                if (count($row) !== 11 || $time < $since || $time <= $out['to']) {
                    continue; // a line cut by a power loss, or the clock went back
                }
                if ($out['samples'] === 0) {
                    $out['from'] = $time;
                    $firstDisk = (int) $row[5];
                } elseif ($time - $out['to'] > self::GAP_MINUTES * 60) {
                    $out['gaps'][] = [$out['to'], $time];
                }
                $out['samples']++;
                $out['to'] = $time;
                [$out['ram_total'], $out['disk_total']] = [(int) $row[3], (int) $row[6]];
                $out['disk_growth'] = (int) $row[5] - $firstDisk;
                if ((int) $row[8] > 0) {
                    $out['oom'] += (int) $row[8];
                    $out['oom_at'] = $time;
                }
                $out['cpu_high'] += (float) $row[1] >= 90 ? 1 : 0;
                $out['ram_high'] += (int) $row[2] >= (int) $row[3] * 0.9 ? 1 : 0;

                $disk = (int) $row[6] > 0 ? round((int) $row[5] * 100 / (int) $row[6], 1) : 0.0;
                foreach (array_combine($keys, [(float) $row[1], (float) $row[2], (float) $row[4], $disk, (float) $row[7]]) as $key => $value) {
                    $metrics[$key]['now'] = $value;
                    $metrics[$key]['avg'] += $value;
                    if ($value > $metrics[$key]['max']) {
                        $by = match ($key) {
                            'cpu' => $row[9],
                            'ram' => $row[10],
                            default => '',
                        };
                        $metrics[$key] = ['max' => $value, 'max_at' => $time, 'by' => $by === '-' ? '' : $by] + $metrics[$key];
                    }
                }
            }
            fclose($handle);
        }

        if ($out['samples'] === 0) {
            return null;
        }
        foreach ($metrics as $key => $metric) {
            $metrics[$key]['avg'] = round($metric['avg'] / $out['samples'], 1);
        }
        $out['metrics'] = $metrics;
        return $out;
    }

    /**
     * Megabytes as text: `812 MB`, `1.4 GB`.
     *
     * @param float $mb
     * @return string
     *
     * @example
     * ```php
     * ServerStats::size(1434); // 1.4 GB
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#consumo
     */
    public static function size(float $mb): string
    {
        return abs($mb) >= 1024 ? round($mb / 1024, 1) . ' GB' : round($mb) . ' MB';
    }
}
