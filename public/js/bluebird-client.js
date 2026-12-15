/**
 * Bluebird Client Runtime for LilaPHP.
 *
 * Turns server-rendered PHP pages into a SPA without writing JavaScript:
 * - intercepts internal links (opt out with data-no-router / data-no-prefetch) and swaps only the
 *   page outlet when the layout is the same (the server answers a tiny "shell" document)
 * - keeps <title>, meta tags, canonical and JSON-LD in sync
 * - declarative forms (data-bb-form), buttons (data-bb-button) and server actions (data-bb-action)
 * - flash toasts from the server, field-level validation errors, hot reload in development
 * - UI widgets: toasts, modals, drawers, tabs, carousel, responsive DataTable...
 */
(() => {
  if (typeof window === "undefined" || (window.Bluebird && window.Bluebird.navigate)) return;

  /**
   * Map of mounted client components / fetch containers to DOM elements.
   * @type {Map<HTMLElement, {unmount: Function, persist: boolean, name: string}>}
   */
  const mountedRoots = new Map();

  /**
   * Map of prefetched HTML entries by URL with TTL expiration.
   * @type {Map<string, {html: string, expiry: number}>}
   */
  const prefetchCache = new Map();
  const PREFETCH_TTL_MS = 30000;
  const PREFETCH_MAX_ENTRIES = 50;

  /**
   * Retrieves a valid prefetched HTML string from cache if not expired.
   * @param {string} url
   * @returns {string|null}
   */
  function getPrefetchedHtml(url) {
    const entry = prefetchCache.get(url);
    if (!entry) return null;
    if (entry.expiry <= Date.now() || entry.layout !== currentLayout()) {
      prefetchCache.delete(url);
      return null;
    }
    return entry.html;
  }

  /**
   * Name of the layout currently mounted (<body data-layout="...">).
   * Sent to the server so it can answer only the page outlet.
   * @returns {string}
   */
  function currentLayout() {
    return (document.body && document.body.getAttribute("data-layout")) || "";
  }

  /**
   * Headers used for SPA page requests.
   * @param {Object} [extra]
   * @returns {Record<string, string>}
   */
  function routerHeaders(extra = {}) {
    const headers = { "X-Bluebird-Client-Router": "1", ...extra };
    const layout = currentLayout();
    if (layout) headers["X-Bluebird-Layout"] = layout;
    return headers;
  }

  /**
   * Stores a prefetched HTML string with TTL and LRU cap.
   * @param {string} url
   * @param {string} html
   */
  function setPrefetchedHtml(url, html) {
    if (prefetchCache.size >= PREFETCH_MAX_ENTRIES) {
      const oldestKey = prefetchCache.keys().next().value;
      if (oldestKey !== undefined) prefetchCache.delete(oldestKey);
    }
    prefetchCache.set(url, { html, layout: currentLayout(), expiry: Date.now() + PREFETCH_TTL_MS });
  }

  /**
   * Event listeners storage for the Bluebird Event Bus.
   * @type {Map<string, Set<Function>>}
   */
  const eventListeners = new Map();

  /**
   * In-memory key-value reactive store.
   * @type {Map<string, any>}
   */
  const storeState = new Map();

  /**
   * Reactive store change listeners.
   * @type {Map<string, Set<Function>>}
   */
  const storeListeners = new Map();

  /**
   * Bluebird global API object.
   */
  /**
   * Creates the Error thrown by `Bluebird.action()` for failed Server Actions (HTTP 4xx/5xx or `status: "error"`).
   * The error exposes `status`, `data` (response body), `errors` (field errors), and `action`.
   * @param {any} data
   * @param {number} status
   * @returns {Error}
   */
  function createActionError(data, status) {
    const err = new Error((data && (data.message || data.error)) || `Action failed (HTTP ${status})`);
    err.name = "ActionError";
    err.status = status;
    err.data = data || null;
    err.errors = (data && data.errors) || null;
    err.action = data && data.action;
    return err;
  }

  const Bluebird = {
    /**
     * Emits an event through the client event bus.
     * @param {string} event - Event identifier.
     * @param {any} [data] - Event payload.
     */
    emit(event, data) {
      const callbacks = eventListeners.get(event);
      if (callbacks) {
        for (const cb of callbacks) {
          try {
            cb(data);
          } catch (err) {
            console.error(`[BLUEBIRD EVENT ERROR] Error in listener for "${event}":`, err);
          }
        }
      }
    },

    /**
     * Subscribes to an event on the client event bus.
     * @param {string} event - Event identifier.
     * @param {Function} callback - Event listener callback.
     * @returns {Function} Unsubscribe function.
     */
    on(event, callback) {
      if (!eventListeners.has(event)) {
        eventListeners.set(event, new Set());
      }
      eventListeners.get(event).add(callback);
      return () => eventListeners.get(event)?.delete(callback);
    },

    /**
     * Unsubscribes a callback from the client event bus.
     * @param {string} event - Event identifier.
     * @param {Function} callback - Registered callback.
     */
    off(event, callback) {
      eventListeners.get(event)?.delete(callback);
    },

    /**
     * Gets or sets a reactive store value.
     * @param {string} key - Store key.
     * @param {any} [value] - Optional new value.
     * @returns {any} Current store value.
     */
    store(key, value) {
      if (arguments.length > 1) {
        storeState.set(key, value);
        const listeners = storeListeners.get(key);
        if (listeners) {
          for (const cb of listeners) {
            try {
              cb(value);
            } catch (err) {
              console.error(`[BLUEBIRD STORE ERROR] Error in listener for "${key}":`, err);
            }
          }
        }
      }
      return storeState.get(key);
    },

    /**
     * Subscribes to reactive store changes.
     * @param {string} key - Store key.
     * @param {Function} callback - Change handler receiving new value.
     * @returns {Function} Unsubscribe function.
     */
    subscribe(key, callback) {
      if (!storeListeners.has(key)) {
        storeListeners.set(key, new Set());
      }
      storeListeners.get(key).add(callback);
      return () => storeListeners.get(key)?.delete(callback);
    },

    /**
     * Clears the internal link prefetch cache.
     */
    clearPrefetch() {
      prefetchCache.clear();
    },

    /** Clears prefetched pages in every open tab (call after login/logout done in custom JS). */
    sessionChanged() {
      announceSessionChange();
    },

    /**
     * Registers a callback executed both on initial page load and after every SPA transition.
     * Replaces DOMContentLoaded for Vanilla JavaScript components, sliders, and event listeners.
     * @param {Function} callback - Function receiving { url, initial }.
     * @returns {Function} Unsubscribe function.
     */
    onPageLoad(callback) {
      if (typeof callback !== "function") return () => {};
      const handler = (e) => callback(e.detail || { url: window.location.href, initial: false });
      window.addEventListener("bluebird:page-load", handler);
      if (document.readyState !== "loading") {
        try {
          callback({ url: window.location.href, initial: true });
        } catch (err) {
          console.error("[BLUEBIRD ON_PAGE_LOAD ERROR]:", err);
        }
      }
      return () => window.removeEventListener("bluebird:page-load", handler);
    },

    /**
     * Initializes declarative behaviour inside a container after the DOM changes
     * (client components queued with Bluebird.mount, data-bb-fetch, viewport prefetch, flash toasts).
     * Called automatically after navigation and partial swaps.
     * @param {HTMLElement|Document} [container=document]
     */
    init(container = document) {
      drainMountQueue();
      if (typeof initMobileDrawer === "function") initMobileDrawer();
      if (typeof Bluebird.initAllFetch === "function") Bluebird.initAllFetch(container);
      initViewportPrefetch(container);
      showFlash(container);
    },

    /**
     * Cleanly unmounts non-persistent client components inside a specific container (or entire document).
     * @param {HTMLElement|Document} [container=document]
     */
    unmountNonPersistent(container = document) {
      for (const [el, item] of mountedRoots.entries()) {
        if (item.persist) continue;
        if (container !== document && !container.contains(el)) continue;
        try {
          if (typeof item.unmount === "function") {
            item.unmount();
          }
        } catch {}
        el.__bluebird_mounted__ = false;
        mountedRoots.delete(el);
      }
    },

    /**
     * Fetches an HTML partial from the server and swaps it into a target DOM selector.
     * Automatically handles authentication redirects by falling back to full SPA navigation.
     * @param {string} url - Endpoint returning a rendered partial or view.
     * @param {string|HTMLElement} target - CSS selector or DOM element to update.
     * @param {Object} [options={}] - Swap options.
     * @param {boolean} [options.transition=false] - Wrap swap in View Transition.
     * @param {boolean} [options.pushUrl=false] - Push URL to browser history.
     * @returns {Promise<boolean>}
     */
    async renderPartial(url, target, options = {}) {
      const targetEl = typeof target === "string" ? document.querySelector(target) : target;
      if (!targetEl) return false;

      try {
        const res = await fetch(url, {
          headers: routerHeaders({ "X-Bluebird-Partial": "1" }),
          credentials: "include",
        });

        if (!res.ok) return false;

        if (res.redirected && res.url && res.headers.get("X-Bluebird-Partial") !== "1") {
          await Bluebird.navigate(res.url);
          return true;
        }

        const html = await res.text();
        const applyPartial = () => {
          Bluebird.unmountNonPersistent(targetEl);
          targetEl.innerHTML = html;
          executeScripts(targetEl);
          Bluebird.init(targetEl);
          if (options.pushUrl) {
            window.history.pushState({}, "", url);
          }
          window.dispatchEvent(
            new CustomEvent("bluebird:partial-load", { detail: { url, target: targetEl } })
          );
        };

        if (options.transition && document.startViewTransition) {
          await document.startViewTransition(applyPartial).finished;
        } else {
          applyPartial();
        }
        return true;
      } catch {
        return false;
      }
    },

    /**
     * Performs client-side navigation to a target URL.
     * @param {string} url - Target URL path.
     * @param {Object} [options={}] - Navigation options.
     * @param {boolean} [options.replace=false] - Use history.replaceState instead of pushState.
     * @param {boolean} [options.scroll=true] - Scroll to top on navigation.
     */
    async navigate(url, options = {}) {
      try {
        let html = getPrefetchedHtml(url);
        let targetUrl = url;
        if (!html) {
          const res = await fetch(url, {
            headers: routerHeaders(),
            credentials: "include",
          });
          if (res.headers.get("X-Bluebird-Session")) announceSessionChange();
          const redirectTo = res.headers.get("X-Bluebird-Redirect");
          if (redirectTo) {
            await Bluebird.navigate(redirectTo, { ...options, replace: true });
            return;
          }
          if (!(res.headers.get("content-type") || "").includes("text/html")) {
            // Not a page (JSON, file...): let the browser handle it.
            window.location.href = url;
            return;
          }
          if (res.redirected && res.url) {
            try {
              const parsed = new URL(res.url);
              targetUrl = parsed.pathname + parsed.search;
            } catch {}
          }
          html = await res.text();
        } else {
          prefetchCache.delete(url);
        }

        const parser = new DOMParser();
        const nextDoc = parser.parseFromString(html, "text/html");

        if (document.startViewTransition) {
          await document.startViewTransition(() => {
            swapDocument(nextDoc, targetUrl, options);
          }).finished;
        } else {
          swapDocument(nextDoc, targetUrl, options);
        }
      } catch {
        window.location.href = url;
      }
    },

    /**
     * Reads the active CSRF token from the `_csrf` cookie, hidden input, or meta tag.
     * @returns {string}
     */
    getCsrfToken() {
      const match = document.cookie.match(/(?:^|;\s*)_csrf=([^;]*)/);
      if (match && match[1]) {
        try {
          return decodeURIComponent(match[1]);
        } catch {
          return match[1];
        }
      }
      const csrfEl =
        document.getElementById("csrf") ||
        document.querySelector('input[name="_csrf"]') ||
        document.querySelector('meta[name="csrf-token"]');
      return csrfEl ? csrfEl.value || csrfEl.getAttribute("content") || "" : "";
    },

    /**
     * Invokes a Server Action exported by the current (or target) view module (`export const actions = { ... }`).
     * Automatically attaches the signed CSRF token, enforces JSON payload serialization,
     * and optionally swaps the returned partial HTML into the page outlet or target selector.
     *
     * @param {string} actionName - Name of the exported server action.
     * @param {Object} [payload={}] - Data payload sent to the server action.
     * @param {Object} [options={}] - Execution options.
     * @param {string} [options.url] - Target route URL (defaults to `window.location.pathname`).
     * @param {boolean|string} [options.partial=false] - If true or a CSS selector, requests a partial re-render and updates the DOM.
     * @returns {Promise<any>}
     */
    async action(actionName, payload = {}, options = {}) {
      const resolvedName =
        typeof actionName === "string"
          ? actionName
          : actionName?.__actionName || actionName?.name || "";
      if (!resolvedName || !/^[A-Za-z0-9_:\-\.$]+$/.test(resolvedName)) {
        throw createActionError(
          { message: "Bluebird.action(): a valid Server Action name (or action reference) is required." },
          0
        );
      }
      const targetUrl = options.url || window.location.pathname;
      const csrfToken = Bluebird.getCsrfToken();
      const wantsPartial = Boolean(options.partial);

      const headers = {
        "Content-Type": "application/json",
        "X-Requested-With": "XMLHttpRequest",
        "X-Bluebird-Client-Router": "1",
        "X-Bluebird-Action": String(resolvedName),
      };
      if (csrfToken) {
        headers["X-CSRF-Token"] = csrfToken;
      }
      if (wantsPartial) {
        headers["X-Bluebird-Partial"] = "1";
      }

      let body;
      const values = payload && typeof payload === "object" ? Object.values(payload) : [];
      const hasFiles =
        payload instanceof FormData ||
        values.some((v) => (typeof File !== "undefined" && v instanceof File) || (Array.isArray(v) && v.some((x) => x instanceof File)));
      if (hasFiles) {
        delete headers["Content-Type"];
        body = payload instanceof FormData ? payload : new FormData();
        if (!(payload instanceof FormData)) {
          for (const [k, v] of Object.entries(payload)) {
            if (Array.isArray(v)) v.forEach((item) => body.append(k.endsWith("[]") ? k : k + "[]", item));
            else if (v !== undefined && v !== null) body.append(k, v);
          }
        }
        if (!body.has("_action")) body.append("_action", String(resolvedName));
      } else {
        body = JSON.stringify(payload || {});
      }
      if (window.Bluebird && typeof window.Bluebird.clearPrefetch === "function") {
        Bluebird.clearPrefetch();
      }

      const res = await fetch(targetUrl, {
        method: "POST",
        headers,
        body,
        credentials: "include",
      });

      if (res.headers.get("X-Bluebird-Session")) announceSessionChange();
      const redirectHeader = res.headers.get("X-Bluebird-Redirect");
      if (redirectHeader) {
        await Bluebird.navigate(redirectHeader);
        // `navigated` tells callers not to navigate again: a second GET would consume one-shot
        // flash data (e.g. 2FA recovery codes) and could race the first render.
        return { redirect: redirectHeader, navigated: true };
      }

      const contentType = res.headers.get("content-type") || "";
      if (wantsPartial && contentType.includes("text/html")) {
        const html = await res.text();
        if (!res.ok) {
          throw createActionError({ message: `Action failed (HTTP ${res.status})`, html }, res.status);
        }
        const selector =
          typeof options.partial === "string"
            ? options.partial
            : ".page-content, [data-bb-outlet]";
        const targetEl = document.querySelector(selector);
        if (targetEl) {
          const applySwap = () => {
            Bluebird.unmountNonPersistent(targetEl);
            targetEl.innerHTML = html;
            executeScripts(targetEl);
            Bluebird.init(targetEl);
          };
          if (options.transition && document.startViewTransition) {
            await document.startViewTransition(applySwap).finished;
          } else {
            applySwap();
          }
        }
        return { ok: res.ok, html };
      }

      if (contentType.includes("application/json")) {
        const data = await res.json();
        if (!res.ok || (data && data.status === "error")) {
          throw createActionError(data, res.status);
        }
        return data;
      }

      if (!res.ok) {
        throw createActionError(null, res.status);
      }
      return { ok: res.ok, status: res.status };
    },
  };

  /**
   * Swaps the current document DOM with the incoming parsed document.
   * Preserves [data-persist="true"] elements and synchronizes <head> meta tags.
   * @param {Document} nextDoc - Parsed incoming HTML document.
   * @param {string} url - Target URL.
   * @param {Object} options - Navigation options.
   */
  function swapDocument(nextDoc, url, options) {
    const currentOutlet = document.querySelector("[data-bb-outlet]");
    const nextOutlet = nextDoc.querySelector("[data-bb-outlet]");
    const currentLayout = document.body.getAttribute("data-layout");
    const nextLayout = nextDoc.body.getAttribute("data-layout");

    const canSwapOutletOnly = Boolean(
      currentOutlet &&
        nextOutlet &&
        currentLayout &&
        nextLayout &&
        currentLayout === nextLayout
    );

    const swapScope = canSwapOutletOnly ? currentOutlet : document.body;
    const currentPersistNodes = new Map();
    const currentPersistElements = swapScope.querySelectorAll('[data-persist="true"]');

    currentPersistElements.forEach((el, index) => {
      const key = el.getAttribute("data-bb-client") || el.id || `persist-${index}`;
      currentPersistNodes.set(key, el);
    });

    Bluebird.unmountNonPersistent(canSwapOutletOnly ? currentOutlet : document);

    document.title = nextDoc.title || document.title;
    updateHeadTags(nextDoc);

    if (canSwapOutletOnly) {
      currentOutlet.innerHTML = nextOutlet.innerHTML;
    } else {
      // Layout changed: prefetched shells belong to the old layout.
      prefetchCache.clear();
      for (const attr of Array.from(document.body.attributes)) document.body.removeAttribute(attr.name);
      for (const attr of Array.from(nextDoc.body.attributes)) document.body.setAttribute(attr.name, attr.value);
      document.body.innerHTML = nextDoc.body.innerHTML;
    }

    if (currentPersistNodes.size > 0) {
      const targetScope = canSwapOutletOnly ? currentOutlet : document.body;
      const incomingPersist = targetScope.querySelectorAll('[data-persist="true"]');
      incomingPersist.forEach((placeholder, index) => {
        const key = placeholder.getAttribute("data-bb-client") || placeholder.id || `persist-${index}`;
        const activeEl = currentPersistNodes.get(key);
        if (activeEl && placeholder.parentNode && placeholder !== activeEl) {
          placeholder.parentNode.replaceChild(activeEl, placeholder);
          currentPersistNodes.delete(key);
        }
      });
    }

    const activeContainer = canSwapOutletOnly ? currentOutlet : document.body;
    executeScripts(activeContainer);
    Bluebird.init(activeContainer);

    syncActiveNavLinks(url);

    if (options.replace) {
      window.history.replaceState({}, "", url);
    } else {
      window.history.pushState({}, "", url);
    }

    if (options.scroll !== false) {
      window.scrollTo(0, 0);
    }

    const pageLoadDetail = { url, initial: false };
    window.dispatchEvent(new CustomEvent("bluebird:navigate", { detail: { url } }));
    window.dispatchEvent(new CustomEvent("bluebird:page-load", { detail: pageLoadDetail }));
    document.dispatchEvent(new CustomEvent("bluebird:page-load", { detail: pageLoadDetail }));
  }

  /**
   * Synchronizes active state on navigation links and <Link> components across the document.
   * Respects custom `data-active-class`, `data-inactive-class`, and `data-exact` attributes.
   * @param {string} targetUrl
   */
  function syncActiveNavLinks(targetUrl) {
    try {
      const parsed = new URL(targetUrl, window.location.origin);
      const targetPath = parsed.pathname.replace(/\/+$/, "") || "/";
      const navLinks = document.querySelectorAll("header a, aside a, nav a, a[data-bb-link]");
      for (const link of navLinks) {
        if (
          link.hasAttribute("data-no-active") ||
          link.closest('[aria-label="Paginación"], .pagination') ||
          link.querySelector("img") ||
          (link.classList.contains("inline-flex") && link.classList.contains("justify-center"))
        ) {
          continue;
        }
        const href = link.getAttribute("href");
        if (!href || href.startsWith("http") || href.startsWith("#")) continue;
        const linkPath =
          new URL(href, window.location.origin).pathname.replace(/\/+$/, "") || "/";
        const isExact = link.getAttribute("data-exact") !== "false" || linkPath === "/";
        const isActive = isExact
          ? linkPath === targetPath
          : targetPath === linkPath || targetPath.startsWith(linkPath + "/");

        const customActive = link.getAttribute("data-active-class");
        const customInactive = link.getAttribute("data-inactive-class");

        if (customActive !== null || customInactive !== null) {
          const activeTokens = (customActive || "").split(/\s+/).filter(Boolean);
          const inactiveTokens = (customInactive || "").split(/\s+/).filter(Boolean);
          if (isActive) {
            link.setAttribute("aria-current", "page");
            if (inactiveTokens.length) link.classList.remove(...inactiveTokens);
            if (activeTokens.length) link.classList.add(...activeTokens);
          } else {
            link.removeAttribute("aria-current");
            if (activeTokens.length) link.classList.remove(...activeTokens);
            if (inactiveTokens.length) link.classList.add(...inactiveTokens);
          }
        } else if (link.matches(".app-nav-link, .app-header-link")) {
          // Themed links: the core theme styles .is-active (material/shadcn).
          link.classList.toggle("is-active", isActive);
          if (isActive) link.setAttribute("aria-current", "page");
          else link.removeAttribute("aria-current");
        } else if (link.closest("header, aside, nav")) {
          if (isActive) {
            link.setAttribute("aria-current", "page");
            link.classList.add(
              "bg-zinc-100",
              "text-zinc-950",
              "font-medium",
              "dark:bg-zinc-800/80",
              "dark:text-zinc-50"
            );
            link.classList.remove("text-zinc-500", "dark:text-zinc-400");
          } else if (
            link.getAttribute("aria-current") === "page" ||
            link.classList.contains("bg-zinc-100")
          ) {
            link.removeAttribute("aria-current");
            link.classList.remove(
              "bg-zinc-100",
              "text-zinc-950",
              "font-medium",
              "dark:bg-zinc-800/80",
              "dark:text-zinc-50"
            );
            link.classList.add("text-zinc-500", "dark:text-zinc-400");
          }
        }
      }
    } catch (err) {}
  }

  /**
   * Returns the CSP nonce of the current document (from any script carrying a nonce), if any.
   * @returns {string}
   */
  function getPageNonce() {
    const el = document.querySelector("script[nonce]");
    return (el && (el.nonce || el.getAttribute("nonce"))) || "";
  }

  /**
   * Re-evaluates script elements found in the newly injected container.
   * Wraps inline classic scripts in an isolated block/IIFE scope so top-level `const` / `let`
   * declarations never collide across repeated SPA navigations, and re-applies the page CSP nonce.
   * Skips persistent scripts and the Bluebird client runtime itself.
   * @param {HTMLElement} container
   */
  const loadedScripts = new Set(
    Array.from(document.querySelectorAll("script[src]")).map((el) => el.src)
  );

  function executeScripts(container) {
    const scripts = Array.from(container.querySelectorAll("script"));
    for (const oldScript of scripts) {
      if (oldScript.getAttribute("data-persist") === "true") continue;
      const src = oldScript.getAttribute("src") || "";
      if (src.includes("bluebird-client.js") || src.includes("tailwind")) continue;
      if (src) {
        const absolute = new URL(src, window.location.href).href;
        if (loadedScripts.has(absolute)) continue;
        loadedScripts.add(absolute);
      }

      const newScript = document.createElement("script");
      for (const attr of Array.from(oldScript.attributes)) {
        if (attr.name === "nonce") continue;
        newScript.setAttribute(attr.name, attr.value);
      }
      const pageNonce = getPageNonce();
      if (pageNonce) newScript.nonce = pageNonce;

      const rawType = (oldScript.getAttribute("type") || "").trim().toLowerCase();
      const isClassicInline =
        !src && (!rawType || rawType === "text/javascript" || rawType === "application/javascript");
      const code = oldScript.textContent || "";

      if (isClassicInline && code.trim().length > 0) {
        newScript.textContent = `{(() => {\n${code}\n})();}`;
      } else {
        newScript.textContent = code;
      }

      if (oldScript.parentNode) {
        oldScript.parentNode.replaceChild(newScript, oldScript);
      }
    }
  }

  /**
   * Synchronizes meta and link tags between current and incoming <head>.
   * @param {Document} nextDoc
   */
  function updateHeadTags(nextDoc) {
    // Layout-level metas (viewport, theme-color...) stay; page-level metas are replaced.
    const PRESERVE = new Set(["viewport", "theme-color", "color-scheme", "lila-dev", "generator"]);
    const keep = (el) => PRESERVE.has(el.getAttribute("name")) || el.hasAttribute("data-persist");

    document.head.querySelectorAll("meta[name], meta[property]").forEach((el) => {
      if (!keep(el)) el.remove();
    });
    nextDoc.head.querySelectorAll("meta[name], meta[property]").forEach((el) => {
      if (keep(el)) return;
      document.head.appendChild(document.importNode(el, true));
    });

    const nextCanonical = nextDoc.head.querySelector("link[rel='canonical']");
    const currentCanonical = document.head.querySelector("link[rel='canonical']");
    if (nextCanonical) {
      if (currentCanonical) {
        currentCanonical.setAttribute("href", nextCanonical.getAttribute("href") || "");
      } else {
        document.head.appendChild(document.importNode(nextCanonical, true));
      }
    } else if (currentCanonical) {
      currentCanonical.remove();
    }

    // Structured data (JSON-LD) per page.
    document.head.querySelectorAll('script[type="application/ld+json"]').forEach((el) => el.remove());
    nextDoc.head.querySelectorAll('script[type="application/ld+json"]').forEach((el) => {
      const clone = document.createElement("script");
      clone.type = "application/ld+json";
      clone.textContent = el.textContent;
      document.head.appendChild(clone);
    });

    const nextLang = nextDoc.documentElement.getAttribute("lang");
    if (nextLang) document.documentElement.setAttribute("lang", nextLang);
  }

  /**
   * Shows toasts queued by the server (`flash()` / `redirect('/x', 'Message')`).
   * The server renders them as <template data-bb-flash>[{type, message, title}]</template>.
   * @param {HTMLElement|Document} [container=document]
   */
  function showFlash(container = document) {
    const nodes = container.querySelectorAll ? container.querySelectorAll("template[data-bb-flash]") : [];
    nodes.forEach((tpl) => {
      let items = [];
      try {
        items = JSON.parse(tpl.innerHTML.replace(/&quot;/g, '"').replace(/&amp;/g, "&").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&#039;/g, "'"));
      } catch {}
      tpl.remove();
      (Array.isArray(items) ? items : []).forEach((item) => {
        const type = item.type || "info";
        const show = () => {
          if (typeof window.bluebird === "function") {
            window.bluebird("toast", { title: item.title || "", description: item.message || "", type });
          }
        };
        setTimeout(show, 30);
      });
    });
  }

  /**
   * Determines if a link element qualifies for SPA navigation.
   * @param {HTMLAnchorElement} anchor
   * @returns {boolean}
   */
  function isInternalLink(anchor) {
    if (!anchor || anchor.tagName !== "A") return false;
    if (anchor.target && anchor.target !== "_self") return false;
    if (anchor.hasAttribute("download")) return false;
    if (anchor.getAttribute("rel") === "external") return false;
    if (anchor.getAttribute("data-no-router") !== null) return false;

    const href = anchor.getAttribute("href");
    if (!href || href.startsWith("#") || href.startsWith("javascript:") || href.startsWith("mailto:") || href.startsWith("tel:")) {
      return false;
    }

    try {
      const url = new URL(anchor.href, window.location.href);
      return url.origin === window.location.origin;
    } catch {
      return false;
    }
  }

  /**
   * Determines if a link element qualifies for background prefetching on hover.
   * Excludes links marked with data-no-prefetch, data-prefetch="false", data-no-hover,
   * or paths typically used for session termination (such as /logout or /signout).
   * @param {HTMLAnchorElement} anchor
   * @returns {boolean}
   */
  function canPrefetch(anchor) {
    if (!isInternalLink(anchor)) return false;
    if (anchor.hasAttribute("data-no-prefetch")) return false;
    if (anchor.getAttribute("data-prefetch") === "false") return false;
    if (anchor.hasAttribute("data-no-hover")) return false;
    if (anchor.hasAttribute("data-partial-target")) return false;

    try {
      const url = new URL(anchor.href, window.location.href);
      const pathname = url.pathname.toLowerCase();
      if (
        pathname === "/logout" ||
        pathname.endsWith("/logout") ||
        pathname === "/signout" ||
        pathname.endsWith("/signout")
      ) {
        return false;
      }
    } catch {
      return false;
    }

    return true;
  }

  /**
   * Only cache successful HTML pages that were not redirected (e.g. to /login after the session expired).
   * @param {Response} res
   * @returns {boolean}
   */
  function isPrefetchable(res) {
    return (
      res.ok &&
      !res.redirected &&
      !res.headers.get("X-Bluebird-Redirect") &&
      (res.headers.get("content-type") || "").includes("text/html")
    );
  }

  let viewportPrefetchObserver = null;
  let sessionChannel = null;

  /**
   * Tells other tabs that the session changed (called when the auth state cookie changes).
   */
  function announceSessionChange() {
    prefetchCache.clear();
    try {
      sessionChannel && sessionChannel.postMessage("changed");
    } catch {}
  }

  /**
   * Observes <a data-prefetch="viewport"> links and prefetches their HTML when visible.
   * @param {HTMLElement|Document} [container=document]
   */
  function initViewportPrefetch(container = document) {
    if (typeof window === "undefined" || !("IntersectionObserver" in window)) return;
    if (!viewportPrefetchObserver) {
      viewportPrefetchObserver = new IntersectionObserver(
        (entries) => {
          for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            const anchor = entry.target;
            viewportPrefetchObserver.unobserve(anchor);
            if (!canPrefetch(anchor)) continue;
            const url = anchor.href;
            if (!getPrefetchedHtml(url)) {
              fetch(url, { headers: routerHeaders({ "X-Bluebird-Prefetch": "1" }), credentials: "include" })
                .then((r) => (isPrefetchable(r) ? r.text() : null))
                .then((html) => {
                  if (html) setPrefetchedHtml(url, html);
                })
                .catch(() => {});
            }
          }
        },
        { rootMargin: "120px" }
      );
    }

    const links = container.querySelectorAll('a[data-prefetch="viewport"]');
    links.forEach((link) => {
      if (!link.__bb_vp_observed__) {
        link.__bb_vp_observed__ = true;
        viewportPrefetchObserver.observe(link);
      }
    });
  }

  /**
   * Initializes click interception on document for client-side routing and partial swaps.
   */
  function initLinkInterception() {
    document.addEventListener("click", (e) => {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
        return;
      }

      const anchor = e.target.closest("a");
      if (!anchor || !isInternalLink(anchor)) return;

      const partialTarget = anchor.getAttribute("data-partial-target");
      if (partialTarget) {
        e.preventDefault();
        Bluebird.renderPartial(anchor.href, partialTarget, {
          transition: anchor.getAttribute("data-transition") === "true",
          pushUrl: anchor.getAttribute("data-push-url") === "true",
        });
        return;
      }

      const url = anchor.href;
      if (url === window.location.href) {
        e.preventDefault();
        return;
      }

      e.preventDefault();
      const replace = anchor.getAttribute("data-replace") === "true";
      const scroll = anchor.getAttribute("data-scroll") !== "false";
      Bluebird.navigate(url, { replace, scroll });
    });

    document.addEventListener(
      "mouseover",
      (e) => {
        const anchor = e.target.closest("a");
        if (!anchor || !canPrefetch(anchor)) return;
        const url = anchor.href;
        if (!getPrefetchedHtml(url)) {
          fetch(url, { headers: routerHeaders({ "X-Bluebird-Prefetch": "1" }), credentials: "include" })
            .then((r) => (isPrefetchable(r) ? r.text() : null))
            .then((html) => {
              if (html) setPrefetchedHtml(url, html);
            })
            .catch(() => {});
        }
      },
      { passive: true }
    );

    // Prefetched pages may belong to an old session (logout/login in another tab):
    // drop them when the tab becomes visible again or when another tab announces a session change.
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState === "visible") prefetchCache.clear();
    });
    if ("BroadcastChannel" in window) {
      sessionChannel = new BroadcastChannel("bluebird-session");
      sessionChannel.onmessage = () => prefetchCache.clear();
    }

    window.addEventListener("popstate", () => {
      Bluebird.navigate(window.location.href, { replace: true, scroll: false });
    });
  }

  /**
   * DOM query selector shortcut.
   * @param {string} selector
   * @param {HTMLElement|Document} [context=document]
   * @returns {HTMLElement|null}
   */
  const $ = (selector, context = document) => context.querySelector(selector);

  /**
   * DOM query selector all shortcut returning an Array.
   * @param {string} selector
   * @param {HTMLElement|Document} [context=document]
   * @returns {HTMLElement[]}
   */
  const $$ = (selector, context = document) => Array.from(context.querySelectorAll(selector));

  /**
   * Delegated DOM event listener helper.
   * Listens on document, matching selectors dynamically.
   * Works across View Transitions without manual re-binding!
   * @param {string} selector - CSS selector (e.g. '#btnInc', '.card-btn')
   * @param {string} type - Event type (e.g. 'click', 'input', 'submit')
   * @param {Function} handler - Callback receiving (event, matchedElement)
   * @returns {Function} Unsubscribe function.
   */
  function delegate(selector, type, handler) {
    const listener = (e) => {
      const match = e.target.closest(selector);
      if (match) handler(e, match);
    };
    document.addEventListener(type, listener);
    return () => document.removeEventListener(type, listener);
  }

  Bluebird.$ = $;
  Bluebird.$$ = $$;
  Bluebird.delegate = delegate;
  Bluebird.event = delegate;

  window.$ = window.$ || $;
  window.$$ = window.$$ || $$;
  window.on = window.on || delegate;

  const VOID_TAGS = new Set([
    "area", "base", "br", "col", "embed", "hr", "img", "input",
    "link", "meta", "param", "source", "track", "wbr"
  ]);

  const templateCache = new Map();

  const MODE_TEXT = 0;
  const MODE_WHITESPACE = 1;
  const MODE_TAGNAME = 2;
  const MODE_PROPNAME = 3;
  const MODE_PROPVAL = 4;

  /**
   * Compiles static template strings into structured parser tokens.
   * Cached by template string reference for optimal re-render performance.
   * @param {Array<string>} statics
   * @returns {Array<Array<any>>}
   */
  function compileHtmlTemplate(statics) {
    let mode = MODE_TEXT;
    let buffer = "";
    let quote = "";
    const tokens = [];

    const commit = () => {
      if (buffer) {
        if (mode === MODE_TEXT) {
          tokens.push([1, buffer]);
        } else if (mode === MODE_TAGNAME) {
          tokens.push([2, buffer]);
        } else if (mode === MODE_PROPNAME) {
          tokens.push([3, buffer]);
        } else if (mode === MODE_PROPVAL) {
          tokens.push([4, buffer]);
        }
        buffer = "";
      }
    };

    for (let i = 0; i < statics.length; i++) {
      if (i > 0) {
        commit();
        if (mode === MODE_TEXT) {
          tokens.push([5, i - 1]);
        } else if (mode === MODE_PROPVAL) {
          tokens.push([6, i - 1]);
          mode = MODE_WHITESPACE;
        } else if (mode === MODE_PROPNAME) {
          tokens.push([7, i - 1]);
          mode = MODE_WHITESPACE;
        } else if (mode === MODE_WHITESPACE) {
          tokens.push([7, i - 1]);
        }
      }

      const str = statics[i];
      for (let j = 0; j < str.length; j++) {
        const char = str[j];

        if (mode === MODE_TEXT) {
          if (char === "<") {
            commit();
            mode = MODE_TAGNAME;
          } else {
            buffer += char;
          }
        } else if (quote) {
          if (char === quote) {
            quote = "";
            commit();
            mode = MODE_WHITESPACE;
          } else {
            buffer += char;
          }
        } else if (char === '"' || char === "'") {
          quote = char;
        } else if (char === ">") {
          commit();
          tokens.push([8]);
          mode = MODE_TEXT;
        } else if (mode === MODE_TAGNAME) {
          if (char === "/" && buffer === "") {
            const closeEnd = str.indexOf(">", j);
            if (closeEnd !== -1) {
              tokens.push([9]);
              j = closeEnd;
              mode = MODE_TEXT;
              continue;
            }
          }
          if (char === " " || char === "\t" || char === "\n" || char === "\r") {
            commit();
            mode = MODE_WHITESPACE;
          } else if (char === "/" && str[j + 1] === ">") {
            commit();
            tokens.push([10]);
            j++;
            mode = MODE_TEXT;
          } else {
            buffer += char;
          }
        } else if (mode === MODE_WHITESPACE) {
          if (char === "/" && str[j + 1] === ">") {
            tokens.push([10]);
            j++;
            mode = MODE_TEXT;
          } else if (char === ">") {
            tokens.push([8]);
            mode = MODE_TEXT;
          } else if (char !== " " && char !== "\t" && char !== "\n" && char !== "\r") {
            buffer = char;
            mode = MODE_PROPNAME;
          }
        } else if (mode === MODE_PROPNAME) {
          if (char === "=") {
            commit();
            mode = MODE_PROPVAL;
          } else if (char === " " || char === "\t" || char === "\n" || char === "\r") {
            commit();
            mode = MODE_WHITESPACE;
          } else if (char === "/" && str[j + 1] === ">") {
            commit();
            tokens.push([10]);
            j++;
            mode = MODE_TEXT;
          } else if (char === ">") {
            commit();
            tokens.push([8]);
            mode = MODE_TEXT;
          } else {
            buffer += char;
          }
        } else if (mode === MODE_PROPVAL) {
          if (char === " " || char === "\t" || char === "\n" || char === "\r") {
            commit();
            mode = MODE_WHITESPACE;
          } else if (char === "/" && str[j + 1] === ">") {
            commit();
            tokens.push([10]);
            j++;
            mode = MODE_TEXT;
          } else if (char === ">") {
            commit();
            tokens.push([8]);
            mode = MODE_TEXT;
          } else {
            buffer += char;
          }
        }
      }
    }

    commit();
    return tokens;
  }

  /**
   * Evaluates compiled template tokens with dynamic fields into a Virtual DOM tree.
   * @param {Array<Array<any>>} tokens
   * @param {Array<any>} fields
   * @returns {Object|Array<any>}
   */
  function evaluateHtmlTemplate(tokens, fields) {
    const stack = [];
    let current = { tag: "root", props: {}, children: [] };
    let currentPropName = null;

    const pushChild = (child) => {
      if (child === null || child === undefined || typeof child === "boolean") return;
      if (typeof child === "string" && !child.trim() && current.children.length === 0 && stack.length === 0) {
        return;
      }
      if (Array.isArray(child)) {
        for (const c of child) pushChild(c);
        return;
      }
      current.children.push(child);
    };

    for (let i = 0; i < tokens.length; i++) {
      const t = tokens[i];
      const type = t[0];

      if (type === 1) {
        pushChild(t[1]);
      } else if (type === 2) {
        stack.push(current);
        current = { tag: t[1], props: {}, children: [] };
      } else if (type === 3) {
        current.props[t[1]] = true;
        currentPropName = t[1];
      } else if (type === 4) {
        if (currentPropName) {
          current.props[currentPropName] = t[1];
          currentPropName = null;
        }
      } else if (type === 5) {
        pushChild(fields[t[1]]);
      } else if (type === 6) {
        if (currentPropName) {
          current.props[currentPropName] = fields[t[1]];
          currentPropName = null;
        }
      } else if (type === 7) {
        const spread = fields[t[1]];
        if (spread && typeof spread === "object") {
          Object.assign(current.props, spread);
        }
      } else if (type === 8) {
        currentPropName = null;
        if (VOID_TAGS.has(current.tag.toLowerCase())) {
          const finished = current;
          current = stack.pop() || current;
          pushChild(finished);
        }
      } else if (type === 9) {
        const finished = current;
        current = stack.pop() || current;
        pushChild(finished);
      } else if (type === 10) {
        const finished = current;
        current = stack.pop() || current;
        pushChild(finished);
      }
    }

    const rootChildren = current.children.filter((c) => typeof c !== "string" || c.trim());
    return rootChildren.length === 1 ? rootChildren[0] : rootChildren;
  }

  /**
   * Tagged template helper for declarative HTML in client components.
   * @param {TemplateStringsArray} statics
   * @param {...any} fields
   * @returns {Object|Array<any>}
   */
  function html(statics, ...fields) {
    if (!statics || !statics.raw) {
      return String(statics || "");
    }
    let tokens = templateCache.get(statics);
    if (!tokens) {
      tokens = compileHtmlTemplate(statics);
      templateCache.set(statics, tokens);
    }
    return evaluateHtmlTemplate(tokens, fields);
  }

  /**
   * Fragment symbol/helper for JSX client components.
   * @param {Object} props
   * @returns {Array<any>}
   */
  function Fragment(props) {
    return props?.children || [];
  }

  /**
   * Flatten and normalize JSX children arrays, filtering booleans and nullish values.
   * @param {Array<any>} rawChildren
   * @param {Array<any>} [target=[]]
   * @returns {Array<any>}
   */
  function normalizeJsxChildren(rawChildren, target = []) {
    for (let i = 0; i < rawChildren.length; i++) {
      const child = rawChildren[i];
      if (child === null || child === undefined || typeof child === "boolean") continue;
      if (Array.isArray(child)) {
        normalizeJsxChildren(child, target);
      } else {
        target.push(child);
      }
    }
    return target;
  }

  /**
   * Hyperscript / JSX factory function for zero-build client JSX components.
   * Compatible with Preact/React h(tag, props, ...children) signature and Bluebird VDOM.
   * @param {string|Function} tag
   * @param {Record<string, any>|null} props
   * @param {...any} rawChildren
   * @returns {Object|Array<any>}
   */
  function h(tag, props, ...rawChildren) {
    const children = normalizeJsxChildren(rawChildren);
    if (tag === Fragment || tag === "" || tag === "__bb_Fragment") {
      return children;
    }
    if (typeof tag === "function") {
      return tag(Object.assign({}, props || {}, { children }));
    }
    return {
      tag: String(tag),
      props: props || {},
      children,
    };
  }

  /**
   * Patches a virtual node into a target DOM parent element.
   * @param {HTMLElement} parentDom
   * @param {any} oldVNode
   * @param {any} newVNode
   * @param {number} index
   */
  function patch(parentDom, oldVNode, newVNode, index) {
    const currentDom = parentDom.childNodes[index];

    if (newVNode === null || newVNode === undefined || typeof newVNode === "boolean") {
      if (currentDom) {
        parentDom.removeChild(currentDom);
      }
      return;
    }

    if (typeof newVNode === "string" || typeof newVNode === "number") {
      const textStr = String(newVNode);
      if (currentDom && currentDom.nodeType === 3) {
        if (currentDom.nodeValue !== textStr) {
          currentDom.nodeValue = textStr;
        }
      } else {
        const textNode = document.createTextNode(textStr);
        if (currentDom) {
          parentDom.replaceChild(textNode, currentDom);
        } else {
          parentDom.appendChild(textNode);
        }
      }
      return;
    }

    const tag = (newVNode.tag || newVNode.type || "").toUpperCase();
    if (!tag) return;

    if (currentDom && currentDom.nodeType === 1 && currentDom.tagName.toUpperCase() === tag) {
      patchProps(currentDom, oldVNode && typeof oldVNode === "object" ? oldVNode.props : {}, newVNode.props || {});
      patchChildren(currentDom, oldVNode && typeof oldVNode === "object" ? oldVNode.children : [], newVNode.children || []);
    } else {
      const newEl = createDomNode(newVNode, parentDom);
      if (currentDom) {
        parentDom.replaceChild(newEl, currentDom);
      } else {
        parentDom.appendChild(newEl);
      }
    }
  }

  /**
   * Creates a live DOM element from a Virtual DOM node.
   * @param {any} vnode
   * @returns {Node}
   */
  function createDomNode(vnode, parentEl) {
    if (typeof vnode === "string" || typeof vnode === "number") {
      return document.createTextNode(String(vnode));
    }
    const tag = vnode.tag || vnode.type || "div";
    const parentIsSvg =
      parentEl &&
      parentEl.namespaceURI === SVG_NS &&
      String(parentEl.tagName).toLowerCase() !== "foreignobject";
    const el =
      tag === "svg" || parentIsSvg
        ? document.createElementNS(SVG_NS, tag)
        : document.createElement(tag);
    patchProps(el, {}, vnode.props || {});
    const children = vnode.children || [];
    for (let i = 0; i < children.length; i++) {
      const c = children[i];
      if (c === null || c === undefined || typeof c === "boolean") continue;
      el.appendChild(createDomNode(c, el));
    }
    return el;
  }

  /**
   * Normalizes a React-style prop name into its DOM attribute name (SVG camelCase → kebab-case).
   * @param {Element} dom
   * @param {string} key
   * @returns {string}
   */
  function toDomAttrName(dom, key) {
    if (key === "htmlFor") return "for";
    if (dom.namespaceURI === SVG_NS) {
      if (key === "xlinkHref") return "xlink:href";
      if (SVG_KEBAB_ATTRS.has(key)) return key.replace(/[A-Z]/g, (m) => "-" + m.toLowerCase());
    }
    return key;
  }

  /**
   * Updates properties, attributes, and event listeners on a DOM node.
   * @param {HTMLElement} dom
   * @param {Record<string, any>} oldProps
   * @param {Record<string, any>} newProps
   */
  function patchProps(dom, oldProps, newProps) {
    oldProps = oldProps || {};
    newProps = newProps || {};
    const isSvg = dom.namespaceURI === SVG_NS;

    for (const key of Object.keys(oldProps)) {
      if (!(key in newProps)) {
        if (key.startsWith("on")) {
          const evt = key.slice(2).toLowerCase();
          if (dom._bb_events) delete dom._bb_events[evt];
        } else if (key === "class" || key === "className") {
          if (isSvg) dom.removeAttribute("class");
          else dom.className = "";
        } else if (key === "style") {
          dom.style.cssText = "";
        } else {
          dom.removeAttribute(toDomAttrName(dom, key));
        }
      }
    }

    for (const [key, val] of Object.entries(newProps)) {
      if (val === undefined || val === null) {
        if (key.startsWith("on")) {
          const evt = key.slice(2).toLowerCase();
          if (dom._bb_events) delete dom._bb_events[evt];
        } else {
          dom.removeAttribute(toDomAttrName(dom, key));
        }
        continue;
      }

      if (key.startsWith("on") && typeof val === "function") {
        const evt = key.slice(2).toLowerCase();
        dom._bb_events = dom._bb_events || {};
        dom._bb_events[evt] = val;
        if (!dom._bb_bound) dom._bb_bound = {};
        if (!dom._bb_bound[evt]) {
          dom._bb_bound[evt] = true;
          dom.addEventListener(evt, (e) => {
            if (dom._bb_events && dom._bb_events[evt]) {
              dom._bb_events[evt](e);
            }
          });
        }
        continue;
      }

      if (key === "class" || key === "className") {
        if (isSvg) {
          if (dom.getAttribute("class") !== String(val || "")) dom.setAttribute("class", String(val || ""));
        } else if (dom.className !== val) {
          dom.className = val || "";
        }
        continue;
      }

      if (key === "style") {
        if (typeof val === "object" && val !== null) {
          Object.assign(dom.style, val);
        } else if (dom.style.cssText !== val) {
          dom.style.cssText = val || "";
        }
        continue;
      }

      if (key === "value" && "value" in dom) {
        if (dom.value !== String(val)) dom.value = val ?? "";
        continue;
      }

      if (key === "checked" && "checked" in dom) {
        dom.checked = Boolean(val);
        continue;
      }

      const attrName = toDomAttrName(dom, key);
      if (typeof val === "boolean") {
        if (val) dom.setAttribute(attrName, "");
        else dom.removeAttribute(attrName);
        continue;
      }

      const strVal = URL_ATTR_NAMES.has(attrName.toLowerCase()) ? sanitizeClientUrl(val) : String(val);
      if (attrName === "xlink:href") {
        dom.setAttributeNS("http://www.w3.org/1999/xlink", "xlink:href", strVal);
      } else if (dom.getAttribute(attrName) !== strVal) {
        dom.setAttribute(attrName, strVal);
      }
    }
  }

  const URL_ATTR_NAMES = new Set(["href", "src", "action", "formaction", "xlink:href", "poster", "cite"]);

  /**
   * Neutralizes `javascript:` / `vbscript:` / `data:text/html` URLs in client-rendered attributes.
   * @param {any} value
   * @returns {string}
   */
  function sanitizeClientUrl(value) {
    const normalized = String(value).replace(/[\u0000-\u0020\u007f-\u009f]/g, "").toLowerCase();
    if (
      normalized.startsWith("javascript:") ||
      normalized.startsWith("vbscript:") ||
      normalized.startsWith("data:text/html")
    ) {
      return "about:blank#blocked";
    }
    return String(value);
  }

  /**
   * Reconciles child nodes of a parent DOM element against an array of virtual child nodes.
   * @param {HTMLElement} parentDom
   * @param {Array<any>} oldChildren
   * @param {Array<any>} newChildren
   */
  function patchChildren(parentDom, oldChildren, newChildren) {
    oldChildren = oldChildren || [];
    newChildren = newChildren || [];
    const max = Math.max(oldChildren.length, newChildren.length);
    let childIndex = 0;

    for (let i = 0; i < max; i++) {
      const oldChild = oldChildren[i];
      const newChild = newChildren[i];

      if (newChild === null || newChild === undefined || typeof newChild === "boolean") {
        if (oldChild !== null && oldChild !== undefined && typeof oldChild !== "boolean") {
          if (parentDom.childNodes[childIndex]) {
            parentDom.removeChild(parentDom.childNodes[childIndex]);
          }
        }
        continue;
      }

      patch(parentDom, oldChild, newChild, childIndex);
      childIndex++;
    }

    while (parentDom.childNodes.length > childIndex) {
      parentDom.removeChild(parentDom.lastChild);
    }
  }

  /**
   * Updates root container nodes from a single virtual node or array of virtual nodes.
   * @param {HTMLElement} container
   * @param {any} oldVNode
   * @param {any} newVNode
   */
  function patchRoot(container, oldVNode, newVNode) {
    if (Array.isArray(newVNode)) {
      const oldArr = Array.isArray(oldVNode) ? oldVNode : oldVNode ? [oldVNode] : [];
      patchChildren(container, oldArr, newVNode);
    } else {
      patch(container, oldVNode, newVNode, 0);
      while (container.childNodes.length > 1) {
        container.removeChild(container.lastChild);
      }
    }
  }

  const SVG_NS = "http://www.w3.org/2000/svg";
  const SVG_KEBAB_ATTRS = new Set([
    "alignmentBaseline", "baselineShift", "clipPath", "clipRule", "colorInterpolation",
    "colorInterpolationFilters", "dominantBaseline", "fillOpacity", "fillRule", "floodColor",
    "floodOpacity", "fontFamily", "fontSize", "fontStyle", "fontWeight", "imageRendering",
    "letterSpacing", "lightingColor", "markerEnd", "markerMid", "markerStart", "paintOrder",
    "pointerEvents", "shapeRendering", "stopColor", "stopOpacity", "strokeDasharray",
    "strokeDashoffset", "strokeLinecap", "strokeLinejoin", "strokeMiterlimit", "strokeOpacity",
    "strokeWidth", "textAnchor", "textDecoration", "textRendering", "vectorEffect", "wordSpacing",
    "writingMode",
  ]);

  let activeInstance = null;

  /**
   * Declares a reactive state variable in a client component.
   * Triggers scheduled reconciliation when updater is called with a new value.
   * @param {any} [initial]
   * @returns {[any, Function]}
   */
  function useState(initial) {
    if (!activeInstance) {
      const val = typeof initial === "function" ? initial() : initial;
      return [val, () => {}];
    }
    const inst = activeInstance;
    const idx = inst.hookIndex++;
    if (inst.hooks.length <= idx) {
      const val = typeof initial === "function" ? initial() : initial;
      inst.hooks[idx] = val;
    }
    const setState = (nextVal) => {
      const current = inst.hooks[idx];
      const computed = typeof nextVal === "function" ? nextVal(current) : nextVal;
      if (!Object.is(current, computed)) {
        inst.hooks[idx] = computed;
        scheduleComponentUpdate(inst);
      }
    };
    return [inst.hooks[idx], setState];
  }

  /**
   * Runs side effects after DOM reconciliation and cleans up before next invocation or unmount.
   * @param {Function} effectFn
   * @param {Array<any>} [deps]
   */
  function useEffect(effectFn, deps) {
    if (!activeInstance) return;
    const inst = activeInstance;
    const idx = inst.hookIndex++;
    const prev = inst.hooks[idx];
    const hasChanged = !prev || !deps || deps.some((d, i) => !Object.is(d, prev.deps[i]));
    if (hasChanged) {
      inst.effects.push({
        idx,
        effectFn,
        deps,
        prevCleanup: prev?.cleanup,
      });
    }
  }

  /**
   * Persists a mutable object reference across component re-renders without triggering updates.
   * @param {any} [initial]
   * @returns {{ current: any }}
   */
  function useRef(initial) {
    if (!activeInstance) return { current: initial };
    const inst = activeInstance;
    const idx = inst.hookIndex++;
    if (inst.hooks.length <= idx) {
      inst.hooks[idx] = { current: initial };
    }
    return inst.hooks[idx];
  }

  /**
   * Caches a computed calculation across re-renders until dependency array values change.
   * @param {Function} fn
   * @param {Array<any>} [deps]
   * @returns {any}
   */
  function useMemo(fn, deps) {
    if (!activeInstance) return typeof fn === "function" ? fn() : fn;
    const inst = activeInstance;
    const idx = inst.hookIndex++;
    const prev = inst.hooks[idx];
    const hasChanged = !prev || !deps || deps.some((d, i) => !Object.is(d, prev.deps[i]));
    if (hasChanged) {
      const value = fn();
      inst.hooks[idx] = { value, deps };
      return value;
    }
    return prev.value;
  }

  /**
   * Returns a memoized callback function that only changes when its dependencies change.
   * @param {Function} fn
   * @param {Array<any>} [deps]
   * @returns {Function}
   */
  function useCallback(fn, deps) {
    return useMemo(() => fn, deps);
  }

  /**
   * Resolves the Server Action name for a string or an action reference (`__actionName`).
   * Plain local functions are not Server Actions and return null.
   * @param {any} ref
   * @returns {string|null}
   */
  function resolveClientActionName(ref) {
    if (typeof ref === "string") return ref;
    if (ref && (typeof ref === "function" || typeof ref === "object")) {
      return ref.__actionName || null;
    }
    return null;
  }

  /**
   * Manages Server Action execution with reactive pending state, data, and error handling.
   * Returns [execute, isPending, data, error, reset].
   *
   * Errors (HTTP 4xx/5xx, validation, CSRF) never trigger `onSuccess`: they set `error`, call `onError`,
   * and `execute()` resolves to `undefined`. Pass `{ throwOnError: true }` to make `execute()` reject instead.
   *
   * @param {string|Function} actionName - Server Action name, action reference, or a local async function.
   * @param {Object} [options={}] - Options (url, partial, onSuccess, onError, onSettled, throwOnError).
   * @returns {[Function, boolean, any, any, Function]}
   */
  function useAction(actionName, options = {}) {
    const [isPending, setIsPending] = useState(false);
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const optionsRef = useRef(options);
    optionsRef.current = options;

    const execute = useCallback(
      async (payload = {}) => {
        setIsPending(true);
        setError(null);
        const opts = optionsRef.current || {};
        try {
          let res;
          const resolvedName = resolveClientActionName(actionName);
          if (resolvedName && Bluebird && typeof Bluebird.action === "function") {
            res = await Bluebird.action(resolvedName, payload, opts);
          } else if (typeof actionName === "function") {
            res = await actionName(payload, opts);
          } else {
            throw new Error("useAction(): a Server Action name or function is required.");
          }
          setData(res);
          setIsPending(false);
          if (typeof opts.onSuccess === "function") {
            opts.onSuccess(res);
          }
          return res;
        } catch (err) {
          setError(err);
          setIsPending(false);
          if (typeof opts.onError === "function") {
            opts.onError(err);
          } else if (!opts.throwOnError) {
            console.error("[BLUEBIRD ACTION]", err);
          }
          if (opts.throwOnError) throw err;
          return undefined;
        } finally {
          if (typeof opts.onSettled === "function") {
            opts.onSettled();
          }
        }
      },
      [actionName]
    );

    const reset = useCallback(() => {
      setIsPending(false);
      setData(null);
      setError(null);
    }, []);

    return [execute, isPending, data, error, reset];
  }

  /**
   * React 19-compatible useActionState hook for Server Actions and form submissions.
   * When the action fails, the previous state is kept and the error is exposed as the 4th element.
   *
   * @param {string|Function} actionFn - Action name/reference or local async reducer (prevState, payload) => nextState.
   * @param {any} initialState - Initial state value before any action executes.
   * @returns {[any, Function, boolean, any]} [state, dispatch, isPending, error]
   */
  function useActionState(actionFn, initialState) {
    const [state, setState] = useState(initialState);
    const [isPending, setIsPending] = useState(false);
    const [error, setError] = useState(null);

    const dispatch = useCallback(
      async (payload) => {
        setIsPending(true);
        setError(null);
        try {
          let nextState;
          const resolvedName = resolveClientActionName(actionFn);
          if (resolvedName && Bluebird && typeof Bluebird.action === "function") {
            const res = await Bluebird.action(resolvedName, payload);
            nextState = res?.data !== undefined ? res.data : res;
          } else if (typeof actionFn === "function") {
            nextState = await actionFn(state, payload);
          }
          setState(nextState);
          return nextState;
        } catch (err) {
          setError(err);
          console.error("[BLUEBIRD ACTION]", err);
          return undefined;
        } finally {
          setIsPending(false);
        }
      },
      [actionFn, state]
    );

    return [state, dispatch, isPending, error];
  }

  const activeComponentInstances = new Map();

  /**
   * Schedules microtask reconciliation for a dirty component instance.
   * @param {Object} inst
   */
  function scheduleComponentUpdate(inst) {
    if (inst.scheduled) return;
    inst.scheduled = true;
    queueMicrotask(() => {
      if (!inst.mounted) return;
      renderComponentInstance(inst);
    });
  }

  /**
   * Invokes component render function, applies DOM patches, and runs queued effects.
   * @param {Object} inst
   */
  function renderComponentInstance(inst) {
    inst.scheduled = false;
    inst.hookIndex = 0;
    activeInstance = inst;
    window.useState = window.useState || useState;
    window.useEffect = window.useEffect || useEffect;
    window.useAction = window.useAction || useAction;
    window.useActionState = window.useActionState || useActionState;
    window.useRef = useRef;
    window.useMemo = useMemo;
    window.useCallback = useCallback;
    window.h = window.h || h;
    window.Fragment = window.Fragment || Fragment;
    window.__bb_h = h;
    window.__bb_Fragment = Fragment;

    let vnode;
    try {
      const clientCtx = {
        el: inst.el,
        root: inst.el,
        Bluebird,
        useState,
        useEffect,
        useAction,
        useActionState,
        useRef,
        useMemo,
        useCallback,
        h,
        Fragment,
        __bb_h: h,
        __bb_Fragment: Fragment,
        html,
      };
      const domMode = inst.mode ? inst.mode === "dom" : inst.fn.length >= 2;
      if (domMode) {
        vnode = inst.fn(inst.el, inst.props, clientCtx);
      } else {
        vnode = inst.fn(Object.assign({}, inst.props, clientCtx), clientCtx);
      }
    } catch (err) {
      console.error("[BLUEBIRD COMPONENT ERROR]:", err);
      return;
    } finally {
      activeInstance = null;
    }

    if (vnode === undefined) {
      return;
    }

    if (!inst.hasRenderedVNode) {
      inst.hasRenderedVNode = true;
      const mountScript = inst.el.querySelector('script[data-bb-client-mount="true"]');
      if (mountScript) {
        mountScript.remove();
      }
      inst.el.innerHTML = "";
    }

    patchRoot(inst.el, inst.prevVNode, vnode);
    inst.prevVNode = vnode;

    const effects = inst.effects;
    inst.effects = [];
    for (const eff of effects) {
      if (typeof eff.prevCleanup === "function") {
        try { eff.prevCleanup(); } catch (err) { console.error(err); }
      }
      try {
        const cleanup = eff.effectFn();
        inst.hooks[eff.idx] = {
          deps: eff.deps,
          cleanup: typeof cleanup === "function" ? cleanup : null,
        };
      } catch (err) {
        console.error(err);
      }
    }
  }

  /**
   * Mounts a client component into a DOM element with reactive state and lifecycle management.
   * @param {HTMLElement} el
   * @param {Function} fn
   * @param {Record<string, any>} [props={}]
   */
  function mountComponent(el, fn, props, mountOptions = {}) {
    if (!el || typeof fn !== "function") return;
    const mode = mountOptions.mode || el.getAttribute("data-bb-mode") || null;
    let inst = activeComponentInstances.get(el);
    if (!inst) {
      inst = {
        el,
        fn,
        mode,
        props: props || {},
        hooks: [],
        hookIndex: 0,
        effects: [],
        prevVNode: null,
        hasRenderedVNode: false,
        scheduled: false,
        mounted: true,
      };
      activeComponentInstances.set(el, inst);
      mountedRoots.set(el, {
        unmount: () => unmountComponentInstance(el),
        persist: el.getAttribute("data-persist") === "true",
        name: el.getAttribute("data-bb-client") || fn.name || "ClientComponent",
      });
    } else {
      inst.fn = fn;
      inst.mode = mode || inst.mode;
      inst.props = props || {};
    }

    renderComponentInstance(inst);
  }

  /**
   * Cleans up hooks, effects, and active state for an unmounting component.
   * @param {HTMLElement} el
   */
  function unmountComponentInstance(el) {
    const inst = activeComponentInstances.get(el);
    if (!inst) return;
    inst.mounted = false;
    for (const hook of inst.hooks) {
      if (hook && typeof hook.cleanup === "function") {
        try { hook.cleanup(); } catch (err) { console.error(err); }
      }
    }
    activeComponentInstances.delete(el);
  }

  /**
   * Executes queued component mount requests initialized before runtime script completion.
   */
  function drainMountQueue() {
    if (window.__BB_MOUNT_QUEUE__ && Array.isArray(window.__BB_MOUNT_QUEUE__)) {
      const queue = window.__BB_MOUNT_QUEUE__.splice(0);
      for (const task of queue) {
        try { task(); } catch (err) { console.error(err); }
      }
    }
  }

  /**
   * Initializes a declarative <Fetch> / <Defer> container (`[data-bb-fetch="true"]`).
   * Executes client-side fetch, renders via the registered template function,
   * and binds optional event-bus refresh and interval polling.
   * @param {HTMLElement} el
   */
  function initFetch(el) {
    if (!el || el.__bb_fetch_bound__) return;
    el.__bb_fetch_bound__ = true;

    const rawFetchAttr = el.getAttribute("data-bb-fetch");
    const url =
      el.getAttribute("data-bb-url") ||
      (rawFetchAttr && rawFetchAttr !== "true" ? rawFetchAttr : "");
    if (!url) return;

    const method = (el.getAttribute("data-bb-method") || "GET").toUpperCase();
    const refreshEvent = el.getAttribute("data-bb-refresh-event");
    const intervalMs = parseInt(el.getAttribute("data-bb-interval") || "0", 10);
    let customHeaders = {};
    const rawHeaders = el.getAttribute("data-bb-headers");
    if (rawHeaders) {
      try {
        customHeaders = JSON.parse(rawHeaders);
      } catch {}
    }

    const contentEl =
      el.querySelector('[data-bb-fetch-slot="content"], [data-bb-fetch-content="true"]') || el;
    const initialFallbackHtml = contentEl.innerHTML;

    const renderFetchOutput = (target, out) => {
      if (out === null || out === undefined || out === false) {
        target.innerHTML = "";
        return;
      }
      if (typeof out === "object" && (out.tag || out.type || Array.isArray(out))) {
        if (!target.__bb_cleared_fallback__) {
          target.__bb_cleared_fallback__ = true;
          target.innerHTML = "";
        }
        patchRoot(target, target.__bb_vnode || null, out);
        target.__bb_vnode = out;
      } else {
        target.__bb_vnode = null;
        target.innerHTML = String(out);
      }
    };

    const loadData = async (options = {}) => {
      const cfg = el.__bb_fetch_config__ || {};
      if (options.showFallback && initialFallbackHtml) {
        contentEl.__bb_vnode = null;
        contentEl.__bb_cleared_fallback__ = false;
        contentEl.innerHTML = initialFallbackHtml;
      }
      el.setAttribute("aria-busy", "true");
      el.classList.add("is-loading");

      try {
        const headers = {
          Accept: "application/json, text/html;q=0.9",
          "X-Requested-With": "XMLHttpRequest",
          ...customHeaders,
        };
        const csrf = Bluebird.getCsrfToken();
        if (csrf) headers["X-CSRF-Token"] = csrf;

        const res = await fetch(url, {
          method,
          headers,
          credentials: "include",
        });

        if (!res.ok) {
          throw new Error(`HTTP ${res.status}: ${res.statusText}`);
        }

        const ct = res.headers.get("content-type") || "";
        const rawData = ct.includes("application/json") ? await res.json() : await res.text();
        const unwrapped =
          rawData && typeof rawData === "object" && rawData.data !== undefined && rawData.status === "success"
            ? rawData.data
            : rawData;

        const isEmpty =
          unwrapped === null ||
          unwrapped === undefined ||
          (Array.isArray(unwrapped) && unwrapped.length === 0);

        if (isEmpty && cfg.emptyHtml) {
          contentEl.__bb_vnode = null;
          contentEl.innerHTML = cfg.emptyHtml;
        } else if (typeof cfg.render === "function") {
          window.h = window.h || h;
          window.Fragment = window.Fragment || Fragment;
          window.__bb_h = h;
          window.__bb_Fragment = Fragment;
          const out = cfg.render(unwrapped, {
            raw: rawData,
            el: contentEl,
            root: el,
            html,
            h,
            Fragment,
            __bb_h: h,
            __bb_Fragment: Fragment,
            Bluebird,
            reload: () => loadData({ showFallback: false }),
          });
          renderFetchOutput(contentEl, out);
        } else if (typeof unwrapped === "string") {
          contentEl.innerHTML = unwrapped;
        }

        if (typeof cfg.onSuccess === "function") {
          cfg.onSuccess(unwrapped, { raw: rawData, el, Bluebird });
        }
      } catch (err) {
        if (cfg.errorHtml) {
          contentEl.__bb_vnode = null;
          contentEl.innerHTML = cfg.errorHtml;
        }
        if (typeof cfg.onError === "function") {
          cfg.onError(err, { el, Bluebird });
        }
      } finally {
        el.removeAttribute("aria-busy");
        el.classList.remove("is-loading");
      }
    };

    el.reload = (opts) => loadData(opts);
    loadData({ showFallback: false });

    const cleanups = [];
    if (refreshEvent) {
      const off = Bluebird.on(refreshEvent, () => {
        if (!document.body.contains(el)) {
          off();
          return;
        }
        loadData({ showFallback: false });
      });
      cleanups.push(off);
    }

    if (intervalMs > 0) {
      const timer = setInterval(() => {
        if (!document.body.contains(el)) {
          clearInterval(timer);
          return;
        }
        loadData({ showFallback: false });
      }, intervalMs);
      cleanups.push(() => clearInterval(timer));
    }

    mountedRoots.set(el, {
      unmount: () => {
        cleanups.forEach((fn) => {
          try { fn(); } catch {}
        });
      },
      persist: el.getAttribute("data-persist") === "true",
      name: "FetchContainer",
    });
  }

  /**
   * Initializes all unmounted [data-bb-fetch] elements inside a container.
   * @param {HTMLElement|Document} [container=document]
   */
  function initAllFetch(container = document) {
    const nodes = container.querySelectorAll("[data-bb-fetch], [data-bb-url]");
    nodes.forEach((node) => initFetch(node));
  }

  /**
   * Connects to a Server-Sent Events (SSE) endpoint (`res.sse()`) with automatic JSON parsing,
   * custom named event listeners, and optional Event Bus / Reactive Store bridging.
   *
   * @param {string} url - SSE endpoint path (e.g. "/api/stream").
   * @param {Object} [options={}] - SSE client options.
   * @param {Function} [options.onMessage] - Default message callback `(data, rawEvent) => void`.
   * @param {Record<string, Function>} [options.events] - Named event handlers `{ tick: (data) => {} }`.
   * @param {string} [options.emit] - Optional Bluebird Event Bus channel to emit parsed data to.
   * @param {string} [options.store] - Optional Bluebird Store key to update with incoming data.
   * @param {Function} [options.onError] - Error handler `(err) => void`.
   * @returns {{ source: EventSource|null, close: Function }}
   */
  function connectSse(url, options = {}) {
    if (typeof window === "undefined" || !window.EventSource || !url) {
      return { source: null, close: () => {} };
    }

    const es = new EventSource(url, { withCredentials: options.withCredentials !== false });
    const parsePayload = (raw) => {
      if (typeof raw !== "string") return raw;
      try {
        return JSON.parse(raw);
      } catch {
        return raw;
      }
    };

    const handleIncoming = (eventName, rawEvent) => {
      const data = parsePayload(rawEvent.data);
      if (options.emit) {
        Bluebird.emit(options.emit, data);
      }
      if (options.store) {
        Bluebird.store(options.store, data);
      }
      if (eventName === "message" && typeof options.onMessage === "function") {
        options.onMessage(data, rawEvent);
      }
      if (options.events && typeof options.events[eventName] === "function") {
        options.events[eventName](data, rawEvent);
      }
    };

    es.onmessage = (e) => handleIncoming("message", e);

    if (options.events && typeof options.events === "object") {
      for (const evtName of Object.keys(options.events)) {
        if (evtName === "message") continue;
        es.addEventListener(evtName, (e) => handleIncoming(evtName, e));
      }
    }

    if (typeof options.onError === "function") {
      es.onerror = (err) => options.onError(err, es);
    }

    return {
      source: es,
      close: () => {
        try {
          es.close();
        } catch {}
      },
    };
  }

  Bluebird.h = h;
  Bluebird.Fragment = Fragment;
  Bluebird.__bb_h = h;
  Bluebird.__bb_Fragment = Fragment;
  Bluebird.html = html;
  Bluebird.mount = mountComponent;
  Bluebird.mountComponent = mountComponent;
  Bluebird.initFetch = initFetch;
  Bluebird.initAllFetch = initAllFetch;
  Bluebird.sse = connectSse;
  Bluebird.useState = useState;
  Bluebird.useEffect = useEffect;
  Bluebird.useRef = useRef;
  Bluebird.useMemo = useMemo;
  Bluebird.useCallback = useCallback;
  Bluebird.useAction = useAction;
  Bluebird.useActionState = useActionState;

  window.h = h;
  window.Fragment = Fragment;
  window.__bb_h = h;
  window.__bb_Fragment = Fragment;
  window.html = html;
  window.useState = useState;
  window.useEffect = useEffect;
  window.useRef = useRef;
  window.useMemo = useMemo;
  window.useCallback = useCallback;
  window.useAction = useAction;
  window.useActionState = useActionState;

  window.Bluebird = Bluebird;
  drainMountQueue();

  /**
   * Development hot reload (only when the server prints <meta name="lila-dev">).
   * Polls /_lila/reload: PHP/template changes re-render the current page through the SPA router
   * (keeps scroll and state), CSS/JS changes do a full reload.
   */
  function initDevReload() {
    if (!document.querySelector('meta[name="lila-dev"]') || window.__LILA_DEV_RELOAD__) return;
    window.__LILA_DEV_RELOAD__ = true;
    let last = null;
    let busy = false;
    const tick = async () => {
      if (busy || document.hidden) return;
      busy = true;
      try {
        const res = await fetch("/_lila/reload", { cache: "no-store" });
        if (res.ok) {
          const { stamp } = await res.json();
          if (last && stamp.assets !== last.assets) {
            window.location.reload();
            return;
          }
          if (last && stamp.views !== last.views) {
            Bluebird.clearPrefetch();
            await Bluebird.navigate(window.location.pathname + window.location.search, { replace: true, scroll: false });
          }
          last = stamp;
        }
      } catch {}
      busy = false;
    };
    tick();
    setInterval(tick, 1000);
  }

  /**
   * Initializes client router, hydrates components, and emits initial page-load event.
   */
  function triggerInitialLoad() {
    initLinkInterception();
    if (document.querySelector('meta[name="bb-session-changed"]')) announceSessionChange();
    Bluebird.init(document);
    syncActiveNavLinks(window.location.href);
    initDevReload();
    const detail = { url: window.location.href, initial: true };
    window.dispatchEvent(new CustomEvent("bluebird:page-load", { detail }));
    document.dispatchEvent(new CustomEvent("bluebird:page-load", { detail }));
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", triggerInitialLoad);
  } else {
    triggerInitialLoad();
  }
})();
/**
 * Bluebird Client UI & Interactive Runtime.
 * Styled with Tailwind CSS v4 and designed for SPA navigation and desktop apps.
 */

/**
 * Escapes HTML special characters in client-side strings.
 * @param {any} str
 * @returns {string}
 */
function escapeClientHtml(str) {
  if (str === null || str === undefined) return "";
  return String(str)
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

let customCommandsList = null;
if (typeof window !== "undefined") {
  window.Bluebird = window.Bluebird || {};
  window.Bluebird.setCommands = function (items) {
    customCommandsList = Array.isArray(items) ? items : null;
  };
}

/**
 * Global component dispatcher for Bluebird interactive widgets.
 * @param {string|Object} component
 * @param {Object} [options]
 */
function bluebird(component, options) {
  if (typeof component === "object") {
    options = component;
    component = "snackbar";
  }

  if (component === "snackbar") {
    let snackbarEl = document.getElementById("snackbar");
    if (!snackbarEl) {
      snackbarEl = document.createElement("div");
      snackbarEl.id = "snackbar";
      document.body.appendChild(snackbarEl);
    }

    const type = (options && options.type) || "info";
    const dotClasses = {
      success: "bg-emerald-500 ring-4 ring-emerald-500/15",
      warning: "bg-amber-500 ring-4 ring-amber-500/15",
      error: "bg-rose-500 ring-4 ring-rose-500/15",
      danger: "bg-rose-500 ring-4 ring-rose-500/15",
      info: "bg-sky-500 ring-4 ring-sky-500/15",
    };
    const dotClass = dotClasses[type] || dotClasses.info;

    const baseClasses =
      "fixed bottom-5 left-1/2 -translate-x-1/2 z-[100] flex items-center gap-2.5 px-4 py-2.5 rounded-lg border border-zinc-200 bg-white text-zinc-950 shadow-lg shadow-zinc-950/5 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50 dark:shadow-black/40 text-sm font-medium transition-all duration-300";
    snackbarEl.className = `${baseClasses} opacity-0 translate-y-4 pointer-events-none`;
    snackbarEl.setAttribute("role", type === "error" || type === "danger" ? "alert" : "status");
    snackbarEl.innerHTML = `<span class="h-2 w-2 shrink-0 rounded-full ${dotClass}" aria-hidden="true"></span><span>${escapeClientHtml((options && options.message) || "")}</span>`;

    setTimeout(() => {
      snackbarEl.classList.remove("opacity-0", "translate-y-4", "pointer-events-none");
      snackbarEl.classList.add("opacity-100", "translate-y-0", "pointer-events-auto");
    }, 10);

    const duration = (options && options.duration) || 3000;
    if (snackbarEl.timeoutId) {
      clearTimeout(snackbarEl.timeoutId);
    }
    snackbarEl.timeoutId = setTimeout(function () {
      snackbarEl.classList.remove("opacity-100", "translate-y-0", "pointer-events-auto");
      snackbarEl.classList.add("opacity-0", "translate-y-4", "pointer-events-none");
    }, duration);
  }

  if (component === "toast") {
    const position = (options && options.position) || "top-right";
    const posMap = {
      "bottom-right": "fixed bottom-4 right-4 top-auto left-auto m-0 p-0 border-0 bg-transparent overflow-visible z-[100] flex flex-col gap-2 w-full max-w-sm pointer-events-none",
      "bottom-left": "fixed bottom-4 left-4 top-auto right-auto m-0 p-0 border-0 bg-transparent overflow-visible z-[100] flex flex-col gap-2 w-full max-w-sm pointer-events-none",
      "top-right": "fixed top-4 right-4 bottom-auto left-auto m-0 p-0 border-0 bg-transparent overflow-visible z-[100] flex flex-col gap-2 w-full max-w-sm pointer-events-none",
      "top-left": "fixed top-4 left-4 bottom-auto right-auto m-0 p-0 border-0 bg-transparent overflow-visible z-[100] flex flex-col gap-2 w-full max-w-sm pointer-events-none",
      "top-center": "fixed top-4 left-1/2 -translate-x-1/2 bottom-auto m-0 p-0 border-0 bg-transparent overflow-visible z-[100] flex flex-col gap-2 w-full max-w-sm pointer-events-none",
      "bottom-center": "fixed bottom-4 left-1/2 -translate-x-1/2 top-auto m-0 p-0 border-0 bg-transparent overflow-visible z-[100] flex flex-col gap-2 w-full max-w-sm pointer-events-none",
    };
    const containerClass = posMap[position] || posMap["top-right"];
    let container = document.querySelector(`.toast-container[data-position="${position}"]`);
    if (!container) {
      container = document.createElement("div");
      container.className = `toast-container ${containerClass}`;
      container.setAttribute("data-position", position);
      container.setAttribute("role", "region");
      container.setAttribute("aria-live", "polite");
      if ("popover" in HTMLElement.prototype) {
        container.setAttribute("popover", "manual");
      }
      document.body.appendChild(container);
    }
    if (typeof container.showPopover === "function") {
      try {
        if (!container.matches(":popover-open")) {
          container.showPopover();
        }
      } catch {}
    }

    const toastEl = document.createElement("div");
    const type = (options && options.type) || "info";
    const dotClasses = {
      success: "bg-emerald-500 ring-4 ring-emerald-500/15",
      error: "bg-rose-500 ring-4 ring-rose-500/15",
      danger: "bg-rose-500 ring-4 ring-rose-500/15",
      warning: "bg-amber-500 ring-4 ring-amber-500/15",
      info: "bg-sky-500 ring-4 ring-sky-500/15",
    };
    const dotClass = dotClasses[type] || dotClasses.info;

    toastEl.setAttribute("role", type === "error" || type === "danger" ? "alert" : "status");
    toastEl.className =
      "toast pointer-events-auto flex items-start justify-between gap-3 px-4 py-3.5 rounded-lg border border-zinc-200 bg-white text-zinc-950 shadow-lg shadow-zinc-950/5 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50 dark:shadow-black/40 transition-all duration-200 opacity-0 translate-y-2";

    const hasTitle = Boolean(options && options.title);
    const title = hasTitle
      ? `<div class="toast-title font-medium text-sm text-zinc-950 dark:text-zinc-50 leading-snug">${escapeClientHtml(options.title)}</div>`
      : "";
    const desc =
      options && options.description
        ? `<div class="toast-description ${
            hasTitle
              ? "text-xs text-zinc-500 dark:text-zinc-400 mt-0.5"
              : "text-sm text-zinc-700 dark:text-zinc-300"
          } leading-relaxed">${escapeClientHtml(options.description)}</div>`
        : "";

    toastEl.innerHTML = `
      <div class="flex items-start gap-2.5 flex-1 min-w-0">
        <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full ${dotClass}" aria-hidden="true"></span>
        <div class="toast-content flex-1 min-w-0">
          ${title}
          ${desc}
        </div>
      </div>
      <button type="button" class="toast-close shrink-0 rounded-md p-1 text-zinc-400 hover:text-zinc-950 hover:bg-zinc-100 dark:text-zinc-500 dark:hover:text-zinc-50 dark:hover:bg-zinc-800 transition-colors leading-none cursor-pointer" aria-label="Dismiss">&times;</button>
    `;

    const closeBtn = toastEl.querySelector(".toast-close");
    closeBtn.addEventListener("click", () => dismissToast(toastEl));
    container.appendChild(toastEl);

    requestAnimationFrame(() => {
      toastEl.classList.remove("opacity-0", "translate-y-2");
      toastEl.classList.add("opacity-100", "translate-y-0");
    });

    const duration = (options && options.duration) !== undefined ? options.duration : 4000;
    if (duration > 0) {
      setTimeout(() => dismissToast(toastEl), duration);
    }
  }

  if (component === "tab") {
    const targetId = options && options.id;
    if (!targetId) return;
    const targetContent = document.getElementById(targetId);
    if (!targetContent) return;

    const tabsContainer = targetContent.closest(".tabs") || document.body;
    const isThemedTabs = tabsContainer.classList.contains("bb-themed-tabs");
    const allTriggers = tabsContainer.querySelectorAll(".tab-trigger, [data-tab-target]");
    const allContents = tabsContainer.querySelectorAll(".tab-content, [data-tab-content]");
    const activeClasses = isThemedTabs
      ? ["active"]
      : ["active", "border-zinc-950", "text-zinc-950", "dark:border-zinc-50", "dark:text-zinc-50"];
    const inactiveClasses = isThemedTabs
      ? []
      : ["border-transparent", "text-zinc-500", "hover:text-zinc-900", "dark:text-zinc-400", "dark:hover:text-zinc-100"];

    allContents.forEach((c) => {
      c.classList.remove("active", "block");
      c.classList.add("hidden");
    });
    allTriggers.forEach((t) => {
      t.classList.remove(...activeClasses);
      t.classList.add(...inactiveClasses);
      t.setAttribute("aria-selected", "false");
    });

    targetContent.classList.remove("hidden");
    targetContent.classList.add("active", "block");

    const matchingTrigger = Array.from(allTriggers).find(
      (t) =>
        t.getAttribute("data-tab-target") === targetId ||
        t.getAttribute("href") === `#${targetId}`
    );
    if (matchingTrigger) {
      matchingTrigger.classList.remove(...inactiveClasses);
      matchingTrigger.classList.add(...activeClasses);
      matchingTrigger.setAttribute("aria-selected", "true");
    }
  }

  if (component === "command") {
    const action = (options && options.action) || "toggle";
    let backdrop = document.querySelector(".command-backdrop");
    if (!backdrop) {
      backdrop = createCommandPaletteModal();
    }
    const isOpen = backdrop.classList.contains("open");
    if (action === "open" || (action === "toggle" && !isOpen)) {
      backdrop.classList.remove("hidden");
      backdrop.classList.add("flex", "open");
      const input = backdrop.querySelector(".command-input");
      if (input) {
        input.value = "";
        setTimeout(() => input.focus(), 50);
      }
    } else if (action === "close" || (action === "toggle" && isOpen)) {
      backdrop.classList.remove("flex", "open");
      backdrop.classList.add("hidden");
    }
  }

  if (component === "popover") {
    const id = options && (options.id || options.targetId);
    const action = (options && options.action) || "toggle";
    if (!id) return;
    const popoverEl =
      document.getElementById(id) || document.querySelector(`[data-popover-id="${id}"]`);
    if (!popoverEl) return;
    const isOpen = popoverEl.classList.contains("open");
    const shouldOpen = action === "open" || (action === "toggle" && !isOpen);
    popoverEl.classList.toggle("hidden", !shouldOpen);
    popoverEl.classList.toggle("open", shouldOpen);
  }

  if (component === "drawer") {
    cleanupOrphanedBackdrops();
    const id = options && options.id;
    const action = (options && options.action) || "toggle";
    if (!id) return;
    const drawerEl = document.getElementById(id.replace(/^#/, ""));
    if (!drawerEl) return;

    const rawSide = (drawerEl.getAttribute("data-drawer-side") || "").toLowerCase();
    let side = rawSide;
    if (!["left", "right", "top", "bottom"].includes(side)) {
      if (drawerEl.classList.contains("right-0")) side = "right";
      else if (drawerEl.classList.contains("bottom-0")) side = "bottom";
      else if (drawerEl.classList.contains("top-0") && drawerEl.classList.contains("inset-x-0")) side = "top";
      else side = "left";
    }

    const closedClassMap = {
      right: "translate-x-full",
      left: "-translate-x-full",
      top: "-translate-y-full",
      bottom: "translate-y-full",
    };
    const openClassMap = {
      right: "translate-x-0",
      left: "translate-x-0",
      top: "translate-y-0",
      bottom: "translate-y-0",
    };

    const closedTranslateClass = closedClassMap[side] || "-translate-x-full";
    const openTranslateClass = openClassMap[side] || "translate-x-0";

    let overlay = document.querySelector(`.drawer-backdrop[data-for="${drawerEl.id}"]`);
    if (!overlay) {
      overlay = document.createElement("div");
      overlay.className =
        "drawer-backdrop fixed inset-0 z-40 bg-black/50 backdrop-blur-xs transition-opacity duration-300 opacity-0 pointer-events-none";
      overlay.setAttribute("data-for", drawerEl.id);
      document.body.appendChild(overlay);
      overlay.addEventListener("click", () => {
        bluebird("drawer", { id: drawerEl.id, action: "close" });
      });
    }

    const isOpen = drawerEl.classList.contains("open") || drawerEl.classList.contains("active");
    if (action === "open" || (action === "toggle" && !isOpen)) {
      drawerEl.classList.add("open");
      drawerEl.classList.remove(
        "-translate-x-full",
        "translate-x-full",
        "-translate-y-full",
        "translate-y-full"
      );
      drawerEl.classList.add(openTranslateClass);
      overlay.classList.remove("opacity-0", "pointer-events-none");
      overlay.classList.add("opacity-100", "pointer-events-auto", "open");
      document.body.style.overflow = "hidden";
    } else if (action === "close" || (action === "toggle" && isOpen)) {
      drawerEl.classList.remove("open", "active", "translate-x-0", "translate-y-0");
      drawerEl.classList.add(closedTranslateClass);
      overlay.classList.remove("opacity-100", "pointer-events-auto", "open");
      overlay.classList.add("opacity-0", "pointer-events-none");
      document.body.style.overflow = "";
      setTimeout(() => {
        if (overlay && overlay.parentNode && !drawerEl.classList.contains("open")) {
          overlay.remove();
        }
      }, 300);
    }
  }

  if (component === "modal") {
    const rawId = options && options.id;
    const action = (options && options.action) || "open";
    if (!rawId) return;
    const dialog =
      document.getElementById(String(rawId).replace(/^#/, "")) ||
      document.querySelector(String(rawId));
    if (!dialog) return;
    if (action === "open" && typeof dialog.showModal === "function" && !dialog.open) {
      dialog.showModal();
      dialog.querySelectorAll("textarea[data-auto-resize]").forEach(resizeTextarea);
    } else if (action === "close" && typeof dialog.close === "function" && dialog.open) {
      dialog.close();
    } else if (action === "toggle") {
      if (dialog.open && typeof dialog.close === "function") {
        dialog.close();
      } else if (!dialog.open && typeof dialog.showModal === "function") {
        dialog.showModal();
        dialog.querySelectorAll("textarea[data-auto-resize]").forEach(resizeTextarea);
      }
    }
  }

  if (component === "carousel") {
    const selector = (options && options.selector) || ".carousel";
    const carousels = document.querySelectorAll(selector);
    carousels.forEach((carousel) => initSingleCarousel(carousel, options));
  }

  if (component === "datatable" || component === "table") {
    const containerId = (options && (options.container || options.id)) || "datatable";
    return new ResponsiveDataTable(containerId, options);
  }
}

if (typeof window !== "undefined" && window.Bluebird) {
  window.Bluebird.drawer = (id, action = "toggle") => bluebird("drawer", { id, action });
  window.Bluebird.modal = (id, action = "open") => bluebird("modal", { id, action });
  window.Bluebird.toast = (opts) => bluebird("toast", opts);
  window.Bluebird.snackbar = (opts) => bluebird("snackbar", opts);
  window.Bluebird.confirm = (message, opts) => showConfirmModal(message, opts);
}

/**
 * Resizes an auto-resize textarea without collapsing hidden elements (e.g. inside closed dialogs).
 * @param {HTMLTextAreaElement} el
 */
function resizeTextarea(el) {
  if (!el || el.offsetParent === null || el.scrollHeight === 0) return;
  el.style.height = "auto";
  const minH = parseFloat(getComputedStyle(el).minHeight) || 96;
  el.style.height = Math.max(el.scrollHeight + 2, minH) + "px";
}

/**
 * Shadcn-styled confirmation <dialog> returning a Promise<boolean>.
 * @param {string} message
 * @param {{title?: string, confirmText?: string, cancelText?: string, variant?: 'primary'|'danger'}} [options]
 * @returns {Promise<boolean>}
 */
function showConfirmModal(message, options = {}) {
  return new Promise((resolve) => {
    let dialog = document.getElementById("bb-confirm-dialog");
    if (!dialog) {
      dialog = document.createElement("dialog");
      dialog.id = "bb-confirm-dialog";
      dialog.setAttribute("data-bb-modal", "true");
      dialog.className =
        "m-auto w-full max-w-sm rounded-xl border border-zinc-200 bg-white p-0 text-zinc-950 shadow-2xl backdrop:bg-black/50 backdrop:backdrop-blur-xs dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50";
      document.body.appendChild(dialog);
    }

    const isEs = lang();
    const title = options.title || (isEs ? "Confirmar acción" : "Confirm action");
    const confirmText = options.confirmText || (isEs ? "Confirmar" : "Confirm");
    const cancelText = options.cancelText || (isEs ? "Cancelar" : "Cancel");
    const isDanger = options.variant === "danger" || /eliminar|borrar|delete|remove/i.test(String(message));

    const confirmBtnClass = isDanger
      ? "inline-flex items-center justify-center rounded-md bg-rose-600 px-3.5 py-2 text-xs font-medium text-white shadow-xs hover:bg-rose-600/90 dark:bg-rose-900/90 dark:text-rose-50 dark:hover:bg-rose-900 transition-colors cursor-pointer"
      : "inline-flex items-center justify-center rounded-md bg-zinc-900 px-3.5 py-2 text-xs font-medium text-zinc-50 shadow-xs hover:bg-zinc-900/90 dark:bg-zinc-50 dark:text-zinc-900 dark:hover:bg-zinc-50/90 transition-colors cursor-pointer";

    dialog.innerHTML = `
      <div class="p-5">
        <h3 class="text-base font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">${escapeClientHtml(title)}</h3>
        <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400 leading-relaxed">${escapeClientHtml(message)}</p>
        <div class="mt-5 flex justify-end gap-2">
          <button type="button" data-bb-confirm-cancel class="inline-flex items-center justify-center rounded-md border border-zinc-200 bg-white px-3.5 py-2 text-xs font-medium text-zinc-900 shadow-xs hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50 dark:hover:bg-zinc-800/80 transition-colors cursor-pointer">${escapeClientHtml(cancelText)}</button>
          <button type="button" data-bb-confirm-ok class="${confirmBtnClass}">${escapeClientHtml(confirmText)}</button>
        </div>
      </div>
    `;

    let settled = false;
    const finish = (val) => {
      if (settled) return;
      settled = true;
      if (dialog.open) dialog.close();
      resolve(val);
    };

    dialog.querySelector("[data-bb-confirm-cancel]").addEventListener("click", () => finish(false));
    dialog.querySelector("[data-bb-confirm-ok]").addEventListener("click", () => finish(true));
    dialog.addEventListener("cancel", (ev) => {
      ev.preventDefault();
      finish(false);
    }, { once: true });
    dialog.addEventListener("close", () => finish(false), { once: true });

    dialog.showModal();
    setTimeout(() => dialog.querySelector("[data-bb-confirm-ok]")?.focus(), 10);
  });
}

/**
 * Display a temporary snackbar message.
 * @param {Object} options
 */
function snackbar(options) {
  bluebird("snackbar", options);
}

/**
 * Display a temporary toast notification.
 * @param {Object} options
 */
function toast(options) {
  bluebird("toast", options);
}

/**
 * Dismisses a toast element with animation.
 * @param {HTMLElement} toastEl
 */
function dismissToast(toastEl) {
  if (!toastEl || toastEl.isDismissing) return;
  toastEl.isDismissing = true;
  toastEl.style.opacity = "0";
  toastEl.style.transform = "translateY(-10px) scale(0.95)";
  setTimeout(() => {
    if (toastEl.parentNode) {
      toastEl.remove();
    }
  }, 200);
}

/**
 * Creates and injects the global command palette modal.
 * @returns {HTMLElement}
 */
function createCommandPaletteModal() {
  const backdrop = document.createElement("div");
  backdrop.className =
    "command-backdrop fixed inset-0 z-[100] hidden items-start justify-center bg-black/50 backdrop-blur-xs pt-[14vh] px-4";

  let itemsHtml = "";
  if (customCommandsList && customCommandsList.length > 0) {
    itemsHtml = customCommandsList
      .map(
        (item) => `
      <div class="command-item flex items-center justify-between px-3 py-2 rounded-md text-sm text-zinc-700 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 cursor-pointer transition-colors" data-navigate="${escapeClientHtml(item.url || item.href || "")}">
        <span>${escapeClientHtml(item.label || item.title || item.name)}</span>
        <kbd class="text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:border-zinc-800">↵</kbd>
      </div>
    `
      )
      .join("");
  } else {
    itemsHtml = `
      <div class="command-group space-y-1">
        <div class="command-group-title px-3 py-1 text-[11px] font-medium uppercase tracking-wider text-zinc-500 dark:text-zinc-400">Navigation</div>
        <div class="command-item flex items-center justify-between px-3 py-2 rounded-md text-sm text-zinc-700 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 cursor-pointer transition-colors" data-navigate="/"><span>Home</span><kbd class="text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:border-zinc-800">↵</kbd></div>
        <div class="command-item flex items-center justify-between px-3 py-2 rounded-md text-sm text-zinc-700 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 cursor-pointer transition-colors" data-navigate="/about"><span>About Us</span><kbd class="text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:border-zinc-800">↵</kbd></div>
        <div class="command-item flex items-center justify-between px-3 py-2 rounded-md text-sm text-zinc-700 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 cursor-pointer transition-colors" data-navigate="/login"><span>Login</span><kbd class="text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:border-zinc-800">↵</kbd></div>
        <div class="command-item flex items-center justify-between px-3 py-2 rounded-md text-sm text-zinc-700 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 cursor-pointer transition-colors" data-navigate="/dashboard"><span>Dashboard</span><kbd class="text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:border-zinc-800">↵</kbd></div>
      </div>
    `;
  }

  backdrop.innerHTML = `
    <div class="command-dialog w-full max-w-lg rounded-xl border border-zinc-200 bg-white text-zinc-950 shadow-2xl dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50 overflow-hidden">
      <div class="command-input-wrapper flex items-center gap-3 px-4 py-3 border-b border-zinc-200 dark:border-zinc-800">
        <svg class="h-4 w-4 shrink-0 text-zinc-400 dark:text-zinc-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
        <input type="text" class="command-input w-full bg-transparent text-sm text-zinc-950 placeholder-zinc-400 dark:text-zinc-50 dark:placeholder-zinc-500 focus:outline-none" placeholder="Type a command or search..." />
        <kbd class="text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:border-zinc-800">ESC</kbd>
      </div>
      <div class="command-list max-h-80 overflow-y-auto p-2 space-y-2">
        ${itemsHtml}
      </div>
    </div>
  `;

  document.body.appendChild(backdrop);
  backdrop.addEventListener("click", (e) => {
    if (e.target === backdrop) {
      bluebird("command", { action: "close" });
    }
  });

  const input = backdrop.querySelector(".command-input");
  input.addEventListener("input", (e) => {
    const query = e.target.value.toLowerCase().trim();
    const items = backdrop.querySelectorAll(".command-item");
    items.forEach((item) => {
      const text = item.textContent.toLowerCase();
      item.style.display = text.includes(query) ? "flex" : "none";
    });
  });

  backdrop.addEventListener("click", (e) => {
    const item = e.target.closest(".command-item");
    if (item && item.getAttribute("data-navigate")) {
      const dest = item.getAttribute("data-navigate");
      if (dest.startsWith("/") && window.Bluebird && typeof window.Bluebird.navigate === "function") {
        window.Bluebird.navigate(dest);
      } else {
        window.location.href = dest;
      }
      bluebird("command", { action: "close" });
    }
  });

  return backdrop;
}

/**
 * Removes backdrops whose associated elements are no longer in the DOM.
 */
function cleanupOrphanedBackdrops() {
  document.querySelectorAll(".drawer-backdrop[data-for]").forEach((backdrop) => {
    const targetId = backdrop.getAttribute("data-for");
    if (!document.getElementById(targetId)) {
      backdrop.remove();
    }
  });
}

/**
 * Initializes responsive mobile drawer navigation menu (`<AutoDrawer />` or `main > aside`).
 * Automatically hides the desktop `<aside>` on screens below `md` (`< 768px`) and shows only
 * the hamburger button in `<header>` to slide out the drawer on mobile.
 */
function initMobileDrawer() {
  const mainEl = document.querySelector("main");
  const aside =
    document.querySelector("aside[data-auto-drawer]") ||
    (mainEl ? mainEl.querySelector(":scope > aside:not(.drawer)") : null);

  let toggle = document.querySelector(".bluebird-drawer-toggle");
  if (!aside) {
    if (toggle) toggle.classList.add("hidden");
    return;
  }

  if (!aside.classList.contains("hidden") && !aside.hasAttribute("data-keep-mobile-inline")) {
    aside.classList.remove("flex");
    aside.classList.add("hidden", "md:flex");
  }

  let overlay = document.querySelector(".bluebird-drawer-overlay");
  if (!overlay) {
    overlay = document.createElement("div");
    overlay.className =
      "bluebird-drawer-overlay fixed inset-0 z-40 bg-black/50 backdrop-blur-xs hidden";
    document.body.appendChild(overlay);
  }

  let drawer = document.querySelector(".bluebird-drawer");
  if (!drawer) {
    drawer = document.createElement("div");
    drawer.className =
      "bluebird-drawer app-sidebar fixed top-0 left-0 z-50 h-full w-72 max-w-[82vw] p-5 overflow-y-auto transition-transform duration-300 -translate-x-full flex flex-col gap-2 shadow-2xl";
    document.body.appendChild(drawer);
  }
  drawer.innerHTML = aside.innerHTML;

  const header = document.querySelector("header");
  const nav = header ? header.querySelector("nav") : null;
  if (!toggle || (header && !header.contains(toggle))) {
    if (!toggle) {
      toggle = document.createElement("button");
      toggle.type = "button";
      toggle.className =
        "bluebird-drawer-toggle app-nav-btn md:hidden mr-2";
      toggle.innerHTML = '<span class="text-lg leading-none" aria-hidden="true">☰</span>';
      toggle.setAttribute("aria-label", "Toggle navigation menu");
    }
    if (nav) {
      nav.insertBefore(toggle, nav.firstChild);
    } else if (header) {
      header.prepend(toggle);
    } else {
      document.body.prepend(toggle);
    }
  }
  toggle.classList.remove("hidden");
}

/**
 * Initializes a single carousel container.
 * @param {HTMLElement} carousel
 * @param {Object} [opts]
 */
function initSingleCarousel(carousel, opts = {}) {
  if (carousel._bb_initialized) return;
  carousel._bb_initialized = true;

  const track = carousel.querySelector(".carousel-track");
  if (!track) return;
  track.classList.add("flex", "overflow-x-auto", "snap-x", "snap-mandatory", "scroll-smooth", "gap-4");

  const items = Array.from(track.querySelectorAll(".carousel-item, .carousel-card"));
  if (items.length === 0) return;

  const prevBtn = carousel.querySelector(".carousel-prev");
  const nextBtn = carousel.querySelector(".carousel-next");
  let indicatorsContainer = carousel.querySelector(".carousel-indicators");
  let currentSlideIndex = 0;
  let programmaticScrollUntil = 0;

  if (indicatorsContainer && indicatorsContainer.children.length === 0) {
    items.forEach((_, idx) => {
      const dot = document.createElement("button");
      dot.className = `carousel-dot h-1.5 rounded-full transition-all cursor-pointer ${
        idx === 0 ? "bg-zinc-900 dark:bg-zinc-100 w-5" : "bg-zinc-300 dark:bg-zinc-700 w-1.5"
      }`;
      dot.setAttribute("aria-label", `Go to slide ${idx + 1}`);
      dot.addEventListener("click", (e) => {
        e.preventDefault();
        scrollToSlide(idx);
      });
      indicatorsContainer.appendChild(dot);
    });
  }

  function scrollToSlide(index) {
    if (index < 0) index = 0;
    if (index >= items.length) index = items.length - 1;
    currentSlideIndex = index;
    const targetItem = items[index];
    if (targetItem) {
      programmaticScrollUntil = Date.now() + 500;
      const trackRect = track.getBoundingClientRect();
      const itemRect = targetItem.getBoundingClientRect();
      const targetLeft = track.scrollLeft + (itemRect.left - trackRect.left);
      track.scrollTo({
        left: Math.max(0, targetLeft),
        behavior: "smooth",
      });
      updateIndicators(index);
    }
  }

  function updateIndicators(activeIndex) {
    if (!indicatorsContainer) return;
    const dots = Array.from(indicatorsContainer.children);
    dots.forEach((dot, idx) => {
      if (idx === activeIndex) {
        dot.className = "carousel-dot w-5 h-1.5 rounded-full transition-all cursor-pointer bg-zinc-900 dark:bg-zinc-100";
      } else {
        dot.className = "carousel-dot w-1.5 h-1.5 rounded-full transition-all cursor-pointer bg-zinc-300 dark:bg-zinc-700";
      }
    });
  }

  let scrollTimeout;
  track.addEventListener("scroll", () => {
    clearTimeout(scrollTimeout);
    scrollTimeout = setTimeout(() => {
      if (Date.now() < programmaticScrollUntil) return;
      const trackRect = track.getBoundingClientRect();
      let closestIndex = 0;
      let minDistance = Infinity;
      items.forEach((item, idx) => {
        const distance = Math.abs(item.getBoundingClientRect().left - trackRect.left);
        if (distance < minDistance) {
          minDistance = distance;
          closestIndex = idx;
        }
      });
      currentSlideIndex = closestIndex;
      updateIndicators(closestIndex);
    }, 60);
  });

  if (prevBtn) {
    prevBtn.addEventListener("click", (e) => {
      e.preventDefault();
      e.stopPropagation();
      scrollToSlide(currentSlideIndex - 1);
    });
  }
  if (nextBtn) {
    nextBtn.addEventListener("click", (e) => {
      e.preventDefault();
      e.stopPropagation();
      scrollToSlide(currentSlideIndex + 1);
    });
  }

  let startX = 0;
  let isDragging = false;
  track.addEventListener(
    "touchstart",
    (e) => {
      startX = e.touches[0].clientX;
      isDragging = true;
    },
    { passive: true }
  );

  track.addEventListener("touchend", (e) => {
    if (!isDragging) return;
    isDragging = false;
    const endX = e.changedTouches[0].clientX;
    const diffX = startX - endX;
    if (Math.abs(diffX) > 35) {
      if (diffX > 0) {
        scrollToSlide(currentSlideIndex + 1);
      } else {
        scrollToSlide(currentSlideIndex - 1);
      }
    }
  });

  track.addEventListener("mousedown", (e) => {
    startX = e.clientX;
    isDragging = true;
    track.style.cursor = "grabbing";
  });

  track.addEventListener("mouseleave", () => {
    isDragging = false;
    track.style.cursor = "grab";
  });

  track.addEventListener("mouseup", (e) => {
    if (!isDragging) return;
    isDragging = false;
    track.style.cursor = "grab";
    const endX = e.clientX;
    const diffX = startX - endX;
    if (Math.abs(diffX) > 35) {
      if (diffX > 0) {
        scrollToSlide(currentSlideIndex + 1);
      } else {
        scrollToSlide(currentSlideIndex - 1);
      }
    }
  });

  const isAutoplay =
    (opts && opts.autoplay) || carousel.getAttribute("data-autoplay") === "true";
  const intervalTime = parseInt(
    (opts && opts.interval) || carousel.getAttribute("data-interval") || 3500,
    10
  );

  if (isAutoplay) {
    if (carousel._bb_auto_interval) clearInterval(carousel._bb_auto_interval);
    const startAuto = () => {
      if (carousel._bb_auto_interval) clearInterval(carousel._bb_auto_interval);
      carousel._bb_auto_interval = setInterval(() => {
        if (!document.body.contains(carousel)) {
          clearInterval(carousel._bb_auto_interval);
          return;
        }
        const nextIdx = (currentSlideIndex + 1) % items.length;
        scrollToSlide(nextIdx);
      }, intervalTime);
    };
    startAuto();
    carousel.addEventListener("mouseenter", () => {
      if (carousel._bb_auto_interval) clearInterval(carousel._bb_auto_interval);
    });
    carousel.addEventListener("mouseleave", startAuto);
  }
}

/**
 * Removes field-level validation errors from a form.
 * @param {HTMLFormElement} form
 */
function clearFieldErrors(form) {
  form.querySelectorAll("[aria-invalid='true']").forEach((el) => el.removeAttribute("aria-invalid"));
  form.querySelectorAll("[data-bb-error-for]").forEach((el) => {
    el.textContent = "";
    el.classList.add("hidden");
  });
}

/**
 * Shows validation errors returned by the server (`{errors: {field: ["msg"]}}`) next to each field.
 * Uses an existing `[data-bb-error-for="field"]` element (PHP helper `field_error('field')`)
 * or creates one right after the input.
 * @param {HTMLFormElement} form
 * @param {Record<string, string|string[]>} errors
 */
function showFieldErrors(form, errors) {
  if (!form || !errors || typeof errors !== "object") return;
  let first = null;
  for (const [field, messages] of Object.entries(errors)) {
    const msg = Array.isArray(messages) ? messages[0] : String(messages);
    const input = form.querySelector(`[name="${CSS.escape(field)}"], [name="${CSS.escape(field)}[]"]`);
    if (input) {
      input.setAttribute("aria-invalid", "true");
      first = first || input;
    }
    let slot = form.querySelector(`[data-bb-error-for="${CSS.escape(field)}"]`);
    if (!slot && input) {
      slot = document.createElement("p");
      slot.setAttribute("data-bb-error-for", field);
      slot.className = "mt-1.5 text-xs font-medium text-rose-600 dark:text-rose-400";
      (input.closest("[data-bb-field]") || input).insertAdjacentElement("afterend", slot);
    }
    if (slot) {
      slot.textContent = msg;
      slot.classList.remove("hidden");
    }
  }
  if (first && typeof first.focus === "function") first.focus();
}

const DEFAULT_SPINNER_SVG =
  '<svg class="animate-spin h-4 w-4 shrink-0 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>';

(function setupDeclarativeListeners() {
  if (window.__BLUEBIRD_UI_BOUND__) return;
  window.__BLUEBIRD_UI_BOUND__ = true;

  document.addEventListener("click", async (e) => {
    if (
      e.target.tagName === "DIALOG" &&
      e.target.getAttribute("data-bb-modal") === "true" &&
      e.target.getAttribute("data-backdrop-close") !== "false"
    ) {
      e.target.close();
      return;
    }

    const tabTrigger = e.target.closest("[data-tab-target], .tab-trigger");
    if (tabTrigger) {
      const targetId =
        tabTrigger.getAttribute("data-tab-target") ||
        (tabTrigger.getAttribute("href") || "").replace("#", "");
      if (targetId) {
        e.preventDefault();
        bluebird("tab", { id: targetId });
      }
      return;
    }

    const popoverTrigger = e.target.closest("[data-popover-target]");
    if (popoverTrigger) {
      const popoverId = popoverTrigger.getAttribute("data-popover-target");
      bluebird("popover", { id: popoverId, action: "toggle" });
    }
    if (!e.target.closest(".popover") && !e.target.closest("[data-popover-target]")) {
      document.querySelectorAll(".popover.open").forEach((p) => {
        p.classList.remove("open");
        p.classList.add("hidden");
      });
    }

    const mobileToggle = e.target.closest(".bluebird-drawer-toggle");
    if (mobileToggle) {
      e.preventDefault();
      e.stopPropagation();
      initMobileDrawer();
      const drawer = document.querySelector(".bluebird-drawer");
      const overlay = document.querySelector(".bluebird-drawer-overlay");
      if (drawer && overlay) {
        const isOpen = drawer.classList.contains("open");
        if (isOpen) {
          drawer.classList.remove("open", "translate-x-0");
          drawer.classList.add("-translate-x-full");
          overlay.classList.add("hidden");
          overlay.classList.remove("open");
          document.body.style.overflow = "";
        } else {
          drawer.classList.remove("-translate-x-full");
          drawer.classList.add("open", "translate-x-0");
          overlay.classList.remove("hidden");
          overlay.classList.add("open");
          document.body.style.overflow = "hidden";
        }
      }
      return;
    }

    if (e.target.closest(".bluebird-drawer-overlay")) {
      const drawer = document.querySelector(".bluebird-drawer");
      const overlay = document.querySelector(".bluebird-drawer-overlay");
      if (drawer) {
        drawer.classList.remove("open", "translate-x-0");
        drawer.classList.add("-translate-x-full");
      }
      if (overlay) {
        overlay.classList.add("hidden");
        overlay.classList.remove("open");
      }
      document.body.style.overflow = "";
      return;
    }

    if (e.target.closest(".bluebird-drawer a")) {
      const drawer = document.querySelector(".bluebird-drawer");
      const overlay = document.querySelector(".bluebird-drawer-overlay");
      if (drawer) {
        drawer.classList.remove("open", "translate-x-0");
        drawer.classList.add("-translate-x-full");
      }
      if (overlay) {
        overlay.classList.add("hidden");
        overlay.classList.remove("open");
      }
      document.body.style.overflow = "";
    }

    const drawerTrigger = e.target.closest("[data-drawer-target]");
    if (drawerTrigger) {
      e.preventDefault();
      const id = drawerTrigger.getAttribute("data-drawer-target");
      bluebird("drawer", { id, action: "toggle" });
      return;
    }

    const drawerClose = e.target.closest("[data-drawer-close]");
    if (drawerClose) {
      e.preventDefault();
      const drawerEl = drawerClose.closest(".drawer");
      if (drawerEl && drawerEl.id) {
        bluebird("drawer", { id: drawerEl.id, action: "close" });
      }
      return;
    }

    const copyTrigger = e.target.closest("[data-copy]");
    if (copyTrigger) {
      e.preventDefault();
      const targetAttr = copyTrigger.getAttribute("data-copy");
      let textToCopy = targetAttr;
      if (targetAttr && (targetAttr.startsWith("#") || targetAttr.startsWith("."))) {
        const targetEl = document.querySelector(targetAttr);
        if (targetEl) {
          textToCopy =
            targetEl.value !== undefined
              ? targetEl.value
              : targetEl.innerText || targetEl.textContent;
        }
      }
      if (textToCopy) {
        const text = textToCopy.trim();
        // navigator.clipboard only exists on HTTPS/localhost and can be denied:
        // fall back to a hidden textarea + execCommand (works on http://LAN-IP too).
        const legacyCopy = () => {
          const ta = document.createElement("textarea");
          ta.value = text;
          ta.setAttribute("readonly", "");
          ta.style.cssText = "position:fixed;top:0;left:0;opacity:0;pointer-events:none";
          (copyTrigger.closest("dialog") || document.body).appendChild(ta);
          ta.select();
          let ok = false;
          try { ok = document.execCommand("copy"); } catch (_) { ok = false; }
          ta.remove();
          return ok;
        };
        const done = (ok) => {
          if (ok) copyTrigger.classList.add("copied");
          if (typeof bluebird === "function") {
            bluebird("toast", ok
              ? {
                  title: lang() ? "Copiado al portapapeles" : "Copied to clipboard",
                  description: text.length > 50 ? text.substring(0, 50) + "..." : text,
                  type: "success",
                  duration: 2500,
                }
              : {
                  title: lang() ? "No se pudo copiar" : "Could not copy",
                  description: lang() ? "Seleccioná el texto y copialo a mano." : "Select the text and copy it manually.",
                  type: "error",
                });
          }
          if (ok) setTimeout(() => copyTrigger.classList.remove("copied"), 2000);
        };
        if (navigator.clipboard && window.isSecureContext) {
          navigator.clipboard.writeText(text).then(() => done(true), () => done(legacyCopy()));
        } else {
          done(legacyCopy());
        }
      }
      return;
    }

    const confirmTrigger = e.target.closest("[data-confirm]");
    if (confirmTrigger) {
      if (confirmTrigger.__bb_confirmed__) {
        confirmTrigger.__bb_confirmed__ = false;
      } else {
        e.preventDefault();
        e.stopImmediatePropagation();
        const msg = confirmTrigger.getAttribute("data-confirm") || "Are you sure?";
        showConfirmModal(msg).then((ok) => {
          if (ok) {
            confirmTrigger.__bb_confirmed__ = true;
            confirmTrigger.click();
          }
        });
        return;
      }
    }

    const scrollTrigger = e.target.closest("[data-scroll-to]");
    if (scrollTrigger) {
      e.preventDefault();
      const targetId = scrollTrigger.getAttribute("data-scroll-to");
      const targetEl = document.querySelector(targetId);
      if (targetEl) {
        targetEl.scrollIntoView({ behavior: "smooth", block: "start" });
      }
      return;
    }

    const passToggle = e.target.closest("[data-password-toggle]");
    if (passToggle) {
      e.preventDefault();
      const targetSelector = passToggle.getAttribute("data-password-toggle");
      const input = targetSelector
        ? document.querySelector(targetSelector)
        : passToggle.closest(".input-group, .form-input-group, div")?.querySelector("input") ||
          passToggle.previousElementSibling;
      if (input && (input.type === "password" || input.type === "text")) {
        const isPassword = input.type === "password";
        input.type = isPassword ? "text" : "password";
        passToggle.classList.toggle("showing", isPassword);
        passToggle.setAttribute("aria-pressed", isPassword ? "true" : "false");
      }
      return;
    }

    const stepUp = e.target.closest("[data-step-up]");
    if (stepUp) {
      e.preventDefault();
      const targetInput =
        document.querySelector(stepUp.getAttribute("data-step-up")) ||
        stepUp.closest(".stepper")?.querySelector('input[type="number"]');
      if (targetInput && typeof targetInput.stepUp === "function") {
        targetInput.stepUp();
        targetInput.dispatchEvent(new Event("input", { bubbles: true }));
        targetInput.dispatchEvent(new Event("change", { bubbles: true }));
      }
      return;
    }

    const stepDown = e.target.closest("[data-step-down]");
    if (stepDown) {
      e.preventDefault();
      const targetInput =
        document.querySelector(stepDown.getAttribute("data-step-down")) ||
        stepDown.closest(".stepper")?.querySelector('input[type="number"]');
      if (targetInput && typeof targetInput.stepDown === "function") {
        targetInput.stepDown();
        targetInput.dispatchEvent(new Event("input", { bubbles: true }));
        targetInput.dispatchEvent(new Event("change", { bubbles: true }));
      }
      return;
    }

    const selectItem = e.target.closest("[data-select-value]");
    if (selectItem) {
      const val = selectItem.getAttribute("data-select-value");
      const targetSelector =
        selectItem.getAttribute("data-select-target") ||
        selectItem.closest("[data-select-container]")?.getAttribute("data-select-target");
      if (targetSelector) {
        const targetEl = document.querySelector(targetSelector);
        if (targetEl) {
          if (targetEl.tagName === "INPUT" || targetEl.tagName === "SELECT") {
            targetEl.value = val;
            targetEl.dispatchEvent(new Event("input", { bubbles: true }));
            targetEl.dispatchEvent(new Event("change", { bubbles: true }));
          } else {
            targetEl.textContent = selectItem.textContent.trim();
          }
        }
      }
      const parentDropdown = selectItem.closest(".dropdown-content, .popover-content");
      if (parentDropdown) {
        parentDropdown.classList.remove("open");
      }
    }

    const modalTrigger = e.target.closest("[data-toggle='modal'], [data-modal-target], [data-dialog-target]");
    if (modalTrigger) {
      e.preventDefault();
      const targetSelector =
        modalTrigger.getAttribute("data-modal-target") ||
        modalTrigger.getAttribute("data-dialog-target") ||
        modalTrigger.getAttribute("data-target") ||
        modalTrigger.getAttribute("href");
      if (targetSelector) {
        const dialog =
          document.getElementById(targetSelector.replace(/^#/, "")) ||
          document.querySelector(targetSelector);
        if (dialog && typeof dialog.showModal === "function") {
          dialog.showModal();
        }
      }
      return;
    }

    const dismissTrigger = e.target.closest("[data-dismiss='modal'], [data-close-dialog], [data-close-modal]");
    if (dismissTrigger) {
      e.preventDefault();
      const targetAttr = dismissTrigger.getAttribute("data-target") || "";
      const dialog =
        dismissTrigger.closest("dialog") ||
        (targetAttr
          ? document.getElementById(targetAttr.replace(/^#/, "")) ||
            document.querySelector(targetAttr)
          : null);
      if (dialog && typeof dialog.close === "function") {
        dialog.close();
      }
      return;
    }

    const themeTrigger = e.target.closest('[data-toggle="theme"]');
    if (themeTrigger) {
      e.preventDefault();
      const html = document.documentElement;
      const current = html.getAttribute("data-theme") || (html.classList.contains("dark") ? "dark" : "light");
      const next = current === "dark" ? "light" : "dark";
      html.setAttribute("data-theme", next);
      html.classList.toggle("dark", next === "dark");
      const themeMeta = document.querySelector('meta[name="theme-color"]');
      if (themeMeta) {
        themeMeta.setAttribute("content", themeColorFor(next));
      }
      try {
        localStorage.setItem("bluebird-theme", next);
      } catch (err) {}
      return;
    }

    const toastTrigger = e.target.closest("[data-toast]");
    if (toastTrigger) {
      e.preventDefault();
      const desc = toastTrigger.getAttribute("data-toast") || "";
      const title = toastTrigger.getAttribute("data-toast-title") || "";
      const type = toastTrigger.getAttribute("data-toast-type") || "info";
      if (typeof bluebird === "function") {
        bluebird("toast", { title, description: desc, type });
      }
      return;
    }

    const snackbarTrigger = e.target.closest("[data-snackbar]");
    if (snackbarTrigger) {
      e.preventDefault();
      const message = snackbarTrigger.getAttribute("data-snackbar") || "";
      const type = snackbarTrigger.getAttribute("data-snackbar-type") || "info";
      if (typeof bluebird === "function") {
        bluebird("snackbar", { message, type });
      }
      return;
    }

    const bbButton = e.target.closest('button[data-bb-button="true"]');
    if (bbButton) {
      if (bbButton.disabled || bbButton.getAttribute("aria-busy") === "true") {
        e.preventDefault();
        return;
      }

      const confirmMsg = bbButton.getAttribute("data-bb-confirm");
      if (confirmMsg) {
        e.preventDefault();
        const variant = bbButton.getAttribute("data-bb-btn-action")?.includes("elimin") ? "danger" : "primary";
        const ok = await showConfirmModal(confirmMsg, { variant });
        if (!ok) return;
      }

      const cfg = bbButton.__bb_btn_config__ || {};
      const btnAction = bbButton.getAttribute("data-bb-btn-action");
      const btnUrl = bbButton.getAttribute("data-bb-btn-url");
      const method = (
        bbButton.getAttribute("data-bb-btn-method") ||
        bbButton.getAttribute("data-bb-method") ||
        "POST"
      ).toUpperCase();
      const loadingText = bbButton.getAttribute("data-bb-loading-text");
      const wantsSpinner = bbButton.getAttribute("data-bb-spinner") === "true";
      const partialTarget = bbButton.getAttribute("data-bb-partial");
      const redirectTo = bbButton.getAttribute("data-bb-redirect");
      const toastAttr = bbButton.getAttribute("data-bb-toast");

      let payload = {};
      const rawPayload = bbButton.getAttribute("data-bb-payload");
      if (rawPayload) {
        try {
          payload = JSON.parse(rawPayload);
        } catch {}
      }
      if (typeof cfg.dataFn === "function") {
        try {
          const extra = await cfg.dataFn(payload, { button: bbButton, event: e, Bluebird: window.Bluebird });
          if (extra && typeof extra === "object") {
            payload = { ...payload, ...extra };
          }
        } catch {}
      }

      const hasRemoteCall = Boolean(btnAction || btnUrl);
      if (!hasRemoteCall && typeof cfg.onClick === "function") {
        const clickResult = cfg.onClick(e, { button: bbButton, payload, Bluebird: window.Bluebird });
        if (clickResult && typeof clickResult.then === "function") {
          const origHtml = bbButton.innerHTML;
          bbButton.disabled = true;
          bbButton.setAttribute("aria-busy", "true");
          bbButton.classList.add("is-pending");
          if (loadingText || wantsSpinner) {
            const sp = wantsSpinner ? cfg.spinnerHtml || DEFAULT_SPINNER_SVG : "";
            bbButton.innerHTML = `${sp}<span>${escapeClientHtml(loadingText || bbButton.textContent || "")}</span>`;
          }
          if (typeof cfg.onLoading === "function") cfg.onLoading(true, { button: bbButton });
          try {
            const res = await clickResult;
            if (typeof cfg.onSuccess === "function") await cfg.onSuccess(res, { button: bbButton, Bluebird: window.Bluebird });
          } catch (err) {
            if (typeof cfg.onError === "function") await cfg.onError(err, { button: bbButton, Bluebird: window.Bluebird });
          } finally {
            bbButton.disabled = false;
            bbButton.removeAttribute("aria-busy");
            bbButton.classList.remove("is-pending");
            bbButton.innerHTML = origHtml;
            if (typeof cfg.onLoading === "function") cfg.onLoading(false, { button: bbButton });
            if (typeof cfg.onFinish === "function") await cfg.onFinish({ button: bbButton, Bluebird: window.Bluebird });
          }
        }
        return;
      }

      if (!hasRemoteCall) return;
      e.preventDefault();

      const ctxObj = { button: bbButton, event: e, payload, Bluebird: window.Bluebird };
      if (typeof cfg.onBefore === "function") {
        const shouldProceed = await cfg.onBefore(payload, ctxObj);
        if (shouldProceed === false) return;
        if (shouldProceed && typeof shouldProceed === "object") {
          payload = { ...payload, ...shouldProceed };
        }
      }
      if (typeof cfg.onClick === "function") {
        await cfg.onClick(e, ctxObj);
      }

      const origHtml = bbButton.innerHTML;
      bbButton.disabled = true;
      bbButton.setAttribute("aria-busy", "true");
      bbButton.classList.add("is-pending");
      if (loadingText || wantsSpinner) {
        const sp = wantsSpinner ? cfg.spinnerHtml || DEFAULT_SPINNER_SVG : "";
        bbButton.innerHTML = `${sp}<span>${escapeClientHtml(loadingText || bbButton.textContent.trim())}</span>`;
      }
      if (typeof cfg.onLoading === "function") {
        cfg.onLoading(true, ctxObj);
      }

      let finalOutcome = null;
      try {
        let result;
        if (btnAction && window.Bluebird && typeof window.Bluebird.action === "function") {
          result = await window.Bluebird.action(btnAction, payload, {
            url: btnUrl || undefined,
            partial: partialTarget === "true" ? true : partialTarget || false,
          });
        } else if (btnUrl) {
          const csrf = window.Bluebird?.getCsrfToken?.() || "";
          const headers = {
            "X-Requested-With": "XMLHttpRequest",
            "X-Bluebird-Client-Router": "1",
          };
          if (csrf) headers["X-CSRF-Token"] = csrf;
          let targetUrl = btnUrl;
          const fetchOpts = { method, headers, credentials: "include" };
          if (method === "GET") {
            const qs = new URLSearchParams(payload).toString();
            if (qs) targetUrl += (targetUrl.includes("?") ? "&" : "?") + qs;
          } else {
            headers["Content-Type"] = "application/json";
            fetchOpts.body = JSON.stringify(csrf ? { _csrf: csrf, ...payload } : payload);
          }
          const res = await fetch(targetUrl, fetchOpts);
          const redir = res.headers.get("X-Bluebird-Redirect");
          if (redir) {
            await window.Bluebird.navigate(redir);
            return;
          }
          const ct = res.headers.get("content-type") || "";
          result = ct.includes("application/json") ? await res.json() : await res.text();
          if (!res.ok) {
            const msg = result?.message || result?.msg || result?.error || `HTTP ${res.status}`;
            const errObj = new Error(msg);
            errObj.data = result;
            errObj.status = res.status;
            throw errObj;
          }
        }

        if (result && result.status === "error") {
          const errObj = new Error(result.message || result.error || "Action failed");
          errObj.data = result;
          throw errObj;
        }

        finalOutcome = result;
        const msg =
          toastAttr && toastAttr !== "true" && toastAttr !== "false"
            ? toastAttr
            : result?.message || result?.data?.message;
        if (msg && toastAttr !== "false" && typeof bluebird === "function") {
          bluebird("toast", { title: lang() ? "Listo" : "Success", description: msg, type: "success" });
        }

        if (typeof cfg.onSuccess === "function") {
          await cfg.onSuccess(result, ctxObj);
        }

        if (redirectTo) {
          await window.Bluebird.navigate(redirectTo);
        }
      } catch (err) {
        finalOutcome = err;
        if (toastAttr !== "false" && typeof bluebird === "function" && typeof cfg.onError !== "function") {
          bluebird("toast", {
            title: "Error",
            description: err.message || "Operation failed",
            type: "error",
          });
        }
        if (typeof cfg.onError === "function") {
          await cfg.onError(err, ctxObj);
        }
      } finally {
        bbButton.disabled = false;
        bbButton.removeAttribute("aria-busy");
        bbButton.classList.remove("is-pending");
        bbButton.innerHTML = origHtml;
        if (typeof cfg.onLoading === "function") {
          cfg.onLoading(false, ctxObj);
        }
        if (typeof cfg.onFinish === "function") {
          await cfg.onFinish(finalOutcome, ctxObj);
        }
      }
      return;
    }

    const actionBtn = e.target.closest("button[data-action], a[data-action]");
    if (actionBtn) {
      e.preventDefault();
      const actionName = actionBtn.getAttribute("data-action");
      if (actionName && window.Bluebird && typeof window.Bluebird.action === "function") {
        let payload = {};
        const rawArgs = actionBtn.getAttribute("data-args") || actionBtn.getAttribute("data-payload");
        if (rawArgs) {
          try {
            payload = JSON.parse(rawArgs);
          } catch {}
        }
        const partialTarget = actionBtn.getAttribute("data-partial");
        actionBtn.disabled = true;
        actionBtn.setAttribute("aria-busy", "true");
        actionBtn.classList.add("is-pending");
        window.Bluebird.action(actionName, payload, {
          url: actionBtn.getAttribute("data-url") || undefined,
          partial: partialTarget === "true" ? true : partialTarget || false,
        }).catch((err) => {
          if (typeof bluebird === "function") {
            bluebird("toast", { title: "Error", description: err.message || "Action failed", type: "error" });
          } else {
            console.error("[BLUEBIRD ACTION]", err);
          }
        }).finally(() => {
          actionBtn.disabled = false;
          actionBtn.removeAttribute("aria-busy");
          actionBtn.classList.remove("is-pending");
        });
      }
      return;
    }

    if (!e.target.closest(".dropdown") && !e.target.closest(".popover")) {
      document.querySelectorAll(".dropdown-content.open, .popover-content.open").forEach((el) => {
        el.classList.remove("open");
      });
    }
  });

  document.addEventListener("input", (e) => {
    const filterInput = e.target.closest("[data-filter-target]");
    if (filterInput) {
      const targetSelector = filterInput.getAttribute("data-filter-target");
      const targetContainer = document.querySelector(targetSelector);
      if (targetContainer) {
        const query = filterInput.value.toLowerCase().trim();
        const items = targetContainer.querySelectorAll("[data-filter-item], li, tr, .card, .dropdown-item, .item");
        let visibleCount = 0;
        items.forEach((item) => {
          const text = item.textContent.toLowerCase();
          const matches = text.includes(query);
          item.style.display = matches ? "" : "none";
          if (matches) visibleCount++;
        });
        const emptyMsg = targetContainer.querySelector(".no-filter-results");
        if (emptyMsg) {
          emptyMsg.style.display = visibleCount === 0 ? "block" : "none";
        }
      }
    }

    if (e.target.matches("textarea[data-auto-resize]")) {
      resizeTextarea(e.target);
    }
  });

  document.addEventListener("submit", async (e) => {
    const actionForm = e.target.closest("form[data-action]:not([data-bb-form])");
    if (actionForm && window.Bluebird && typeof window.Bluebird.action === "function") {
      e.preventDefault();
      const actionName = actionForm.getAttribute("data-action");
      const submitButtons = actionForm.querySelectorAll('button[type="submit"], input[type="submit"]');
      submitButtons.forEach((btn) => {
        btn.disabled = true;
        btn.setAttribute("aria-busy", "true");
      });
      actionForm.classList.add("is-pending");
      clearFieldErrors(actionForm);
      const formData = new FormData(actionForm);
      const payload = {};
      formData.forEach((val, key) => {
        payload[key] = val;
      });
      const partialAttr = actionForm.getAttribute("data-partial");
      try {
        const res = await window.Bluebird.action(actionName, payload, {
          url: actionForm.getAttribute("action") || window.location.pathname,
          partial: partialAttr === "true" ? true : partialAttr || false,
        });
        if (res && (res.message || res.data?.message) && typeof bluebird === "function") {
          bluebird("toast", {
            title: res.status === "error" ? "Error" : (lang() ? "Listo" : "Success"),
            description: res.message || res.data?.message,
            type: res.status === "error" ? "error" : "success",
          });
        }
      } catch (err) {
        showFieldErrors(actionForm, err.errors || err.data?.errors);
        if (typeof bluebird === "function") {
          bluebird("toast", { title: "Error", description: err.message || "Error", type: "error" });
        }
      } finally {
        submitButtons.forEach((btn) => {
          btn.disabled = false;
          btn.removeAttribute("aria-busy");
        });
        actionForm.classList.remove("is-pending");
      }
      return;
    }

    const form = e.target.closest("form[data-bb-form]");
    if (!form) return;
    e.preventDefault();

    if (form.getAttribute("aria-busy") === "true") return;

    const confirmMsg = form.getAttribute("data-bb-confirm");
    if (confirmMsg) {
      const ok = await showConfirmModal(confirmMsg);
      if (!ok) return;
    }

    const cfg = form.__bb_form_config__ || {};
    const actionUrl = form.getAttribute("action") || window.location.pathname;
    const actionName = form.getAttribute("data-bb-action") || form.getAttribute("data-action");
    const method = (form.getAttribute("method") || "POST").toUpperCase();
    const autoDisable = form.getAttribute("data-bb-auto-disable") !== "false";
    const disableInputs = form.getAttribute("data-bb-disable-inputs") === "true";
    const loadingText = form.getAttribute("data-bb-loading-text");
    const wantsSpinner = form.getAttribute("data-bb-spinner") === "true";
    const resetOnSuccess = form.getAttribute("data-bb-reset") === "true";
    const redirectAttr = form.getAttribute("data-bb-redirect");
    const partialAttr = form.getAttribute("data-bb-partial") || form.getAttribute("data-partial");
    const toastAttr = form.getAttribute("data-bb-toast");
    const explicitJsonAttr = form.getAttribute("data-bb-json");

    const rawFormData = new FormData(form);
    let hasBinaryFile = false;
    let payload = {};

    rawFormData.forEach((val, key) => {
      if (typeof File !== "undefined" && val instanceof File) {
        if (val.size > 0 || val.name) {
          hasBinaryFile = true;
        } else {
          return;
        }
      }
      if (Object.prototype.hasOwnProperty.call(payload, key)) {
        if (!Array.isArray(payload[key])) {
          payload[key] = [payload[key]];
        }
        payload[key].push(val);
      } else {
        payload[key] = val;
      }
    });

    const extraAttr = form.getAttribute("data-bb-extra");
    if (extraAttr) {
      try {
        const parsedExtra = JSON.parse(extraAttr);
        if (parsedExtra && typeof parsedExtra === "object") {
          payload = { ...payload, ...parsedExtra };
        }
      } catch {}
    }

    let customHeaders = {};
    const rawHeaders = form.getAttribute("data-bb-headers");
    if (rawHeaders) {
      try {
        customHeaders = JSON.parse(rawHeaders);
      } catch {}
    }

    const csrfToken = window.Bluebird?.getCsrfToken?.() || "";
    const formCtx = {
      form,
      event: e,
      formData: rawFormData,
      payload,
      Bluebird: window.Bluebird,
    };

    if (typeof cfg.dataFn === "function") {
      try {
        const dynamicExtra = await cfg.dataFn(payload, formCtx);
        if (dynamicExtra && typeof dynamicExtra === "object") {
          payload = { ...payload, ...dynamicExtra };
          formCtx.payload = payload;
        }
      } catch (err) {
        console.error("[BLUEBIRD FORM dataFn ERROR]:", err);
      }
    }

    if (typeof cfg.onBefore === "function") {
      try {
        const beforeRes = await cfg.onBefore(payload, formCtx);
        if (beforeRes === false) {
          return;
        }
        if (beforeRes && typeof beforeRes === "object" && !(beforeRes instanceof FormData)) {
          payload = { ...payload, ...beforeRes };
          formCtx.payload = payload;
        }
      } catch (err) {
        if (typeof cfg.onError === "function") {
          await cfg.onError(err, formCtx);
        }
        return;
      }
    }

    const loadingSlot = form.querySelector('[data-bb-form-slot="loading"]');
    const errorSlot = form.querySelector('[data-bb-form-slot="error"]');
    const successSlot = form.querySelector('[data-bb-form-slot="success"]');

    if (errorSlot) errorSlot.classList.add("hidden");
    if (successSlot) successSlot.classList.add("hidden");
    if (loadingSlot) loadingSlot.classList.remove("hidden");
    clearFieldErrors(form);

    form.setAttribute("aria-busy", "true");
    form.classList.add("is-pending");

    const submitButtons = Array.from(
      form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])')
    );
    const savedButtonStates = [];

    if (autoDisable) {
      submitButtons.forEach((btn) => {
        savedButtonStates.push({
          btn,
          disabled: btn.disabled,
          html: btn.innerHTML,
          value: btn.value,
        });
        btn.disabled = true;
        btn.setAttribute("aria-busy", "true");
        btn.classList.add("is-pending");
        const btnLoadingText = btn.getAttribute("data-loading-text") || loadingText;
        if (btn.tagName === "BUTTON" && (btnLoadingText || wantsSpinner)) {
          const sp = wantsSpinner ? cfg.spinnerHtml || DEFAULT_SPINNER_SVG : "";
          const label = btnLoadingText || btn.textContent.trim();
          btn.innerHTML = `${sp}<span>${escapeClientHtml(label)}</span>`;
        } else if (btn.tagName === "INPUT" && btnLoadingText) {
          btn.value = btnLoadingText;
        }
      });
    }

    const formInputs = disableInputs
      ? Array.from(form.querySelectorAll("input, select, textarea")).filter((el) => !el.disabled)
      : [];
    formInputs.forEach((inp) => {
      inp.disabled = true;
    });

    if (typeof cfg.onLoading === "function") {
      try {
        cfg.onLoading(true, formCtx);
      } catch {}
    }

    let finalOutcome = null;
    try {
      let responseObj = null;
      let parsedBody = null;

      if (actionName && window.Bluebird && typeof window.Bluebird.action === "function") {
        parsedBody = await window.Bluebird.action(actionName, payload, {
          url: actionUrl,
          partial: partialAttr === "true" ? true : partialAttr || false,
        });
        if (parsedBody && parsedBody.status === "error") {
          const actionErr = new Error(
            parsedBody.message || parsedBody.error || "Action validation failed"
          );
          actionErr.data = parsedBody;
          actionErr.errors = parsedBody.errors;
          throw actionErr;
        }
      } else {
        const headers = {
          "X-Requested-With": "XMLHttpRequest",
          "X-Bluebird-Client-Router": "1",
          ...customHeaders,
        };
        if (csrfToken) {
          headers["X-CSRF-Token"] = csrfToken;
        }
        if (partialAttr) {
          headers["X-Bluebird-Partial"] = "1";
        }

        const sendAsMultipart = explicitJsonAttr === "false" || hasBinaryFile;
        let targetUrl = actionUrl;
        const fetchOptions = {
          method,
          headers,
          credentials: "include",
        };

        if (method === "GET") {
          const qs = new URLSearchParams();
          Object.entries(payload).forEach(([k, v]) => {
            if (v !== undefined && v !== null) qs.append(k, String(v));
          });
          const qsStr = qs.toString();
          if (qsStr) {
            targetUrl += (targetUrl.includes("?") ? "&" : "?") + qsStr;
          }
        } else if (sendAsMultipart) {
          if (csrfToken && !rawFormData.has("_csrf")) {
            rawFormData.append("_csrf", csrfToken);
          }
          Object.entries(payload).forEach(([k, v]) => {
            if (!rawFormData.has(k) && v !== undefined && v !== null) {
              rawFormData.append(k, typeof v === "object" ? JSON.stringify(v) : String(v));
            }
          });
          fetchOptions.body = rawFormData;
        } else {
          headers["Content-Type"] = "application/json";
          const bodyPayload = csrfToken ? { _csrf: csrfToken, ...payload } : payload;
          fetchOptions.body = JSON.stringify(bodyPayload);
        }

        if (method !== "GET" && window.Bluebird && typeof window.Bluebird.clearPrefetch === "function") {
          window.Bluebird.clearPrefetch();
        }

        responseObj = await fetch(targetUrl, fetchOptions);

        const redirectHeader = responseObj.headers.get("X-Bluebird-Redirect");
        if (redirectHeader) {
          if (typeof cfg.onSuccess === "function") {
            await cfg.onSuccess({ redirect: redirectHeader }, { ...formCtx, response: responseObj });
          }
          if (window.Bluebird && typeof window.Bluebird.navigate === "function") {
            await window.Bluebird.navigate(redirectHeader);
          } else {
            window.location.href = redirectHeader;
          }
          return;
        }

        if (responseObj.redirected && responseObj.url) {
          if (typeof cfg.onSuccess === "function") {
            await cfg.onSuccess({ redirect: responseObj.url }, { ...formCtx, response: responseObj });
          }
          if (window.Bluebird && typeof window.Bluebird.navigate === "function") {
            await window.Bluebird.navigate(responseObj.url);
          } else {
            window.location.href = responseObj.url;
          }
          return;
        }

        const contentType = responseObj.headers.get("content-type") || "";
        if (contentType.includes("application/json")) {
          parsedBody = await responseObj.json();
        } else {
          const textBody = await responseObj.text();
          if (partialAttr && responseObj.ok) {
            const selector =
              partialAttr === "true" ? ".page-content, [data-bb-outlet]" : partialAttr;
            const targetEl = document.querySelector(selector);
            if (targetEl) {
              if (window.Bluebird?.unmountNonPersistent) {
                window.Bluebird.unmountNonPersistent(targetEl);
              }
              targetEl.innerHTML = textBody;
              if (window.Bluebird?.init) {
                window.Bluebird.init(targetEl);
              }
            }
          }
          parsedBody = { ok: responseObj.ok, status: responseObj.status, html: textBody };
        }

        if (!responseObj.ok || (parsedBody && parsedBody.status === "error")) {
          const errMsg =
            parsedBody?.message ||
            parsedBody?.msg ||
            parsedBody?.error ||
            `Request failed (${responseObj.status})`;
          const reqErr = new Error(errMsg);
          reqErr.status = responseObj.status;
          reqErr.data = parsedBody;
          reqErr.errors = parsedBody?.errors;
          throw reqErr;
        }
      }

      finalOutcome = parsedBody;

      if (loadingSlot) loadingSlot.classList.add("hidden");
      if (successSlot) successSlot.classList.remove("hidden");

      if (resetOnSuccess) {
        form.reset();
      }

      const toastMsg =
        toastAttr && toastAttr !== "true" && toastAttr !== "false"
          ? toastAttr
          : parsedBody?.message || parsedBody?.msg || parsedBody?.data?.message;

      if (toastMsg && toastAttr !== "false" && typeof bluebird === "function") {
        bluebird("toast", {
          title: lang() ? "Listo" : "Success",
          description: toastMsg,
          type: "success",
        });
      }

      if (typeof cfg.onSuccess === "function") {
        await cfg.onSuccess(parsedBody, { ...formCtx, response: responseObj });
      }

      const targetRedirect =
        redirectAttr || (parsedBody?.navigated ? null : parsedBody?.redirect || parsedBody?.data?.redirect);
      if (targetRedirect) {
        if (window.Bluebird && typeof window.Bluebird.navigate === "function") {
          await window.Bluebird.navigate(targetRedirect);
        } else {
          window.location.href = targetRedirect;
        }
      }
    } catch (err) {
      finalOutcome = err;
      showFieldErrors(form, err.errors || err.data?.errors);
      if (loadingSlot) loadingSlot.classList.add("hidden");
      if (errorSlot) {
        errorSlot.classList.remove("hidden");
        const errTarget = errorSlot.querySelector("[data-bb-error-message]");
        if (errTarget) {
          errTarget.textContent = err.message || "Error submitting form";
        }
      }

      if (toastAttr !== "false" && typeof bluebird === "function" && typeof cfg.onError !== "function") {
        bluebird("toast", {
          title: "Error",
          description: err.message || "Request failed",
          type: "error",
        });
      }

      if (typeof cfg.onError === "function") {
        await cfg.onError(err.data || { message: err.message, error: err }, {
          ...formCtx,
          error: err,
        });
      }
    } finally {
      if (loadingSlot) loadingSlot.classList.add("hidden");
      form.removeAttribute("aria-busy");
      form.classList.remove("is-pending");

      savedButtonStates.forEach(({ btn, disabled, html: origHtml, value: origVal }) => {
        btn.disabled = disabled;
        btn.removeAttribute("aria-busy");
        btn.classList.remove("is-pending");
        if (btn.tagName === "BUTTON") {
          btn.innerHTML = origHtml;
        } else if (btn.tagName === "INPUT") {
          btn.value = origVal;
        }
      });

      formInputs.forEach((inp) => {
        inp.disabled = false;
      });

      if (typeof cfg.onLoading === "function") {
        try {
          cfg.onLoading(false, formCtx);
        } catch {}
      }

      if (typeof cfg.onFinish === "function") {
        try {
          await cfg.onFinish(finalOutcome, formCtx);
        } catch {}
      }
    }
  });

  document.addEventListener("keydown", (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === "k") {
      e.preventDefault();
      if (typeof bluebird === "function") {
        bluebird("command", { action: "toggle" });
      }
    } else if (e.key === "Escape") {
      const openCommand = document.querySelector(".command-backdrop.open");
      if (openCommand && typeof bluebird === "function") {
        bluebird("command", { action: "close" });
      }
      document.querySelectorAll(".drawer.open").forEach((d) => {
        if (d.id) bluebird("drawer", { id: d.id, action: "close" });
      });
      const mobileDrawer = document.querySelector(".bluebird-drawer.open");
      if (mobileDrawer) {
        mobileDrawer.classList.remove("open", "translate-x-0");
        mobileDrawer.classList.add("-translate-x-full");
        const mobileOverlay = document.querySelector(".bluebird-drawer-overlay");
        if (mobileOverlay) {
          mobileOverlay.classList.add("hidden");
          mobileOverlay.classList.remove("open");
        }
        document.body.style.overflow = "";
      }
    }
  });
})();

/**
 * Initializes all declarative `[data-bb-datatable]` containers inside a target root.
 * @param {HTMLElement|Document} [container=document]
 */
function initAllDataTables(container = document) {
  const tables = container.querySelectorAll("[data-bb-datatable]");
  tables.forEach((el) => {
    if (el.__bb_dt_initialized__) return;
    el.__bb_dt_initialized__ = true;
    let config = el.__bb_dt_config__ || {};
    const rawConfig = el.getAttribute("data-bb-datatable-config");
    if (rawConfig && Object.keys(config).length === 0) {
      try {
        config = JSON.parse(rawConfig);
      } catch {}
    }
    el.__bb_datatable__ = new ResponsiveDataTable(el, config);
  });
}

(function () {
  function init() {
    cleanupOrphanedBackdrops();
    initMobileDrawer();
    document.querySelectorAll(".carousel").forEach((c) => initSingleCarousel(c));
    initAllDataTables(document);
    document.querySelectorAll("textarea[data-auto-resize]").forEach(resizeTextarea);
    if (window.Bluebird && typeof window.Bluebird.initAllFetch === "function") {
      window.Bluebird.initAllFetch(document);
    }
    try {
      const savedTheme = localStorage.getItem("bluebird-theme");
      if (savedTheme) {
        document.documentElement.setAttribute("data-theme", savedTheme);
        document.documentElement.classList.toggle("dark", savedTheme === "dark");
        const themeMeta = document.querySelector('meta[name="theme-color"]');
        if (themeMeta) {
          themeMeta.setAttribute("content", themeColorFor(savedTheme));
        }
      }
    } catch (e) {}
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", () => setTimeout(init, 30));
  } else {
    setTimeout(init, 30);
  }

  if (!window.__BLUEBIRD_INIT_BOUND__) {
    window.__BLUEBIRD_INIT_BOUND__ = true;
    window.addEventListener("bluebird:page-load", () => setTimeout(init, 20));
    window.addEventListener("bluebird:partial-load", () => setTimeout(init, 20));
  }
})();

/**
 * Standard fetch wrapper supporting automatic CSRF injection and JSON parsing.
 * @param {string} url
 * @param {string} method
 * @param {Object|boolean} body
 * @param {FormData|boolean} bodyForm
 * @param {Object} headers
 * @returns {Promise<any>}
 */
async function Http(
  url = "/",
  method = "GET",
  body = false,
  bodyForm = false,
  headers = {}
) {
  const csrfToken =
    (window.Bluebird && typeof window.Bluebird.getCsrfToken === "function"
      ? window.Bluebird.getCsrfToken()
      : "") || null;
  const mergedHeaders = { ...headers };
  if (csrfToken) {
    mergedHeaders["X-CSRF-Token"] = csrfToken;
  }
  const upperMethod = String(method || "GET").toUpperCase();
  const options = { method: upperMethod, headers: mergedHeaders, credentials: "include" };
  if (body) {
    const payload = csrfToken ? { ...body, _csrf: csrfToken } : body;
    options["body"] = JSON.stringify(payload);
    if (!mergedHeaders["Content-Type"]) {
      mergedHeaders["Content-Type"] = "application/json";
    }
  }
  if (bodyForm) {
    if (csrfToken && bodyForm instanceof FormData) {
      if (!bodyForm.has("_csrf")) bodyForm.append("_csrf", csrfToken);
    }
    options["body"] = bodyForm;
  }
  if (upperMethod !== "GET" && window.Bluebird && typeof window.Bluebird.clearPrefetch === "function") {
    window.Bluebird.clearPrefetch();
  }
  const response = await fetch(url, options);
  if (!response.ok) {
    let errorData;
    try {
      errorData = await response.json();
    } catch {
      errorData = { message: `HTTP Error ${response.status}: ${response.statusText}` };
    }
    throw new Error(errorData.message || errorData.msg || errorData.mensaje || "Fetch request failed");
  }
  return await response.json();
}

/**
 * Retrieves a query parameter from window.location.search.
 * @param {string} name
 * @returns {string|null}
 */
function getUrlParameter(name) {
  return new URLSearchParams(window.location.search).get(name);
}

/**
 * Checks whether the document matches the specified language.
 * @param {string} l
 * @returns {boolean}
 */
function lang(l = "es") {
  const docLang = document.documentElement.lang || "es";
  return docLang === l || docLang.startsWith(l);
}

/**
 * High-performance responsive data table with search, pagination, and mobile card view.
 */
class ResponsiveDataTable {
  constructor(containerId, options = {}) {
    this.container =
      typeof containerId === "string" ? document.getElementById(containerId) : containerId;
    if (!this.container) return;
    this.defaults = {
      data: [],
      columns: [],
      rowsPerPage: 10,
      search: true,
      pagination: true,
      headerTitles: {},
      summaryFields: ["id"],
      edit: false,
      delete: false,
      breakpoint: 768,
    };
    this.options = { ...this.defaults, ...options };
    if (options.pageSize !== undefined) this.options.rowsPerPage = options.pageSize;
    if (options.searchable !== undefined) this.options.search = options.searchable;
    if (options.onEdit !== undefined) this.options.edit = options.onEdit;
    if (options.onDelete !== undefined) this.options.delete = options.onDelete;
    this.currentPage = 1;
    this.filteredData = [...this.options.data];
    this.isMobile = window.innerWidth < this.options.breakpoint;
    this.init();
    if (this.container._bb_resize_handler) {
      window.removeEventListener("resize", this.container._bb_resize_handler);
    }
    this._onResize = () => this.handleResize();
    this.container._bb_resize_handler = this._onResize;
    window.addEventListener("resize", this._onResize);
  }

  init() {
    this.renderContainer();
    this.updateTable();
    if (this.options.search) this.setupSearch();
  }

  handleResize() {
    const wasMobile = this.isMobile;
    this.isMobile = window.innerWidth < this.options.breakpoint;
    if (wasMobile !== this.isMobile) this.updateTable();
  }

  renderContainer() {
    this.container.innerHTML = `
      <section class="w-full">
        ${
          this.options.search
            ? `<div class="mb-4 flex items-center justify-between"><input type="search" class="input datatable-search-input sm:w-72" placeholder="${lang() ? "Buscar..." : "Search..."}" aria-label="Search"/></div>`
            : ""
        }
        <div class="table-wrap">
          <table class="table datatable-table hidden"></table>
          <div class="datatable-mobile p-3 space-y-3"></div>
        </div>
        ${this.options.pagination ? `<nav class="datatable-pagination pagination" aria-label="Pagination"></nav>` : ""}
      </section>`;
  }

  renderTable() {
    const table = this.container.querySelector(".datatable-table");
    const mobileView = this.container.querySelector(".datatable-mobile");
    if (!table || !mobileView) return;
    if (this.isMobile) {
      table.classList.add("hidden");
      mobileView.classList.remove("hidden");
      this.renderMobileView();
    } else {
      table.classList.remove("hidden");
      mobileView.classList.add("hidden");
      this.renderDesktopTable();
    }
  }

  renderDesktopTable() {
    const table = this.container.querySelector(".datatable-table");
    table.innerHTML = `
      <thead>
        <tr class="datatable-header"></tr>
      </thead>
      <tbody class="datatable-body"></tbody>`;
    const headerRow = table.querySelector("thead tr");
    this.options.columns.forEach((column) => {
      const th = document.createElement("th");
      th.scope = "col";
      th.textContent =
        this.options.headerTitles[column.key] || column.title || column.label || column.key;
      headerRow.appendChild(th);
    });
    if (this.options.edit || this.options.delete) {
      const th = document.createElement("th");
      th.scope = "col";
      th.className = "text-right";
      th.textContent = lang() ? "Acciones" : "Actions";
      headerRow.appendChild(th);
    }
    const startIndex = (this.currentPage - 1) * this.options.rowsPerPage;
    const endIndex = startIndex + this.options.rowsPerPage;
    const paginatedData = this.filteredData.slice(startIndex, endIndex);
    const tbody = table.querySelector("tbody");
    if (paginatedData.length === 0) {
      const colspan = this.options.columns.length + (this.options.edit || this.options.delete ? 1 : 0);
      tbody.innerHTML = `<tr><td colspan="${colspan}" class="px-4 py-8 text-center opacity-60">${escapeClientHtml(this.options.emptyText || (lang() ? "Sin resultados" : "No results"))}</td></tr>`;
    }
    paginatedData.forEach((item) => {
      const row = document.createElement("tr");
      this.options.columns.forEach((column) => {
        const td = document.createElement("td");
        const isNumeric = column.numeric || typeof item[column.key] === "number";
        if (isNumeric) td.className = "font-mono tabular-nums";
        const value = item[column.key];
        if (typeof column.render === "function") {
          const rendered = column.render(value, item);
          if (column.raw || column.html) {
            td.innerHTML = String(rendered ?? "");
          } else {
            td.textContent = rendered !== undefined && rendered !== null ? String(rendered) : "-";
          }
        } else if ((column.raw || column.html) && typeof value === "string") {
          td.innerHTML = value;
        } else {
          td.textContent = value !== undefined && value !== null ? String(value) : "-";
        }
        row.appendChild(td);
      });
      if (this.options.edit || this.options.delete) {
        const td = document.createElement("td");
        const actionsDiv = document.createElement("div");
        actionsDiv.className = "flex items-center justify-end gap-2";
        if (this.options.edit) {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "btn btn-sm btn-outline";
          btn.textContent = lang() ? "Editar" : "Edit";
          btn.onclick = (e) => this.handleAction("edit", e, item);
          actionsDiv.appendChild(btn);
        }
        if (this.options.delete) {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "btn btn-sm btn-soft-danger";
          btn.textContent = lang() ? "Eliminar" : "Delete";
          btn.onclick = (e) => this.handleAction("delete", e, item);
          actionsDiv.appendChild(btn);
        }
        td.appendChild(actionsDiv);
        row.appendChild(td);
      }
      tbody.appendChild(row);
    });
  }

  renderMobileView() {
    const mobileView = this.container.querySelector(".datatable-mobile");
    mobileView.innerHTML = "";
    if (this.filteredData.length === 0) {
      mobileView.innerHTML = `<p class="py-8 text-center text-sm opacity-60">${escapeClientHtml(this.options.emptyText || (lang() ? "Sin resultados" : "No results"))}</p>`;
    }
    const startIndex = (this.currentPage - 1) * this.options.rowsPerPage;
    const endIndex = startIndex + this.options.rowsPerPage;
    const paginatedData = this.filteredData.slice(startIndex, endIndex);
    paginatedData.forEach((item) => {
      const card = document.createElement("article");
      card.className = "card p-4 mb-3";
      const summary = document.createElement("h3");
      summary.className =
        "flex items-center justify-between font-medium mb-3 pb-2 border-b border-current/15";
      this.options.summaryFields.forEach((fieldKey) => {
        const value = item[fieldKey];
        summary.innerHTML += `<span>${escapeClientHtml(value !== undefined && value !== null ? value : "-")}</span>`;
      });
      card.appendChild(summary);
      const details = document.createElement("dl");
      details.className = "grid grid-cols-1 gap-2 mb-3 text-sm";
      this.options.columns.forEach((column) => {
        if (this.options.summaryFields.includes(column.key)) return;
        const dt = document.createElement("dt");
        dt.className = "text-xs font-medium opacity-70";
        dt.textContent =
          this.options.headerTitles[column.key] || column.title || column.label || column.key;
        const dd = document.createElement("dd");
        const cellValue = item[column.key];
        const isNumeric = column.numeric || typeof cellValue === "number";
        dd.className = `mb-1 ${isNumeric ? "font-mono tabular-nums" : ""}`;
        if (typeof column.render === "function") {
          const rendered = column.render(cellValue, item);
          if (column.raw || column.html) {
            dd.innerHTML = String(rendered ?? "");
          } else {
            dd.textContent = rendered !== undefined && rendered !== null ? String(rendered) : "-";
          }
        } else if ((column.raw || column.html) && typeof cellValue === "string") {
          dd.innerHTML = cellValue;
        } else {
          dd.textContent = cellValue !== undefined && cellValue !== null ? String(cellValue) : "-";
        }
        details.appendChild(dt);
        details.appendChild(dd);
      });
      card.appendChild(details);
      if (this.options.edit || this.options.delete) {
        const actions = document.createElement("div");
        actions.className = "flex items-center gap-2 justify-end pt-3 border-t border-current/15";
        if (this.options.edit) {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "btn btn-sm btn-outline";
          btn.textContent = lang() ? "Editar" : "Edit";
          btn.onclick = (e) => this.handleAction("edit", e, item);
          actions.appendChild(btn);
        }
        if (this.options.delete) {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "btn btn-sm btn-soft-danger";
          btn.textContent = lang() ? "Eliminar" : "Delete";
          btn.onclick = (e) => this.handleAction("delete", e, item);
          actions.appendChild(btn);
        }
        card.appendChild(actions);
      }
      mobileView.appendChild(card);
    });
  }

  renderPagination() {
    const pagination = this.container.querySelector(".datatable-pagination");
    if (!pagination || !this.options.pagination) return;
    pagination.innerHTML = "";
    const pageCount = Math.ceil(this.filteredData.length / this.options.rowsPerPage);
    if (pageCount <= 1) return;
    const baseClass = "page-link";
    const activeClass = "page-link is-active";
    const prevButton = document.createElement("button");
    prevButton.textContent = "«";
    prevButton.className = baseClass;
    prevButton.disabled = this.currentPage === 1;
    prevButton.onclick = () => this.changePage(this.currentPage - 1);
    pagination.appendChild(prevButton);
    const maxVisible = 5;
    let start = Math.max(1, this.currentPage - Math.floor(maxVisible / 2));
    let end = start + maxVisible - 1;
    if (end > pageCount) {
      end = pageCount;
      start = Math.max(1, end - maxVisible + 1);
    }
    if (start > 1) {
      const firstButton = document.createElement("button");
      firstButton.className = baseClass;
      firstButton.textContent = "1";
      firstButton.onclick = () => this.changePage(1);
      pagination.appendChild(firstButton);
      if (start > 2) pagination.appendChild(this.createEllipsis());
    }
    for (let i = start; i <= end; i++) {
      const button = document.createElement("button");
      button.className = i === this.currentPage ? activeClass : baseClass;
      button.textContent = i;
      button.onclick = () => this.changePage(i);
      pagination.appendChild(button);
    }
    if (end < pageCount) {
      if (end < pageCount - 1) pagination.appendChild(this.createEllipsis());
      const lastButton = document.createElement("button");
      lastButton.className = baseClass;
      lastButton.textContent = pageCount;
      lastButton.onclick = () => this.changePage(pageCount);
      pagination.appendChild(lastButton);
    }
    const nextButton = document.createElement("button");
    nextButton.className = baseClass;
    nextButton.textContent = "»";
    nextButton.disabled = this.currentPage === pageCount;
    nextButton.onclick = () => this.changePage(this.currentPage + 1);
    pagination.appendChild(nextButton);
  }

  createEllipsis() {
    const span = document.createElement("span");
    span.className = "px-2 text-xs text-zinc-500 dark:text-zinc-400";
    span.textContent = "...";
    return span;
  }

  changePage(page) {
    this.currentPage = page;
    this.updateTable();
  }

  /**
   * Row action. `edit` / `delete` accept:
   * - a function or global function name: (event, id) => {}
   * - { href: "/clientes/{id}" }                       → SPA navigation
   * - { action: "eliminar", confirm: "¿Seguro?", partial: true, url } → Bluebird server action with {id}
   */
  async handleAction(type, event, item) {
    const opt = this.options[type];
    if (!opt) return;
    const id = item.id !== undefined ? item.id : item;
    if (typeof opt === "object") {
      if (opt.confirm) {
        const ok = await showConfirmModal(String(opt.confirm).replace("{id}", id), {
          variant: type === "delete" ? "danger" : "primary",
        });
        if (!ok) return;
      }
      if (opt.href) {
        const href = String(opt.href).replace(/\{(\w+)\}/g, (_, k) => encodeURIComponent(item[k] ?? ""));
        if (window.Bluebird?.navigate) window.Bluebird.navigate(href);
        else window.location.href = href;
        return;
      }
      if (opt.action && window.Bluebird?.action) {
        try {
          const res = await window.Bluebird.action(opt.action, { id, ...(opt.payload || {}) }, {
            url: opt.url || undefined,
            partial: opt.partial === true ? true : opt.partial || false,
          });
          if (res && res.message && typeof bluebird === "function") {
            bluebird("toast", { title: "", description: res.message, type: "success" });
          }
          if (opt.remove !== false && !opt.partial && type === "delete") {
            this.options.data = this.options.data.filter((row) => row !== item);
            this.filteredData = this.filteredData.filter((row) => row !== item);
            this.updateTable();
          }
        } catch (err) {
          if (typeof bluebird === "function") {
            bluebird("toast", { title: "Error", description: err.message || "Error", type: "error" });
          }
        }
      }
      return;
    }
    const callback = typeof opt === "function" ? opt : window[opt];
    if (typeof callback === "function") callback(event, id);
  }

  setupSearch() {
    const searchInput = this.container.querySelector(".datatable-search-input");
    if (!searchInput) return;
    searchInput.addEventListener("input", (e) => {
      const term = e.target.value.toLowerCase().trim();
      this.filteredData = this.options.data.filter((item) =>
        this.options.columns.some((column) =>
          String(item[column.key] || "")
            .toLowerCase()
            .includes(term)
        )
      );
      this.currentPage = 1;
      this.updateTable();
    });
  }

  updateTable() {
    this.renderTable();
    if (this.options.pagination) this.renderPagination();
  }

  updateData(newData) {
    this.options.data = newData;
    this.filteredData = [...newData];
    this.currentPage = 1;
    this.updateTable();
  }

  updateColumns(newColumns) {
    this.options.columns = newColumns;
    this.updateTable();
  }
}

if (typeof window !== "undefined") {
  window.ResponsiveDataTable = ResponsiveDataTable;
  window.Http = Http;
  window.getUrlParameter = getUrlParameter;
  window.snackbar = snackbar;
  window.toast = toast;
  window.bluebird = bluebird;
  window.dismissToast = dismissToast;
  window.initMobileDrawer = initMobileDrawer;
  window.initSingleCarousel = initSingleCarousel;
  window.lang = lang;
  window.Bluebird.showFieldErrors = showFieldErrors;
  window.Bluebird.clearFieldErrors = clearFieldErrors;
}

/**
 * Browser UI color (<meta name="theme-color">): the material App Bar color, or the shadcn background.
 */
function themeColorFor(mode) {
  if (typeof document === "undefined" || !document.body) return mode === "dark" ? "#09090b" : "#ffffff";
  if (document.body.getAttribute("data-ui-theme") === "material") {
    const appbar = getComputedStyle(document.body).getPropertyValue("--mdl-appbar-bg").trim();
    if (appbar) return appbar;
    return mode === "dark" ? "#303f9f" : "#3f51b5";
  }
  return mode === "dark" ? "#09090b" : "#ffffff";
}

// Material ripple (only with body[data-ui-theme="material"]): buttons, nav links, tabs, pagination.
if (typeof document !== "undefined" && !window.__BLUEBIRD_RIPPLE_BOUND__) {
  window.__BLUEBIRD_RIPPLE_BOUND__ = true;
  const RIPPLE_TARGETS =
    ".btn:not(.no-ripple), .app-nav-link, .app-nav-btn, .tab-trigger, .page-link, [data-mdl-ripple], #bb-confirm-dialog button";
  document.addEventListener("pointerdown", (event) => {
    if (event.button !== 0) return;
    if (document.body?.getAttribute("data-ui-theme") !== "material") return;
    if (window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches) return;

    const target = event.target.closest && event.target.closest(RIPPLE_TARGETS);
    if (!target || target.disabled || target.classList.contains("disabled")) return;

    const rect = target.getBoundingClientRect();
    const size = Math.max(rect.width, rect.height);
    if (!size) return;
    if (getComputedStyle(target).position === "static") target.style.position = "relative";
    target.style.overflow = "hidden";

    const wave = document.createElement("span");
    wave.className = "mdl-ripple-wave";
    wave.setAttribute("aria-hidden", "true");
    wave.style.width = `${size}px`;
    wave.style.height = `${size}px`;
    wave.style.left = `${event.clientX - rect.left - size / 2}px`;
    wave.style.top = `${event.clientY - rect.top - size / 2}px`;

    target.appendChild(wave);
    wave.addEventListener("animationend", () => wave.remove(), { once: true });
    setTimeout(() => wave.remove(), 1000);
  });
}
