// LilaPHP desktop window: WebView2 + native Windows menu.
// `desktop:build` compiles it with the C# compiler that ships with Windows (csc.exe, C# 5): no Visual Studio, Rust or Go.
//
// It starts `php app\desktop\launcher.php --host`, reads one line with the address, the token and the menu, and closes the
// launcher's stdin on exit: that stops the PHP server, also when this program is killed.
using System;
using System.Collections;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace LilaDesktop
{
    static class Native
    {
        [DllImport("user32.dll", CharSet = CharSet.Unicode)] public static extern int RegisterWindowMessage(string name);
        [DllImport("user32.dll")] public static extern bool PostMessage(IntPtr hwnd, int msg, IntPtr w, IntPtr l);
        [DllImport("user32.dll")] public static extern bool SetForegroundWindow(IntPtr hwnd);
        [DllImport("user32.dll")] public static extern bool AllowSetForegroundWindow(int pid);
        [DllImport("dwmapi.dll")] public static extern int DwmSetWindowAttribute(IntPtr hwnd, int attr, ref int value, int size);
        public static readonly IntPtr Broadcast = new IntPtr(0xffff);
    }

    static class Program
    {
        public static bool Dev;

        [STAThread]
        static void Main(string[] args)
        {
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            string root = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\');
            string launcher = Path.Combine(root, @"app\desktop\launcher.php");
            string php = null;
            foreach (string arg in args)
            {
                if (arg == "--dev") Dev = true;
                if (arg.StartsWith("--launcher=")) launcher = arg.Substring(11);
                if (arg.StartsWith("--php=")) php = arg.Substring(6);
            }
            if (php == null)
            {
                string bundled = Path.Combine(root, @"php\php.exe");
                php = File.Exists(bundled) ? bundled : "php.exe";
            }
            if (!File.Exists(launcher))
            {
                MessageBox.Show(launcher, "LilaPHP", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            Dictionary<string, object> config = Json.File(Path.Combine(Path.GetDirectoryName(launcher), "desktop.json"));
            string name = Json.Str(config, "name", "LilaApp");
            string slug = Json.Str(config, "slug", name) + (Dev ? "-dev" : "");
            int show = Native.RegisterWindowMessage("LilaPHP.Show." + slug);
            bool first;
            using (Mutex mutex = new Mutex(true, @"Local\LilaPHP." + slug, out first))
            {
                if (!first)
                {
                    // Already open: bring that window to the front instead of starting another server.
                    Native.AllowSetForegroundWindow(-1);
                    Native.PostMessage(Native.Broadcast, show, IntPtr.Zero, IntPtr.Zero);
                    return;
                }
                Application.Run(new MainForm(name, php, launcher, config, show));
                GC.KeepAlive(mutex);
            }
        }
    }

    static class Json
    {
        static readonly JavaScriptSerializer Parser = new JavaScriptSerializer { MaxJsonLength = int.MaxValue };

        public static Dictionary<string, object> Parse(string text)
        {
            try { return Parser.DeserializeObject(text) as Dictionary<string, object> ?? new Dictionary<string, object>(); }
            catch (ArgumentException) { return new Dictionary<string, object>(); }
        }

        public static Dictionary<string, object> File(string path)
        {
            try { return Parse(System.IO.File.ReadAllText(path, Encoding.UTF8)); }
            catch (IOException) { return new Dictionary<string, object>(); }
        }

        public static string Write(object value) { return Parser.Serialize(value); }

        public static string Str(Dictionary<string, object> map, string key, string fallback)
        {
            object value;
            return map != null && map.TryGetValue(key, out value) && value != null && value.ToString() != "" ? value.ToString() : fallback;
        }

        public static int Int(Dictionary<string, object> map, string key, int fallback)
        {
            int value;
            return int.TryParse(Str(map, key, ""), out value) ? value : fallback;
        }

        public static Dictionary<string, object> Map(Dictionary<string, object> map, string key)
        {
            object value;
            return map != null && map.TryGetValue(key, out value) ? value as Dictionary<string, object> : null;
        }
    }

    sealed class MainForm : Form
    {
        readonly string appName;
        readonly int showMessage;
        readonly Label status;
        readonly Dictionary<Keys, Dictionary<string, object>> shortcuts = new Dictionary<Keys, Dictionary<string, object>>();
        Process php;
        WebView2 web;
        Dictionary<string, object> info = new Dictionary<string, object>();
        Dictionary<string, object> texts = new Dictionary<string, object>();
        string baseUrl = "";
        string token = "";
        string dataDir = "";
        FormBorderStyle normalBorder;
        FormWindowState normalState;
        bool fullscreen;
        bool closing;

        public MainForm(string name, string phpExe, string launcher, Dictionary<string, object> config, int show)
        {
            appName = name;
            showMessage = show;
            Text = name;
            AutoScaleMode = AutoScaleMode.Dpi;
            StartPosition = FormStartPosition.CenterScreen;
            Rectangle area = Screen.PrimaryScreen.WorkingArea;
            Size = new Size(Math.Min(Json.Int(config, "width", 1280), area.Width), Math.Min(Json.Int(config, "height", 820), area.Height));
            MinimumSize = new Size(480, 360);
            bool dark = IsDark();
            BackColor = dark ? Color.FromArgb(24, 27, 34) : Color.FromArgb(246, 247, 249);
            try { Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath); } catch (ArgumentException) { }
            status = new Label
            {
                Dock = DockStyle.Fill,
                TextAlign = ContentAlignment.MiddleCenter,
                Text = name + "…",
                Font = new Font("Segoe UI", 14F),
                ForeColor = dark ? Color.FromArgb(170, 178, 195) : Color.FromArgb(90, 98, 115)
            };
            Controls.Add(status);
            Load += delegate { Start(phpExe, launcher); };
        }

        static bool IsDark()
        {
            object value = Microsoft.Win32.Registry.GetValue(@"HKEY_CURRENT_USER\Software\Microsoft\Windows\CurrentVersion\Themes\Personalize", "AppsUseLightTheme", 1);
            return value is int && (int)value == 0;
        }

        protected override void OnHandleCreated(EventArgs e)
        {
            base.OnHandleCreated(e);
            int dark = IsDark() ? 1 : 0;
            try { Native.DwmSetWindowAttribute(Handle, 20, ref dark, 4); } catch (DllNotFoundException) { }
        }

        protected override void WndProc(ref Message m)
        {
            if (showMessage != 0 && m.Msg == showMessage)
            {
                if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Normal;
                Native.SetForegroundWindow(Handle);
                return;
            }
            base.WndProc(ref m);
        }

        string T(string key, string fallback) { return Json.Str(texts, key, fallback); }

        // ------------------------------------------------------------ PHP

        void Start(string phpExe, string launcher)
        {
            string ini = Path.Combine(Path.GetDirectoryName(Path.GetFullPath(phpExe)) ?? "", "php.ini");
            string ext = Path.Combine(Path.GetDirectoryName(Path.GetFullPath(phpExe)) ?? "", "ext");
            StringBuilder arguments = new StringBuilder();
            if (Path.IsPathRooted(phpExe) && File.Exists(ini)) arguments.AppendFormat("-c \"{0}\" ", ini);
            if (Path.IsPathRooted(phpExe) && Directory.Exists(ext)) arguments.AppendFormat("-d \"extension_dir={0}\" ", ext);
            arguments.AppendFormat("\"{0}\" --host{1}", launcher, Program.Dev ? " --dev" : "");
            ProcessStartInfo start = new ProcessStartInfo(phpExe, arguments.ToString())
            {
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardInput = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                StandardOutputEncoding = Encoding.UTF8,
                WorkingDirectory = Path.GetDirectoryName(Path.GetDirectoryName(Path.GetFullPath(launcher)))
            };
            start.EnvironmentVariables["LILA_HOST_EXE"] = Application.ExecutablePath;
            StringBuilder errors = new StringBuilder();
            try
            {
                php = Process.Start(start);
                // Read it always: a full pipe would block PHP.
                php.ErrorDataReceived += delegate(object s, DataReceivedEventArgs e) { if (e.Data != null && errors.Length < 4000) errors.AppendLine(e.Data); };
                php.BeginErrorReadLine();
            }
            catch (System.ComponentModel.Win32Exception)
            {
                Fail("PHP no encontrado / PHP not found: " + phpExe);
                return;
            }
            Task.Factory.StartNew(delegate
            {
                string line, ready = null;
                while ((line = php.StandardOutput.ReadLine()) != null)
                {
                    if (line.StartsWith("LILA_HOST ")) { ready = line.Substring(10); break; }
                    lock (errors) { if (errors.Length < 4000) errors.AppendLine(line); }
                }
                if (closing) return;
                BeginInvoke((MethodInvoker)delegate
                {
                    if (ready == null) Fail(errors.ToString());
                    else Ready(Json.Parse(ready));
                });
                while (php.StandardOutput.ReadLine() != null) { }
            }, TaskCreationOptions.LongRunning);
        }

        void Fail(string detail)
        {
            MessageBox.Show(this, "No se pudo iniciar la aplicación.\nThe application could not start.\n\n" + detail.Trim(), appName, MessageBoxButtons.OK, MessageBoxIcon.Error);
            Close();
        }

        async void Ready(Dictionary<string, object> data)
        {
            info = data;
            baseUrl = Json.Str(data, "base", "");
            token = Json.Str(data, "token", "");
            dataDir = Json.Str(data, "dataDir", "");
            texts = Json.Map(data, "texts") ?? new Dictionary<string, object>();
            RestoreWindow();
            BuildMenu();
            try
            {
                CoreWebView2EnvironmentOptions options = new CoreWebView2EnvironmentOptions { Language = Json.Str(data, "lang", "es") };
                CoreWebView2Environment environment = await CoreWebView2Environment.CreateAsync(null, Path.Combine(dataDir, "webview2"), options);
                web = new WebView2 { Dock = DockStyle.Fill, DefaultBackgroundColor = BackColor };
                Controls.Add(web);
                await web.EnsureCoreWebView2Async(environment);
            }
            catch (WebView2RuntimeNotFoundException)
            {
                if (MessageBox.Show(this, T("noWebView", "Microsoft Edge WebView2 is missing. Open its download page?"), appName, MessageBoxButtons.YesNo, MessageBoxIcon.Warning) == DialogResult.Yes)
                {
                    OpenExternal("https://developer.microsoft.com/microsoft-edge/webview2/");
                }
                Close();
                return;
            }
            Prepare(web);
            web.KeyDown += OnWebKey;
            web.CoreWebView2.DocumentTitleChanged += delegate
            {
                string title = web.CoreWebView2.DocumentTitle;
                Text = title == "" || title == appName || title.StartsWith("http") || title.StartsWith("127.0.0.1") ? appName : title;
            };
            web.CoreWebView2.NavigationCompleted += delegate { if (status.Visible) { status.Visible = false; web.BringToFront(); web.Focus(); } };
            web.CoreWebView2.Navigate(Json.Str(data, "url", baseUrl + "/"));
            if (Json.Str(data, "autoCheck", "") == "True") CheckUpdate(true);
        }

        // ------------------------------------------------------------ Web

        void Prepare(WebView2 view)
        {
            CoreWebView2Settings settings = view.CoreWebView2.Settings;
            settings.AreDevToolsEnabled = Program.Dev;
            settings.IsStatusBarEnabled = false;
            settings.AreHostObjectsAllowed = false;
            settings.IsPasswordAutosaveEnabled = false;
            // Only the app lives in this window: any other site opens in the user's browser.
            view.CoreWebView2.NavigationStarting += delegate(object s, CoreWebView2NavigationStartingEventArgs e)
            {
                if (!IsApp(e.Uri) && e.Uri != "about:blank" && !e.Uri.StartsWith("data:") && !e.Uri.StartsWith("blob:" + baseUrl))
                {
                    e.Cancel = true;
                    OpenExternal(e.Uri);
                }
            };
            view.CoreWebView2.NewWindowRequested += delegate(object s, CoreWebView2NewWindowRequestedEventArgs e)
            {
                e.Handled = true;
                if (IsApp(e.Uri)) OpenDialog(e.Uri, appName, 1000, 720);
                else OpenExternal(e.Uri);
            };
        }

        bool IsApp(string url)
        {
            return url == baseUrl || url.StartsWith(baseUrl + "/") || url.StartsWith(baseUrl + "?");
        }

        static void OpenExternal(string url)
        {
            Uri uri;
            if (!Uri.TryCreate(url, UriKind.Absolute, out uri)) return;
            // Never let a page run programs or open files of the PC.
            if (Array.IndexOf(new[] { "http", "https", "mailto", "tel", "ms-windows-store" }, uri.Scheme) < 0) return;
            try { Process.Start(new ProcessStartInfo(uri.AbsoluteUri) { UseShellExecute = true }); } catch (System.ComponentModel.Win32Exception) { }
        }

        async void OpenDialog(string url, string title, int width, int height)
        {
            Form dialog = new Form { Text = title, Icon = Icon, StartPosition = FormStartPosition.CenterParent, Size = new Size(width, height), BackColor = BackColor, ShowInTaskbar = false, MinimizeBox = false, KeyPreview = true };
            WebView2 view = new WebView2 { Dock = DockStyle.Fill, DefaultBackgroundColor = BackColor };
            dialog.Controls.Add(view);
            dialog.KeyDown += delegate(object s, KeyEventArgs e) { if (e.KeyCode == Keys.Escape) dialog.Close(); };
            view.KeyDown += delegate(object s, KeyEventArgs e) { if (e.KeyCode == Keys.Escape) dialog.Close(); };
            dialog.HandleCreated += delegate { int dark = IsDark() ? 1 : 0; Native.DwmSetWindowAttribute(dialog.Handle, 20, ref dark, 4); };
            dialog.Show(this);
            await view.EnsureCoreWebView2Async(web.CoreWebView2.Environment);
            if (dialog.IsDisposed) return;
            Prepare(view);
            view.CoreWebView2.Navigate(url);
        }

        // ------------------------------------------------------------ Menu

        void BuildMenu()
        {
            object raw;
            object[] menus = info.TryGetValue("menu", out raw) ? raw as object[] : null;
            if (menus == null || menus.Length == 0) return;
            MainMenu main = new MainMenu();
            foreach (object entry in menus)
            {
                Dictionary<string, object> top = entry as Dictionary<string, object>;
                if (top == null) continue;
                MenuItem parent = new MenuItem(Json.Str(top, "label", "?"));
                object items;
                foreach (object item in (top.TryGetValue("items", out items) ? items as object[] : null) ?? new object[0])
                {
                    Dictionary<string, object> def = item as Dictionary<string, object>;
                    if (def == null) { parent.MenuItems.Add("-"); continue; }
                    string shortcut = Json.Str(def, "shortcut", "");
                    MenuItem child = new MenuItem(Json.Str(def, "label", "?") + (shortcut != "" ? "\t" + shortcut.Replace("Plus", "+").Replace("Left", "←").Replace("Right", "→") : ""));
                    child.Click += delegate { Run(def); };
                    parent.MenuItems.Add(child);
                    Keys keys = ParseKeys(shortcut);
                    // The browser already does copy, paste, undo...
                    if (keys != Keys.None && !IsEdit(Json.Str(def, "action", ""))) shortcuts[keys] = def;
                }
                main.MenuItems.Add(parent);
            }
            Menu = main;
        }

        static bool IsEdit(string action)
        {
            return Array.IndexOf(new[] { "undo", "redo", "cut", "copy", "paste", "selectAll" }, action) >= 0;
        }

        static Keys ParseKeys(string shortcut)
        {
            Keys keys = Keys.None;
            foreach (string part in shortcut.Split(new[] { '+' }, StringSplitOptions.RemoveEmptyEntries))
            {
                string p = part.Trim();
                Keys key;
                switch (p.ToLowerInvariant())
                {
                    case "ctrl": keys |= Keys.Control; break;
                    case "alt": keys |= Keys.Alt; break;
                    case "shift": case "mayús": keys |= Keys.Shift; break;
                    case "plus": keys |= Keys.Oemplus; break;
                    case "-": keys |= Keys.OemMinus; break;
                    case ",": keys |= Keys.Oemcomma; break;
                    case "←": keys |= Keys.Left; break;
                    case "→": keys |= Keys.Right; break;
                    default:
                        if (p.Length == 1 && char.IsDigit(p[0])) p = "D" + p;
                        if (Enum.TryParse(p, true, out key)) keys |= key;
                        break;
                }
            }
            // "Ctrl+" alone is not a shortcut.
            return (keys & Keys.KeyCode) == Keys.None ? Keys.None : keys;
        }

        bool HandleKey(Keys keys)
        {
            if (keys == Keys.Escape && fullscreen) { ToggleFullscreen(); return true; }
            Dictionary<string, object> def;
            if (!shortcuts.TryGetValue(keys, out def)) return false;
            BeginInvoke((MethodInvoker)delegate { Run(def); });
            return true;
        }

        void OnWebKey(object sender, KeyEventArgs e) { if (HandleKey(e.KeyData)) e.Handled = true; }

        protected override bool ProcessCmdKey(ref Message msg, Keys keyData)
        {
            return HandleKey(keyData) || base.ProcessCmdKey(ref msg, keyData);
        }

        void Run(Dictionary<string, object> item)
        {
            if (web == null || web.CoreWebView2 == null) return;
            string route = Json.Str(item, "route", "");
            if (route.StartsWith("/")) { web.CoreWebView2.Navigate(baseUrl + route); return; }
            string url = Json.Str(item, "url", "");
            if (url != "") { OpenExternal(url); return; }
            string action = Json.Str(item, "action", "");
            switch (action)
            {
                case "home": web.CoreWebView2.Navigate(baseUrl + Json.Str(info, "startUrl", "/")); break;
                case "back": if (web.CanGoBack) web.GoBack(); break;
                case "forward": if (web.CanGoForward) web.GoForward(); break;
                case "reload": web.Reload(); break;
                case "print": web.CoreWebView2.ShowPrintUI(); break;
                case "zoomIn": web.ZoomFactor = Math.Min(3, web.ZoomFactor + 0.1); break;
                case "zoomOut": web.ZoomFactor = Math.Max(0.4, web.ZoomFactor - 0.1); break;
                case "zoomReset": web.ZoomFactor = 1; break;
                case "fullscreen": ToggleFullscreen(); break;
                case "devtools": web.CoreWebView2.OpenDevToolsWindow(); break;
                case "data": try { Process.Start("explorer.exe", "\"" + dataDir + "\""); } catch (System.ComponentModel.Win32Exception) { } break;
                case "backup": Backup(); break;
                case "update": CheckUpdate(false); break;
                case "manual": OpenDialog(baseUrl + "/_lila/desktop/manual?format=page", Json.Str(item, "title", appName), 860, 720); break;
                case "about": OpenDialog(baseUrl + "/_lila/desktop/about?format=page", Json.Str(item, "title", appName), 520, 560); break;
                case "quit": Close(); break;
                default: if (IsEdit(action)) Edit(action); break;
            }
        }

        async void Edit(string command)
        {
            web.Focus();
            // The same command as the keyboard shortcut, also for fields of a password or an editor.
            await web.CoreWebView2.CallDevToolsProtocolMethodAsync("Input.dispatchKeyEvent",
                "{\"type\":\"rawKeyDown\",\"key\":\"F24\",\"windowsVirtualKeyCode\":135,\"commands\":[\"" + command + "\"]}");
            await web.CoreWebView2.CallDevToolsProtocolMethodAsync("Input.dispatchKeyEvent", "{\"type\":\"keyUp\",\"key\":\"F24\",\"windowsVirtualKeyCode\":135}");
        }

        void ToggleFullscreen()
        {
            fullscreen = !fullscreen;
            if (fullscreen)
            {
                normalBorder = FormBorderStyle;
                normalState = WindowState;
                hiddenMenu = Menu;
                Menu = null;
                WindowState = FormWindowState.Normal;
                FormBorderStyle = FormBorderStyle.None;
                WindowState = FormWindowState.Maximized;
            }
            else
            {
                FormBorderStyle = normalBorder;
                WindowState = normalState;
                Menu = hiddenMenu;
            }
        }
        MainMenu hiddenMenu;

        // ------------------------------------------------------------ Backup and updates

        /// <summary>Calls an internal endpoint. The token in a header replaces the CSRF token of the pages.</summary>
        Task<Dictionary<string, object>> Call(string path, bool post)
        {
            return Task.Factory.StartNew(delegate
            {
                try
                {
                    HttpWebRequest request = (HttpWebRequest)WebRequest.Create(baseUrl + path);
                    request.Proxy = null;
                    request.Timeout = post ? 600000 : 20000;
                    request.Headers["X-Desktop-Token"] = token;
                    if (post) { request.Method = "POST"; request.ContentLength = 0; }
                    using (WebResponse response = request.GetResponse())
                    using (StreamReader reader = new StreamReader(response.GetResponseStream(), Encoding.UTF8)) return Json.Parse(reader.ReadToEnd());
                }
                catch (WebException e)
                {
                    if (e.Response == null) return new Dictionary<string, object> { { "status", "error" }, { "reason", e.Message } };
                    using (StreamReader reader = new StreamReader(e.Response.GetResponseStream(), Encoding.UTF8)) return Json.Parse(reader.ReadToEnd());
                }
            });
        }

        async void Backup()
        {
            Dictionary<string, object> result = await Call("/_lila/desktop/backup", true);
            string path = Json.Str(result, "path", "");
            if (path == "") { MessageBox.Show(this, T("backupError", "The backup could not be created."), appName, MessageBoxButtons.OK, MessageBoxIcon.Warning); return; }
            if (MessageBox.Show(this, T("backupDone", "Backup created. Open its folder?") + "\n\n" + path, appName, MessageBoxButtons.YesNo, MessageBoxIcon.Information) == DialogResult.Yes)
            {
                Process.Start("explorer.exe", "/select,\"" + path.Replace('/', '\\') + "\"");
            }
        }

        async void CheckUpdate(bool silent)
        {
            if (Json.Str(info, "store", "") == "True") { OpenExternal("ms-windows-store://downloadsandupdates"); return; }
            if (silent) await Task.Delay(4000);
            Dictionary<string, object> found = await Call("/_lila/desktop/check-update", false);
            if (IsDisposed || closing) return;
            if (Json.Str(found, "available", "") != "True")
            {
                bool failed = Json.Str(found, "offline", "") == "True" || Json.Str(found, "status", "") == "error" || Json.Str(found, "reason", "") == "invalid_manifest";
                if (!silent) MessageBox.Show(this, failed ? T("updateOffline", "Could not check for updates.") : T("updateNone", "You have the latest version."), appName, MessageBoxButtons.OK, failed ? MessageBoxIcon.Warning : MessageBoxIcon.Information);
                return;
            }
            // The automatic check can appear while the user types: Enter must not accept it.
            MessageBoxDefaultButton button = silent ? MessageBoxDefaultButton.Button2 : MessageBoxDefaultButton.Button1;
            string notes = Json.Str(found, "notes", "");
            if (MessageBox.Show(this, T("updateFound", "New version available:") + " " + Json.Str(found, "latest", "") + (notes != "" ? "\n\n" + notes : "") + "\n\n" + T("updateAsk", "Download it now?"),
                appName, MessageBoxButtons.YesNo, MessageBoxIcon.Information, button) != DialogResult.Yes) return;
            Text = appName + " · " + T("updateDownloading", "Downloading the update…");
            Dictionary<string, object> result = await Call("/_lila/desktop/update", true);
            Text = appName;
            if (Json.Str(result, "status", "") != "ready")
            {
                MessageBox.Show(this, T("updateError", "The update could not be downloaded.") + "\n" + Json.Str(result, "reason", ""), appName, MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return;
            }
            if (MessageBox.Show(this, T("updateReady", "The update is installed when the window closes. Close it now?"), appName, MessageBoxButtons.YesNo, MessageBoxIcon.Question, button) == DialogResult.Yes) Close();
        }

        // ------------------------------------------------------------ Window

        string WindowFile { get { return Path.Combine(dataDir, "window.json"); } }

        void RestoreWindow()
        {
            Dictionary<string, object> saved = Json.File(WindowFile);
            Rectangle bounds = new Rectangle(Json.Int(saved, "x", 0), Json.Int(saved, "y", 0), Json.Int(saved, "w", 0), Json.Int(saved, "h", 0));
            if (bounds.Width < MinimumSize.Width || bounds.Height < MinimumSize.Height) return;
            // The monitor where it was may be disconnected.
            foreach (Screen screen in Screen.AllScreens)
            {
                Rectangle visible = Rectangle.Intersect(screen.WorkingArea, bounds);
                if (visible.Width < 200 || visible.Height < 100) continue;
                Bounds = bounds;
                if (Json.Str(saved, "max", "") == "True") WindowState = FormWindowState.Maximized;
                return;
            }
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            base.OnFormClosing(e);
            if (e.Cancel || closing) return;
            closing = true;
            if (fullscreen) ToggleFullscreen();
            if (dataDir != "")
            {
                Rectangle b = WindowState == FormWindowState.Normal ? Bounds : RestoreBounds;
                try { File.WriteAllText(WindowFile, Json.Write(new { x = b.X, y = b.Y, w = b.Width, h = b.Height, max = WindowState == FormWindowState.Maximized })); }
                catch (IOException) { }
                catch (UnauthorizedAccessException) { }
            }
            if (web != null) web.Dispose();
            if (php != null)
            {
                // End of its input: the launcher stops the server and installs the pending update.
                try { php.StandardInput.Close(); } catch (IOException) { } catch (InvalidOperationException) { }
            }
        }
    }
}
