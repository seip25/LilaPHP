/* LilaPHP docs: header, sidebar, TOC, search, code blocks, theme. No dependencies besides highlight.js. */
(function () {
  "use strict";

  const NAV = [
    {
      group: "Empezar",
      items: [
        { title: "Introducción", href: "index.html", keys: "inicio instalar instalación estructura ui app/ui quick start" },
        { title: "Tutorial: tu primera app", href: "tutorial.html", keys: "tutorial crud paso a paso login panel admin" },
      ],
    },
    {
      group: "Guía",
      items: [
        { title: "Páginas y acciones", href: "pages.html", keys: "page action validate fail redirect old field_error params layout seo cache desktop only" },
        { title: "Rutas y APIs", href: "routes.html", keys: "routes api request response json 405 middleware rest webhooks v1 colisiones" },
        { title: "Bluebird: SPA sin JS", href: "frontend.html", keys: "bluebird spa navegación data-bb-form data-bb-action prefetch toast top layer modal tailwind react vite x-react islands drawer" },
        { title: "Componentes UI", href: "components.html", keys: "x-auth-card x-admin-auth-card x-app-shell x-page-header íconos svg temas theme lila shadcn bootstrap tailwind autocompletado vscode ide ui x-components x-button x-card x-form x-input x-select datatable carousel modal drawer tabs form input button card" },
        { title: "Base de datos y modelos", href: "database.html", keys: "db sqlite mysql modelos migrate migraciones plan auto_migrate tablequery export csv validación" },
        { title: "Auth, sesiones y seguridad", href: "security.html", keys: "webhook firma origen origin auth login sesión csrf rate limit cifrado jwt api key otp 2fa totp profile admin admin:init admin:create metricas cache roles permisos can" },
      ],
    },
    {
      group: "Producción",
      items: [
        { title: "Deploy en VPS", href: "deploy.html", keys: "server:setup setup mysql postgresql redis extensiones apcu no-ssh websocket max_children deploy deploy:init deploy:push rollback ssh-key no-certbot systemd nginx certbot https frankenphp php-fpm ondemand vps update backup" },
        { title: "Escritorio y binario", href: "desktop.html", keys: "microsoft store msix menú nativo webview2 exe actualizaciones desktop escritorio desktop:dev desktop:build .secrets routes.php desktop_include manual.md about.md seed.php launcher edge chrome tauri binario frankenphp embed offline sqlite autologin react" },
      ],
    },
    {
      group: "Referencia",
      items: [
        { title: "CLI", href: "cli.html", keys: "server:setup setup cli comandos init theme ide admin:init admin:create react:init make dev serve migrate deploy desktop" },
        { title: "Helpers, .env y utilidades", href: "reference.html", keys: "websocket ws workerman apcu redis helpers env secrets desktop_include config admin desktop cache colas task http ai upload logger mail smtp vite react_island" },
      ],
    },
  ];

  const pages = NAV.flatMap((g) => g.items);
  const current = (location.pathname.split("/").pop() || "index.html").replace(/^$/, "index.html");

  // ---------- Theme ----------
  const root = document.documentElement;
  const setTheme = (t) => {
    root.setAttribute("data-theme", t);
    try { localStorage.setItem("lila-docs-theme", t); } catch (e) { }
  };

  // ---------- Header ----------
  const icons = {
    search: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>',
    theme: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>',
    github: '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 .5a11.5 11.5 0 0 0-3.6 22.4c.6.1.8-.3.8-.6v-2c-3.2.7-3.9-1.5-3.9-1.5-.5-1.3-1.3-1.7-1.3-1.7-1-.7.1-.7.1-.7 1.2.1 1.8 1.2 1.8 1.2 1 1.8 2.8 1.3 3.5 1 .1-.8.4-1.3.7-1.6-2.6-.3-5.3-1.3-5.3-5.7 0-1.3.5-2.3 1.2-3.1-.1-.3-.5-1.5.1-3.1 0 0 1-.3 3.2 1.2a11 11 0 0 1 5.8 0c2.2-1.5 3.2-1.2 3.2-1.2.6 1.6.2 2.8.1 3.1.8.8 1.2 1.8 1.2 3.1 0 4.4-2.7 5.4-5.3 5.7.4.4.8 1.1.8 2.2v3.2c0 .3.2.7.8.6A11.5 11.5 0 0 0 12 .5z"/></svg>',
    menu: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16"/></svg>',
  };

  const header = document.getElementById("d-header");
  if (header) {
    header.className = "d-header";
    header.innerHTML = `
      <button class="d-icon-btn d-menu-btn" id="d-menu" aria-label="Menú">${icons.menu}</button>
      <a class="d-brand" href="index.html"><img src="assets/lila.png" alt=""> LilaPHP <small>v2.6</small></a>
      <nav>
        <a href="pages.html">Guía</a>
        <a href="components.html">Componentes</a>
        <a href="deploy.html">Deploy</a>
        <a href="cli.html">CLI</a>
      </nav>
      <div class="spacer"></div>
      <div class="d-search">${icons.search}<input id="d-q" type="search" placeholder="Buscar…  /" autocomplete="off"><div class="d-results" id="d-results"></div></div>
      <button class="d-icon-btn" id="d-theme" aria-label="Cambiar tema">${icons.theme}</button>
      <a class="d-icon-btn" href="https://github.com/seip25/LilaPHP" target="_blank" rel="noopener" aria-label="GitHub">${icons.github}</a>`;
    header.querySelectorAll("nav a").forEach((a) => {
      if (a.getAttribute("href") === current) a.classList.add("active");
    });
    document.getElementById("d-theme").addEventListener("click", () => setTheme(root.getAttribute("data-theme") === "dark" ? "light" : "dark"));
    document.getElementById("d-menu").addEventListener("click", () => document.body.classList.toggle("menu-open"));
  }

  // ---------- Sidebar ----------
  const sidebar = document.getElementById("d-sidebar");
  if (sidebar) {
    sidebar.innerHTML = NAV.map(
      (g) => `<h4>${g.group}</h4>` + g.items.map((i) => `<a href="${i.href}"${i.href === current ? ' class="active"' : ""}>${i.title}</a>`).join("")
    ).join("");
    sidebar.addEventListener("click", (e) => {
      if (e.target.closest("a")) document.body.classList.remove("menu-open");
    });
  }

  // ---------- Headings: ids + anchors ----------
  const content = document.querySelector(".d-content");
  const slug = (s) => s.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^a-z0-9]+/g, "-").replace(/(^-|-$)/g, "");
  const headings = content ? Array.from(content.querySelectorAll("h2, h3")) : [];
  headings.forEach((h) => {
    if (!h.id) h.id = slug(h.textContent);
    const a = document.createElement("a");
    a.href = "#" + h.id;
    a.className = "anchor";
    a.textContent = "#";
    h.appendChild(a);
  });

  // ---------- TOC ----------
  const toc = document.getElementById("d-toc");
  if (toc && headings.length > 1) {
    toc.innerHTML =
      "<p>En esta página</p>" +
      headings.map((h) => `<a href="#${h.id}" class="lvl${h.tagName[1]}">${h.firstChild.textContent}</a>`).join("");
    const links = Array.from(toc.querySelectorAll("a"));
    const io = new IntersectionObserver(
      (entries) => {
        entries.forEach((en) => {
          if (en.isIntersecting) {
            links.forEach((l) => l.classList.toggle("active", l.getAttribute("href") === "#" + en.target.id));
          }
        });
      },
      { rootMargin: "-80px 0px -70% 0px" }
    );
    headings.forEach((h) => io.observe(h));
  }

  // ---------- Code blocks ----------
  // Authoring: <div class="code" data-lang="php" data-title="app/pages/x.php"><textarea>raw code</textarea></div>
  document.querySelectorAll(".code").forEach((box) => {
    const ta = box.querySelector("textarea");
    let code = box.querySelector("pre code");
    if (ta) {
      const raw = ta.value.replace(/^\n/, "").replace(/\s+$/, "");
      const pre = document.createElement("pre");
      code = document.createElement("code");
      code.className = "language-" + (box.dataset.lang || "plaintext");
      code.textContent = raw;
      pre.appendChild(code);
      ta.replaceWith(pre);
    }
    if (box.dataset.title) {
      const t = document.createElement("div");
      t.className = "code-title";
      t.textContent = box.dataset.title;
      box.prepend(t);
    }
    const btn = document.createElement("button");
    btn.className = "copy-btn";
    btn.type = "button";
    btn.textContent = "Copiar";
    btn.addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(code.textContent);
        btn.textContent = "¡Copiado!";
        btn.classList.add("done");
        setTimeout(() => { btn.textContent = "Copiar"; btn.classList.remove("done"); }, 1600);
      } catch (e) { }
    });
    box.appendChild(btn);
  });
  if (window.hljs) {
    document.querySelectorAll(".code pre code").forEach((el) => window.hljs.highlightElement(el));
  }

  // ---------- Pager ----------
  const idx = pages.findIndex((p) => p.href === current);
  if (content && idx !== -1) {
    const prev = pages[idx - 1];
    const next = pages[idx + 1];
    const pager = document.createElement("nav");
    pager.className = "pager";
    pager.innerHTML =
      (prev ? `<a href="${prev.href}"><span>← Anterior</span>${prev.title}</a>` : "<span></span>") +
      (next ? `<a class="next" href="${next.href}"><span>Siguiente →</span>${next.title}</a>` : "");
    content.appendChild(pager);
    const foot = document.createElement("p");
    foot.className = "d-footer";
    foot.innerHTML = 'LilaPHP · MIT · <a href="https://github.com/seip25/LilaPHP/edit/main/docs/' + current + '">Editar esta página</a>';
    content.appendChild(foot);
  }

  // ---------- Search ----------
  const q = document.getElementById("d-q");
  const results = document.getElementById("d-results");
  if (q && results) {
    const local = headings.map((h) => ({ title: h.firstChild.textContent, href: "#" + h.id, page: "Esta página" }));
    const index = pages.map((p) => ({ title: p.title, href: p.href, page: p.keys, keys: p.keys })).concat(local);
    let sel = 0;
    const render = () => {
      const term = q.value.trim().toLowerCase();
      if (!term) { results.classList.remove("open"); return; }
      const hits = index.filter((i) => (i.title + " " + (i.keys || "")).toLowerCase().includes(term)).slice(0, 10);
      sel = 0;
      results.innerHTML = hits.length
        ? hits.map((h, i) => `<a href="${h.href}"${i === 0 ? ' class="sel"' : ""}>${h.title}<span>${h.page === "Esta página" ? "Esta página" : h.href}</span></a>`).join("")
        : '<a href="#">Sin resultados</a>';
      results.classList.add("open");
    };
    q.addEventListener("input", render);
    q.addEventListener("keydown", (e) => {
      const items = results.querySelectorAll("a");
      if (e.key === "ArrowDown" || e.key === "ArrowUp") {
        e.preventDefault();
        items[sel] && items[sel].classList.remove("sel");
        sel = (sel + (e.key === "ArrowDown" ? 1 : -1) + items.length) % items.length;
        items[sel] && items[sel].classList.add("sel");
      } else if (e.key === "Enter" && items[sel]) {
        location.href = items[sel].getAttribute("href");
        results.classList.remove("open");
      } else if (e.key === "Escape") {
        results.classList.remove("open");
        q.blur();
      }
    });
    document.addEventListener("click", (e) => { if (!e.target.closest(".d-search")) results.classList.remove("open"); });
    document.addEventListener("keydown", (e) => {
      if (e.key === "/" && document.activeElement !== q && !/input|textarea/i.test(document.activeElement.tagName)) {
        e.preventDefault();
        q.focus();
      }
    });
  }
})();
