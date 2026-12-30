<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php key:generate [--force]` — creates APP_KEY (sessions/encryption/JWT).
 * Rotating an existing key invalidates encrypted data and JWTs, so it asks first.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#produccion
 */
class KeyGen extends Command
{
    /**
     * Random value for APP_KEY.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function newKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /**
     * Runs `php cli.php key:generate`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php key:generate
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public function run(array $args): int
    {
        if (!is_file(Config::envFile())) {
            $this->error($this->t('No existe .env. Copiá .env_example a .env.', '.env not found. Copy .env_example to .env.'));
            return 1;
        }

        if (strlen(Config::$APP_KEY) >= 32 && !$this->hasFlag($args, 'force')
            && !$this->confirm($this->t('Ya existe APP_KEY. ¿Reemplazarla? (invalida datos cifrados y tokens)', 'APP_KEY already set. Replace it? (invalidates encrypted data and tokens)'), false)) {
            $this->info($this->t('Sin cambios.', 'No changes.'));
            return 0;
        }

        $this->writeEnv(['APP_KEY' => self::newKey()]);
        $this->success($this->t('APP_KEY generada en .env', 'APP_KEY written to .env'));
        return 0;
    }
}
