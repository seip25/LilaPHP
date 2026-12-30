<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Windows side of `desktop:build`: the native window (WebView2 + Windows menu), the bundled PHP and the package for the
 * Microsoft Store. It only uses tools of Windows (csc.exe, PowerShell) and, for the Store, the Windows SDK.
 *
 * @link https://seip25.github.io/LilaPHP/desktop.html#menu-nativo
 */
trait DesktopWindows
{
    /** WebView2 SDK: three Microsoft libraries that the window needs (the browser itself is part of Windows 11). */
    private const WEBVIEW2 = '1.0.3856.49';
    private const WEBVIEW2_FILES = [
        'Microsoft.Web.WebView2.Core.dll' => 'lib/net462/Microsoft.Web.WebView2.Core.dll',
        'Microsoft.Web.WebView2.WinForms.dll' => 'lib/net462/Microsoft.Web.WebView2.WinForms.dll',
        'WebView2Loader.dll' => 'runtimes/win-x64/native/WebView2Loader.dll',
    ];

    /**
     * Compiles the native window. The result is cached in desktop/host while nothing changes.
     *
     * @param string $name Name of the app.
     * @param string $version
     * @param array<int, string> $args `--webview2=<folder or .nupkg>` uses a local copy of the SDK.
     * @return string|null Folder with `<name>.exe` and its libraries, or null when it could not be built.
     */
    private function nativeWindow(string $name, string $version, array $args): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }
        $csc = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\Microsoft.NET\\Framework64\\v4.0.30319\\csc.exe';
        if (!is_file($csc)) {
            $this->warning($this->t('No está el compilador de .NET Framework 4: se usa la ventana de Edge, sin menú nativo.', 'The .NET Framework 4 compiler is missing: using the Edge window, without native menu.'));
            return null;
        }
        $dir = Config::$DIR_PROJECT . '/desktop/host';
        if (!$this->webView2Sdk($dir, $args)) {
            return null;
        }

        $source = Config::$DIR_PACKAGE . '/_core/assets/desktop/Host.cs';
        $icon = $this->desktopIcon();
        $exe = "{$dir}/" . $this->exeName($name);
        $stamp = md5($name . $version . md5_file($source) . ($icon !== null ? md5_file($icon) : '-'));
        if (is_file($exe) && trim((string) @file_get_contents($dir . '/build.stamp')) === $stamp) {
            return $dir;
        }

        $this->images($name, $icon, $dir, ['app.ico' => 0]);
        $text = static fn (string $v): string => '"' . addcslashes($v, "\\\"\r\n") . '"';
        preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $v);
        $number = ($v[1] ?? '0') . '.' . ($v[2] ?? '0') . '.' . ($v[3] ?? '0') . '.0';
        // UTF-8 with BOM: without it csc reads the name with the code page of the PC.
        file_put_contents($dir . '/Info.cs', "\xEF\xBB\xBF" . "using System.Reflection;\n[assembly: AssemblyTitle({$text($name)})]\n[assembly: AssemblyProduct({$text($name)})]\n[assembly: AssemblyVersion(\"{$number}\")]\n[assembly: AssemblyFileVersion(\"{$number}\")]\n");
        file_put_contents($dir . '/app.manifest', self::APP_MANIFEST);
        @unlink($exe);
        $w = static fn (string $path): string => str_replace('/', '\\', $path);
        [$code, $out] = $this->runQuiet([
            $csc, '/nologo', '/target:winexe', '/platform:x64', '/optimize+', '/codepage:65001', '/out:' . $w($exe),
            ...(is_file($dir . '/app.ico') ? ['/win32icon:' . $w($dir . '/app.ico')] : []),
            '/win32manifest:' . $w($dir . '/app.manifest'),
            '/r:System.Windows.Forms.dll', '/r:System.Drawing.dll', '/r:System.Web.Extensions.dll',
            '/r:' . $w($dir . '/Microsoft.Web.WebView2.Core.dll'), '/r:' . $w($dir . '/Microsoft.Web.WebView2.WinForms.dll'),
            $w($source), $w($dir . '/Info.cs'),
        ]);
        if ($code !== 0 || !is_file($exe)) {
            $this->warning($this->t('No se pudo compilar la ventana nativa: se usa la de Edge.', 'The native window could not be compiled: using the Edge one.'));
            $this->line(trim($out));
            return null;
        }
        file_put_contents($dir . '/build.stamp', $stamp);
        $this->success($this->t('Ventana nativa: ', 'Native window: ') . basename($exe) . $this->t(' (WebView2 + menú de Windows)', ' (WebView2 + Windows menu)'));
        return $dir;
    }

    /**
     * Copies the window and its libraries to the folder of the packaged app.
     *
     * @param string $host Folder returned by nativeWindow().
     * @param string $to
     * @param string $name
     * @return void
     */
    private function copyWindow(string $host, string $to, string $name): void
    {
        foreach ([$this->exeName($name), ...array_keys(self::WEBVIEW2_FILES)] as $file) {
            copy("{$host}/{$file}", "{$to}/{$file}");
        }
    }

    /**
     * File name of the program: the name of the app without the characters that Windows rejects.
     *
     * @param string $name
     * @return string
     */
    private function exeName(string $name): string
    {
        return (trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $name), ' .') ?: 'App') . '.exe';
    }

    /**
     * Leaves the WebView2 libraries in `$dir`: a local copy, or the package of nuget.org after asking. They are only
     * accepted with a valid signature of Microsoft.
     *
     * @param string $dir
     * @param array<int, string> $args
     * @return bool
     */
    private function webView2Sdk(string $dir, array $args): bool
    {
        $missing = static fn (): array => array_filter(array_keys(self::WEBVIEW2_FILES), static fn (string $f): bool => !is_file("{$dir}/{$f}"));
        if ($missing() === []) {
            return true;
        }
        @mkdir($dir, 0775, true);
        $from = (string) ($this->option($args, 'webview2') ?: '');
        $package = $from !== '' && is_file($from) ? $from : '';
        if ($from !== '' && is_dir($from)) {
            foreach (self::WEBVIEW2_FILES as $file => $inPackage) {
                foreach (["{$from}/{$inPackage}", "{$from}/{$file}", "{$from}/runtimes/win-x64/native/{$file}"] as $candidate) {
                    if (is_file($candidate)) {
                        copy($candidate, "{$dir}/{$file}");
                        break;
                    }
                }
            }
        } elseif ($package === '') {
            $url = 'https://www.nuget.org/api/v2/package/Microsoft.Web.WebView2/' . self::WEBVIEW2;
            if (!$this->confirm($this->t('La ventana con menú nativo necesita el SDK WebView2 de Microsoft (nuget.org, una sola vez). ¿Descargarlo?', 'The window with native menu needs the Microsoft WebView2 SDK (nuget.org, only once). Download it?'), true)) {
                return false;
            }
            $package = $dir . '/webview2.nupkg';
            $this->info($this->t('Descargando ', 'Downloading ') . $url);
            [$code] = $this->powershell('[Net.ServicePointManager]::SecurityProtocol = "Tls12"; $ProgressPreference = "SilentlyContinue"; Invoke-WebRequest -UseBasicParsing -Uri $env:LILA_URL -OutFile $env:LILA_OUT', ['LILA_URL' => $url, 'LILA_OUT' => $package]);
            if ($code !== 0 || !is_file($package)) {
                $this->warning($this->t('No se pudo descargar el SDK WebView2: se usa la ventana de Edge, sin menú nativo.', 'The WebView2 SDK could not be downloaded: using the Edge window, without native menu.'));
                return false;
            }
        }
        if ($package !== '') {
            // A .nupkg is a zip. PowerShell opens it without ext-zip.
            $this->powershell('Add-Type -AssemblyName System.IO.Compression.FileSystem; $zip = [IO.Compression.ZipFile]::OpenRead($env:LILA_ZIP); try { foreach ($pair in $env:LILA_FILES -split ";") { $n, $p = $pair -split "="; $e = $zip.GetEntry($p); if ($e) { [IO.Compression.ZipFileExtensions]::ExtractToFile($e, (Join-Path $env:LILA_DIR $n), $true) } } } finally { $zip.Dispose() }', [
                'LILA_ZIP' => $package,
                'LILA_DIR' => $dir,
                'LILA_FILES' => implode(';', array_map(static fn (string $f, string $p): string => "{$f}={$p}", array_keys(self::WEBVIEW2_FILES), self::WEBVIEW2_FILES)),
            ]);
            if ($package === $dir . '/webview2.nupkg') {
                @unlink($package);
            }
        }
        if ($missing() !== []) {
            $this->warning($this->t('Faltan archivos del SDK WebView2: ', 'Missing files of the WebView2 SDK: ') . implode(', ', $missing()));
            return false;
        }
        [$code, $out] = $this->powershell('foreach ($f in $env:LILA_FILES -split ";") { $s = Get-AuthenticodeSignature -LiteralPath (Join-Path $env:LILA_DIR $f); if ($s.Status -ne "Valid" -or $s.SignerCertificate.Subject -notmatch "O=Microsoft Corporation") { Write-Output $f; exit 1 } }', [
            'LILA_DIR' => $dir,
            'LILA_FILES' => implode(';', array_keys(self::WEBVIEW2_FILES)),
        ]);
        if ($code !== 0) {
            foreach (array_keys(self::WEBVIEW2_FILES) as $file) {
                @unlink("{$dir}/{$file}");
            }
            $this->error($this->t('El SDK WebView2 no tiene una firma válida de Microsoft: se descartó. ', 'The WebView2 SDK has no valid Microsoft signature: discarded. ') . trim($out));
            return false;
        }
        return true;
    }

    /**
     * Icon chosen by the project: desktop/icon.ico or desktop/icon.png (512x512).
     *
     * @return string|null
     */
    private function desktopIcon(): ?string
    {
        foreach (['desktop/icon.png', 'desktop/icon.ico', 'public/img/icon-512.png', 'public/icon-512.png'] as $file) {
            if (is_file(Config::$DIR_PROJECT . '/' . $file)) {
                return Config::$DIR_PROJECT . '/' . $file;
            }
        }
        return null;
    }

    /**
     * Draws the images of the app from its icon, or from its initial when it has none.
     *
     * @param string $name
     * @param string|null $icon
     * @param string $dir
     * @param array<string, int> $files File name => side in pixels (0 = .ico with all the sizes).
     * @return void
     */
    private function images(string $name, ?string $icon, string $dir, array $files): void
    {
        @mkdir($dir, 0775, true);
        $script = (string) file_get_contents(Config::$DIR_PACKAGE . '/_core/assets/desktop/images.ps1');
        [$code, $out] = $this->powershell($script, [
            'LILA_DIR' => $dir,
            'LILA_ICON' => (string) $icon,
            'LILA_LETTER' => mb_strtoupper(mb_substr(trim($name), 0, 1)),
            'LILA_FILES' => implode(';', array_map(static fn (string $f, int $s): string => "{$f}={$s}", array_keys($files), $files)),
        ]);
        if ($code !== 0) {
            $this->warning($this->t('No se pudieron dibujar los íconos: ', 'The icons could not be drawn: ') . trim($out));
        }
    }

    /**
     * Copies the PHP of this PC to desktop/php (only what the app needs), so the app works on PCs without PHP.
     *
     * @return bool
     */
    private function copyLocalPhp(): bool
    {
        $from = dirname(PHP_BINARY);
        if (PHP_OS_FAMILY !== 'Windows' || !is_file($from . '/php.exe') || !is_dir($from . '/ext')) {
            return false;
        }
        $minimum = Doctor::securePhpMinimum(PHP_VERSION);
        if ($minimum !== null) {
            $this->warning($this->t('No se copia el PHP de esta PC: ', 'The PHP of this PC is not copied: ') . PHP_VERSION . $this->t(" es vulnerable a PHP2Shell (hace falta {$minimum}).", " is vulnerable to PHP2Shell ({$minimum} is needed)."));
            return false;
        }
        if (!$this->confirm($this->t('desktop/php está vacía. ¿Copiar el PHP ' . PHP_VERSION . ' de esta PC para que la app funcione en PCs sin PHP?', 'desktop/php is empty. Copy the PHP ' . PHP_VERSION . ' of this PC so the app works on PCs without PHP?'), true)) {
            return false;
        }
        $to = Config::$DIR_PROJECT . '/desktop/php';
        @mkdir($to . '/ext', 0775, true);
        $libs = ['php.exe', 'license.txt', 'libcrypto-*', 'libssl-*', 'libsqlite3.dll', 'libssh2.dll', 'nghttp2.dll', 'brotli*.dll', 'libsodium.dll', 'php8.dll', 'php8ts.dll'];
        foreach ($libs as $pattern) {
            foreach (glob("{$from}/{$pattern}") ?: [] as $file) {
                copy($file, $to . '/' . basename($file));
            }
        }
        foreach (['pdo_sqlite', 'sqlite3', 'mbstring', 'openssl', 'fileinfo', 'curl', 'zip', 'gd'] as $ext) {
            if (is_file("{$from}/ext/php_{$ext}.dll")) {
                copy("{$from}/ext/php_{$ext}.dll", "{$to}/ext/php_{$ext}.dll");
            }
        }
        // PHP needs the Visual C++ runtime, which a clean Windows does not have.
        $system = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\';
        foreach (['vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll'] as $dll) {
            $source = is_file("{$from}/{$dll}") ? "{$from}/{$dll}" : $system . $dll;
            if (is_file($source)) {
                copy($source, "{$to}/{$dll}");
            }
        }
        $this->success('desktop/php/ (PHP ' . PHP_VERSION . ')');
        return true;
    }

    /**
     * `desktop:build --store`: package for the Microsoft Store (.msix). The Store signs it and delivers its updates.
     *
     * @param array<string, mixed> $cfg desktop.json.
     * @param string $version
     * @param string $distRoot
     * @param string $host Folder of the native window.
     * @param array<int, string> $args
     * @return bool
     */
    private function storePackage(array $cfg, string $version, string $distRoot, string $host, array $args): bool
    {
        $name = (string) ($cfg['name'] ?? Config::$APP_NAME);
        $store = is_array($cfg['store'] ?? null) ? $cfg['store'] : [];
        $ask = fn (string $flag, string $key, string $question): string => trim((string) ($this->option($args, $flag) ?: $this->ask($question, (string) ($store[$key] ?? ''))));
        $this->info($this->t('Datos de Partner Center → tu app → Identidad del producto:', 'Values from Partner Center → your app → Product identity:'));
        $store = [
            'identity' => $ask('store-identity', 'identity', 'Package/Identity/Name'),
            'publisher' => $ask('store-publisher', 'publisher', 'Package/Identity/Publisher (CN=...)'),
            'publisherName' => $ask('store-publisher-name', 'publisherName', 'PublisherDisplayName'),
        ];
        if (preg_match('/^[A-Za-z0-9.-]{3,50}$/', $store['identity']) !== 1 || !str_starts_with($store['publisher'], 'CN=') || $store['publisherName'] === '') {
            $this->error($this->t('Faltan datos de la Store: --store-identity=12345Empresa.App --store-publisher="CN=..." --store-publisher-name="Empresa"', 'Missing Store values: --store-identity=12345Company.App --store-publisher="CN=..." --store-publisher-name="Company"'));
            return false;
        }
        // 1.4 → 1.4.0.0: the Store reserves the fourth number and does not accept 0 as the first one.
        preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $v);
        if ((int) ($v[1] ?? 0) < 1) {
            $this->error($this->t("La Store no acepta la versión {$version}: el primer número tiene que ser 1 o más (`version` en desktop/desktop.json).", "The Store does not accept version {$version}: the first number must be 1 or more (`version` in desktop/desktop.json)."));
            return false;
        }
        $number = (int) $v[1] . '.' . (int) ($v[2] ?? 0) . '.' . (int) ($v[3] ?? 0) . '.0';
        if (!is_file($distRoot . '/php/php.exe')) {
            $this->error($this->t('El paquete de la Store tiene que incluir PHP: descomprimí PHP x64 en desktop/php y repetí.', 'The Store package must include PHP: unzip PHP x64 into desktop/php and try again.'));
            return false;
        }
        $makeappx = $this->windowsSdkTool('makeappx.exe');
        if ($makeappx === null) {
            $this->error($this->t('Falta el SDK de Windows (makeappx): winget install Microsoft.WindowsSDK.10.0.26100', 'The Windows SDK (makeappx) is missing: winget install Microsoft.WindowsSDK.10.0.26100'));
            return false;
        }
        $jsonFile = Config::$DIR_PROJECT . '/desktop/desktop.json';
        $saved = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($jsonFile)), true);
        file_put_contents($jsonFile, json_encode(['store' => $store] + (array) $saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        $dir = $distRoot . '/msix';
        BuildBinary::removeTree($dir);
        @mkdir($dir, 0775, true);
        $this->copyDirectory($distRoot . '/app', $dir . '/app');
        $this->copyDirectory($distRoot . '/php', $dir . '/php');
        $this->copyWindow($host, $dir, $name);
        // Inside the Store the app must not look for its own updates.
        $packaged = array_diff_key((array) $cfg, ['store' => 1, 'updateUrl' => 1]) + ['fromStore' => true];
        file_put_contents($dir . '/app/desktop/desktop.json', json_encode(['version' => $version] + $packaged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->images($name, $this->desktopIcon(), $dir . '/Assets', [
            'StoreLogo.png' => 50, 'Square150x150Logo.png' => 150, 'Square44x44Logo.png' => 44,
            'Square44x44Logo.targetsize-256_altform-unplated.png' => 256, 'Square44x44Logo.targetsize-48_altform-unplated.png' => 48,
            'Square44x44Logo.targetsize-32_altform-unplated.png' => 32, 'Square44x44Logo.targetsize-24_altform-unplated.png' => 24,
            'Square44x44Logo.targetsize-16_altform-unplated.png' => 16,
        ]);
        file_put_contents($dir . '/AppxManifest.xml', $this->storeManifest($name, $number, $store, (string) ($cfg['description'] ?? $name)));
        $this->storeIndex($dir);

        $output = $distRoot . '/' . (string) ($cfg['slug'] ?? 'app') . "-{$version}.msix";
        [$code, $out] = $this->runQuiet([$makeappx, 'pack', '/o', '/d', $dir, '/p', $output]);
        if ($code !== 0 || !is_file($output)) {
            $this->error('makeappx: ' . implode("\n   ", array_slice(preg_grep('/error/i', explode("\n", $out)) ?: [$out], -5)));
            return false;
        }
        $this->success('dist/desktop/' . basename($output) . ' (' . round(filesize($output) / 1048576, 1) . ' MB)');
        $this->info($this->t('Subilo en Partner Center → Paquetes. La Store lo firma y entrega las actualizaciones; no hace falta certificado.', 'Upload it in Partner Center → Packages. The Store signs it and delivers the updates; no certificate is needed.'));
        return true;
    }

    /**
     * AppxManifest.xml of a normal desktop program (full trust).
     *
     * @param string $name
     * @param string $number Version with four numbers.
     * @param array{identity: string, publisher: string, publisherName: string} $store
     * @param string $description
     * @return string
     */
    private function storeManifest(string $name, string $number, array $store, string $description): string
    {
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $lang = ['en' => 'en-US', 'pt-br' => 'pt-BR'][Config::$APP_LANG] ?? 'es-ES';
        return <<<XML
<?xml version="1.0" encoding="utf-8"?>
<Package xmlns="http://schemas.microsoft.com/appx/manifest/foundation/windows10"
         xmlns:uap="http://schemas.microsoft.com/appx/manifest/uap/windows10"
         xmlns:rescap="http://schemas.microsoft.com/appx/manifest/foundation/windows10/restrictedcapabilities"
         IgnorableNamespaces="uap rescap">
  <Identity Name="{$x($store['identity'])}" Publisher="{$x($store['publisher'])}" Version="{$number}" ProcessorArchitecture="x64" />
  <Properties>
    <DisplayName>{$x($name)}</DisplayName>
    <PublisherDisplayName>{$x($store['publisherName'])}</PublisherDisplayName>
    <Logo>Assets\\StoreLogo.png</Logo>
  </Properties>
  <Resources>
    <Resource Language="{$lang}" />
  </Resources>
  <Dependencies>
    <TargetDeviceFamily Name="Windows.Desktop" MinVersion="10.0.17763.0" MaxVersionTested="10.0.26100.0" />
  </Dependencies>
  <Capabilities>
    <Capability Name="internetClient" />
    <rescap:Capability Name="runFullTrust" />
  </Capabilities>
  <Applications>
    <Application Id="App" Executable="{$x($this->exeName($name))}" EntryPoint="Windows.FullTrustApplication">
      <uap:VisualElements DisplayName="{$x($name)}" Description="{$x($description)}" BackgroundColor="transparent"
                          Square150x150Logo="Assets\\Square150x150Logo.png" Square44x44Logo="Assets\\Square44x44Logo.png" />
    </Application>
  </Applications>
</Package>

XML;
    }

    /**
     * resources.pri: without this index Windows ignores the small icons of the taskbar.
     *
     * @param string $dir
     * @return void
     */
    private function storeIndex(string $dir): void
    {
        $makepri = $this->windowsSdkTool('makepri.exe');
        if ($makepri === null) {
            return;
        }
        // Only the images: with the whole app the index would list thousands of files.
        $work = $dir . '.pri';
        BuildBinary::removeTree($work);
        $this->copyDirectory($dir . '/Assets', $work . '/root/Assets');
        copy($dir . '/AppxManifest.xml', $work . '/root/AppxManifest.xml');
        $this->runQuiet([$makepri, 'createconfig', '/cf', $work . '/config.xml', '/dq', 'es-ES', '/o']);
        $this->runQuiet([$makepri, 'new', '/pr', $work . '/root', '/cf', $work . '/config.xml', '/of', $work . '/resources.pri', '/o']);
        if (is_file($work . '/resources.pri')) {
            copy($work . '/resources.pri', $dir . '/resources.pri');
        }
        BuildBinary::removeTree($work);
    }

    /**
     * Program of the Windows SDK, newest version first.
     *
     * @param string $tool
     * @return string|null
     */
    private function windowsSdkTool(string $tool): ?string
    {
        $found = glob((getenv('ProgramFiles(x86)') ?: 'C:\\Program Files (x86)') . '\\Windows Kits\\10\\bin\\10.*\\x64\\' . $tool) ?: [];
        natsort($found);
        return $found !== [] ? (string) end($found) : null;
    }

    /**
     * Runs a program without a shell and returns its exit code and output.
     *
     * @param array<int, string> $command
     * @param array<string, string> $env Extra environment variables.
     * @return array{0: int, 1: string}
     */
    private function runQuiet(array $command, array $env = []): array
    {
        $proc = proc_open($command, [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env === [] ? null : $env + getenv());
        if (!is_resource($proc)) {
            return [1, ''];
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($proc), $out];
    }

    /**
     * Runs a PowerShell script. Values travel as environment variables: nothing is quoted inside the script.
     *
     * @param string $script
     * @param array<string, string> $env
     * @return array{0: int, 1: string}
     */
    private function powershell(string $script, array $env = []): array
    {
        $script = "\$ErrorActionPreference = 'Stop'\n" . $script;
        $encoded = base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
        return $this->runQuiet(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', $encoded], $env);
    }

    /** Sharp text on every monitor and modern controls. */
    private const APP_MANIFEST = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<assembly manifestVersion="1.0" xmlns="urn:schemas-microsoft-com:asm.v1">
  <trustInfo xmlns="urn:schemas-microsoft-com:asm.v2"><security><requestedPrivileges xmlns="urn:schemas-microsoft-com:asm.v3"><requestedExecutionLevel level="asInvoker" uiAccess="false" /></requestedPrivileges></security></trustInfo>
  <compatibility xmlns="urn:schemas-microsoft-com:compatibility.v1"><application><supportedOS Id="{8e0f7a12-bfb3-4fe8-b9a5-48fd50a15a9a}" /></application></compatibility>
  <application xmlns="urn:schemas-microsoft-com:asm.v3"><windowsSettings>
    <dpiAware xmlns="http://schemas.microsoft.com/SMI/2005/WindowsSettings">true/PM</dpiAware>
    <dpiAwareness xmlns="http://schemas.microsoft.com/SMI/2016/WindowsSettings">PerMonitorV2, PerMonitor</dpiAwareness>
  </windowsSettings></application>
  <dependency><dependentAssembly><assemblyIdentity type="win32" name="Microsoft.Windows.Common-Controls" version="6.0.0.0" processorArchitecture="*" publicKeyToken="6595b64144ccf1df" language="*" /></dependentAssembly></dependency>
</assembly>

XML;
}
