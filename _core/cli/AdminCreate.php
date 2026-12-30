<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Database;
use Core\Otp;
use Core\Security;

/**
 * `php cli.php admin:create [--no-2fa] [--yes]`
 *
 * Interactive CLI to create an admin user and enroll/verify TOTP 2FA immediately.
 *
 * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
 */
class AdminCreate extends Command
{
    /**
     * Runs `php cli.php admin:create`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php admin:create
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $skip2fa = $this->hasFlag($args, 'no-2fa');

        $this->banner($this->t('Crear administrador', 'Create admin user'));

        $db = new Database();
        if ($db->getConnection() === null) {
            $this->error($this->t('No se pudo conectar a la base de datos.', 'Could not connect to database.'));
            return 1;
        }

        if (!$db->tableExists('users')) {
            $this->info($this->t('Sincronizando tabla users...', 'Syncing users table...'));
            (new Migrate())->run(['--yes', '--quiet']);
        }

        // Ensure 2FA columns exist even on older User models
        if ($db->tableExists('users')) {
            $cols = $db->getColumns('users');
            if (!in_array('totp_secret', $cols, true) || !in_array('totp_enabled', $cols, true)) {
                $db->createTable('users', [
                    'id' => ['type' => 'int', 'autoIncrement' => true, 'primaryKey' => true, 'nullable' => false],
                    'name' => ['type' => 'string', 'length' => 100, 'nullable' => false],
                    'email' => ['type' => 'string', 'length' => 150, 'nullable' => false, 'unique' => true],
                    'password' => ['type' => 'string', 'length' => 255, 'nullable' => false],
                    'role' => ['type' => 'string', 'length' => 20, 'nullable' => false, 'default' => 'user'],
                    'totp_secret' => ['type' => 'string', 'length' => 64, 'nullable' => true],
                    'totp_enabled' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                    'recovery_codes' => ['type' => 'text', 'nullable' => true],
                ]);
            }
        }

        $name = trim((string) ($this->option($args, 'name') ?: $this->ask($this->t('Nombre del administrador', 'Admin name'), 'Admin')));
        if ($name === '') {
            $name = 'Admin';
        }

        while (true) {
            $email = strtolower(trim((string) ($this->option($args, 'email') ?: $this->ask('Email', 'admin@localhost'))));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->error($this->t('Email inválido.', 'Invalid email.'));
                if ($this->assumeYes || !$this->interactive()) {
                    return 1;
                }
                continue;
            }
            $exists = Database::fetch('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1', [$email]);
            if ($exists !== null) {
                $this->error($this->t("Ya existe un usuario con email {$email}.", "User with email {$email} already exists."));
                if ($this->assumeYes || !$this->interactive()) {
                    return 1;
                }
                continue;
            }
            break;
        }

        while (true) {
            $password = (string) ($this->option($args, 'password') ?: $this->ask($this->t('Contraseña (mín. 8 caracteres)', 'Password (min 8 chars)'), ''));
            if (strlen($password) >= 8) {
                break;
            }
            $this->error($this->t('La contraseña debe tener al menos 8 caracteres.', 'Password must be at least 8 characters.'));
            if ($this->assumeYes || !$this->interactive()) {
                return 1;
            }
        }

        $totpSecret = null;
        $totpEnabled = 0;
        $recoveryJson = null;
        $recoveryPlain = [];

        if (!$skip2fa && $this->interactive() && !$this->assumeYes) {
            $setup2fa = $this->confirm($this->t('¿Configurar y verificar 2FA (TOTP) ahora? (recomendado)', 'Set up and verify 2FA (TOTP) now? (recommended)'), true);
            if ($setup2fa) {
                $secret = Otp::generateSecret();
                $uri = Otp::provisioningUri($secret, $email, Config::$APP_NAME);
                $this->line();
                $this->info($this->t('Escaneá este QR con Google Authenticator / Authy / 1Password, o cargá la clave a mano:', 'Scan this QR with Google Authenticator / Authy / 1Password, or type the secret:'));
                $this->line();
                echo \Core\Qr::terminal($uri);
                $this->line();
                $this->line("  Secreto: \033[1;33m" . trim(chunk_split($secret, 4, ' ')) . "\033[0m");
                $this->line("  URI:     \033[2m{$uri}\033[0m");
                $this->line();

                while (true) {
                    $code = $this->ask($this->t('Ingresá el código de 6 dígitos para verificar (o "skip" para omitir)', 'Enter 6-digit TOTP code to verify (or "skip" to skip)'), '');
                    if (strtolower($code) === 'skip') {
                        $this->warning($this->t('2FA omitido; deberá activarse desde /profile.', '2FA skipped; must be enabled from /profile.'));
                        break;
                    }
                    if (Otp::verify($secret, $code)) {
                        $totpSecret = $secret;
                        $totpEnabled = 1;
                        $recoveryPlain = Otp::generateRecoveryCodes(6);
                        $recoveryJson = json_encode(Otp::hashRecoveryCodes($recoveryPlain));
                        $this->success($this->t('Código 2FA verificado.', '2FA code verified.'));
                        break;
                    }
                    $this->error($this->t('Código TOTP incorrecto. Intentá de nuevo.', 'Invalid TOTP code. Try again.'));
                }
            }
        }

        $id = Database::insert('users', [
            'name' => $name,
            'email' => $email,
            'password' => Security::hashPassword($password),
            'role' => 'admin',
            'totp_secret' => $totpSecret,
            'totp_enabled' => $totpEnabled,
            'recovery_codes' => $recoveryJson,
        ]);

        $this->success($this->t("Administrador creado (#{$id}): {$email}", "Admin created (#{$id}): {$email}"));
        if ($recoveryPlain !== []) {
            $this->line();
            $this->warning($this->t('Guardá estos códigos de recuperación de un solo uso:', 'Save these single-use recovery codes:'));
            $this->line('  ' . implode('   ', $recoveryPlain));
        }

        return 0;
    }
}
