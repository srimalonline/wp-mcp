#!/usr/bin/env node
/**
 * wp-mcp — MCP server for operating WordPress sites through the
 * WP MCP Connector plugin (bridge/wp-mcp-connector).
 *
 * Connection model: on the site, wp-admin → Settings → WP MCP generates a
 * token that expires. wp_connect saves it here; wp_disconnect revokes it on
 * the site and forgets it locally. sites.json holds the connected sites.
 */

import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { z } from "zod";
import fs from "node:fs";
import path from "node:path";
import crypto from "node:crypto";
import { fileURLToPath } from "node:url";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const SITES_FILE = process.env.WP_MCP_SITES || path.join(HERE, "sites.json");
const CONNECTOR = path.join(HERE, "bridge", "wp-mcp-connector");
const VERSION = "1.1.0";
const CHUNK = 1.5 * 1024 * 1024;

// Some shared-host WAFs (ModSecurity and friends) reject non-browser user
// agents with an opaque 403 that looks exactly like an auth failure.
const UA = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) wp-mcp/1.1";

/* ------------------------------------------------------------ site config */

function loadSites() {
  try {
    return JSON.parse(fs.readFileSync(SITES_FILE, "utf8"));
  } catch {
    return {};
  }
}

function saveSites(sites) {
  const tmp = `${SITES_FILE}.${process.pid}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(sites, null, 2), { mode: 0o600 });
  fs.renameSync(tmp, SITES_FILE);
}

function getSite(name) {
  const sites = loadSites();
  const site = sites[name];
  if (!site) {
    const known = Object.keys(sites);
    throw new Error(
      `No connected site named "${name}". ` +
      (known.length ? `Connected sites: ${known.join(", ")}.` : "No sites connected — use wp_connect first.")
    );
  }
  return site;
}

/* ------------------------------------------------------------ HTTP helper */

async function api(siteName, method, restPath, { params, body, rawBody, headers = {} } = {}) {
  const site = typeof siteName === "object" ? siteName : getSite(siteName);
  const url = new URL(site.url.replace(/\/+$/, "") + "/wp-json" + restPath);
  if (params) {
    for (const [k, v] of Object.entries(params)) {
      if (v !== undefined && v !== null && v !== "") url.searchParams.set(k, String(v));
    }
  }
  const opts = {
    method,
    headers: {
      "X-WPMCP-Token": site.token,
      "Authorization": `Bearer ${site.token}`,
      "User-Agent": UA,
      ...headers,
    },
  };
  if (rawBody !== undefined) {
    opts.body = rawBody;
  } else if (body !== undefined) {
    opts.headers["Content-Type"] = "application/json";
    opts.body = JSON.stringify(body);
  }

  // Redirects are followed by hand: fetch would pass the token header on to
  // another host, and would turn a POST into a GET.
  opts.redirect = "manual";
  let res = await fetch(url, opts);
  for (let hop = 0; hop < 3 && res.status >= 300 && res.status < 400 && res.headers.get("location"); hop++) {
    const next = new URL(res.headers.get("location"), res.url || url);
    const bare = (u) => u.hostname.replace(/^www\./, "");
    if (bare(next) !== bare(url) || (next.protocol !== "https:" && next.protocol !== url.protocol)) {
      throw new Error(`The site redirects to ${next.origin}. The token was not sent there; reconnect using that address if it is right.`);
    }
    res = await fetch(next, opts);
  }
  const text = await res.text();
  let data;
  try { data = JSON.parse(text); } catch { data = text; }

  if (!res.ok) {
    const msg = data && typeof data === "object" && data.message
      ? `${data.code || res.status}: ${data.message}`
      : `HTTP ${res.status}: ${typeof data === "string" ? data.replace(/<[^>]+>/g, " ").trim().slice(0, 300) : res.statusText}`;
    const old = data?.code === "rest_no_route" && restPath.startsWith("/wp-mcp/v1/");
    const err = new Error(old ? "This site runs an older WP MCP Connector. Run wp_connector_update on it first." : msg);
    err.status = res.status;
    err.code = data?.code;
    throw err;
  }
  return data;
}

const bridge = (site, method, p, o) => api(site, method, "/wp-mcp/v1" + p, o);

/** Undo endpoint that works when WordPress itself cannot start. */
async function rescue(siteName, fields) {
  const s = getSite(siteName);
  const res = await fetch(`${s.url}/wp-content/plugins/wp-mcp-connector/rescue.php`, {
    method: "POST",
    redirect: "error",
    headers: { "Content-Type": "application/x-www-form-urlencoded", "User-Agent": UA },
    body: new URLSearchParams({ token: s.rescueToken || s.token, ...fields }),
  });
  const data = await res.json().catch(() => null);
  if (!res.ok || !data) throw new Error(`Rescue failed: ${data?.error || res.status}`);
  return { ...data, via: "rescue endpoint (WordPress was unreachable)" };
}

/** True when the front page and WordPress itself both answer without a server error. */
async function alive(siteName) {
  const s = getSite(siteName);
  const hit = async (u, headers = {}) => {
    try {
      const r = await fetch(u, { headers: { "User-Agent": UA, ...headers }, redirect: headers["X-WPMCP-Token"] ? "manual" : "follow", signal: AbortSignal.timeout(45000) });
      const body = await r.text();
      return r.status < 500 && !/There has been a critical error on this website/i.test(body);
    } catch { return false; }
  };
  const bust = `wpmcp=${Date.now()}`;
  const [front, rest] = await Promise.all([
    hit(`${s.url}/?${bust}`),
    hit(`${s.url}/wp-json/wp-mcp/v1/info?${bust}`, { "X-WPMCP-Token": s.token }),
  ]);
  return front && rest;
}

const isPhp = (p) => /\.php$/i.test(p);

/**
 * Run a change to PHP files and take it back if the site stops working.
 * change() returns the list of { path, saved_version } it wrote.
 */
async function guarded(site, change) {
  const before = await alive(site);
  const { written, result } = await change();
  if (!before) return { ...result, site_check: "the site was already failing before this change, so nothing was undone automatically" };
  if (await alive(site)) return { ...result, site_check: "ok" };
  const failed = [];
  for (const w of [...written].reverse()) {
    if (!w.saved_version) { failed.push(w.path); continue; }
    try { await rescue(site, { path: w.path, version: w.saved_version }); } catch (e) { failed.push(`${w.path}: ${e.message}`); }
  }
  const back = await alive(site);
  throw new Error(
    `The site stopped working after this change, so it was undone. ${back ? "The site is working again." : "THE SITE IS STILL DOWN."}` +
    (failed.length ? ` Could not undo: ${failed.join("; ")}` : "")
  );
}

/** Run fn over items, n at a time, keeping order. */
async function pool(items, n, fn) {
  const out = new Array(items.length);
  let i = 0;
  await Promise.all(Array.from({ length: Math.min(n, items.length) }, async () => {
    while (i < items.length) { const k = i++; out[k] = await fn(items[k], k); }
  }));
  return out;
}

async function sendFile(site, local, remote, no_backup) {
  const buf = fs.readFileSync(local);
  const upload_id = crypto.randomBytes(16).toString("hex");
  const md5 = crypto.createHash("md5").update(buf).digest("hex");
  let offset = 0;
  for (;;) {
    const part = buf.subarray(offset, offset + CHUNK);
    const done = offset + part.length >= buf.length;
    const r = await bridge(site, "POST", "/fs/upload", {
      body: { path: remote, upload_id, offset, content_b64: part.toString("base64"), ...(done ? { done: true, md5, no_backup } : {}) },
    });
    if (done) return r;
    offset += part.length;
  }
}

/* -------------------------------------------------------------- site check */

const snapshots = new Map(); // site → last wp_check, for before/after comparison

async function defaultPaths(site) {
  const s = getSite(site);
  const paths = new Set(["/", "/wp-login.php", "/wp-sitemap.xml"]);
  const add = (link) => { try { const u = new URL(link); if (u.hostname === new URL(s.url).hostname) paths.add(u.pathname + u.search); } catch {} };
  const grab = async (p, params, pick) => { try { for (const x of await api(site, "GET", p, { params })) add(pick(x)); } catch {} };
  await Promise.all([
    grab("/wp/v2/pages", { per_page: 8, status: "publish" }, (x) => x.link),
    grab("/wp/v2/posts", { per_page: 1, status: "publish" }, (x) => x.link),
    grab("/wc/store/v1/products", { per_page: 1 }, (x) => x.permalink),
  ]);
  return [...paths];
}

async function checkCart(site, product, address) {
  const s = getSite(site);
  let cartToken, nonce;
  const call = async (method, p, body) => {
    const res = await fetch(`${s.url}/wp-json/wc/store/v1${p}`, {
      method,
      headers: { "User-Agent": UA, "Content-Type": "application/json", ...(cartToken ? { "Cart-Token": cartToken } : {}), ...(nonce ? { Nonce: nonce } : {}) },
      body: body ? JSON.stringify(body) : undefined,
      signal: AbortSignal.timeout(45000),
    });
    cartToken = res.headers.get("Cart-Token") || cartToken;
    nonce = res.headers.get("Nonce") || nonce;
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.message || `HTTP ${res.status}`);
    return data;
  };
  await call("GET", "/cart");
  let cart = await call("POST", "/cart/add-item", { id: product, quantity: 1 });
  if (address) cart = await call("POST", "/cart/update-customer", { shipping_address: address, billing_address: address });
  return {
    product,
    total: cart.totals?.total_price,
    currency: cart.totals?.currency_code,
    payment_methods: cart.payment_methods,
    shipping: (cart.shipping_rates || []).flatMap((p) => p.shipping_rates.map((r) => `${r.name}: ${r.price}`)),
    errors: (cart.errors || []).map((e) => e.message),
  };
}

async function checkSite(site, { paths, cart_product, cart_address } = {}) {
  const s = getSite(site);
  const list = paths?.length ? paths : await defaultPaths(site);
  const pages = await pool(list, 4, async (p) => {
    const t = Date.now();
    try {
      const r = await fetch(s.url + (p.startsWith("/") ? p : "/" + p), { headers: { "User-Agent": UA }, signal: AbortSignal.timeout(45000) });
      const body = await r.text();
      const bad = body.match(/There has been a critical error on this website|<b>(?:Fatal error|Parse error|Warning|Notice|Deprecated)<\/b>:[^\n]{0,160}/i);
      return { path: p, status: r.status, ms: Date.now() - t, bytes: body.length, ...(bad ? { php_error: bad[0].replace(/<[^>]+>/g, "") } : {}) };
    } catch (e) { return { path: p, status: 0, ms: Date.now() - t, bytes: 0, error: e.message }; }
  });
  const out = { at: new Date().toISOString(), pages };
  if (cart_product) {
    try { out.cart = await checkCart(site, cart_product, cart_address); } catch (e) { out.cart = { product: cart_product, failed: e.message }; }
  }
  return out;
}

function compare(a, b) {
  const diffs = [];
  const was = new Map(a.pages.map((p) => [p.path, p]));
  for (const p of b.pages) {
    const o = was.get(p.path);
    if (!o) continue;
    if (o.status !== p.status) diffs.push(`${p.path}: status ${o.status} → ${p.status}`);
    if (p.php_error && !o.php_error) diffs.push(`${p.path}: new PHP error: ${p.php_error}`);
    if (o.status === p.status && o.bytes > 2000 && Math.abs(p.bytes - o.bytes) / o.bytes > 0.1) diffs.push(`${p.path}: page size ${o.bytes} → ${p.bytes} bytes (look at it)`);
  }
  if (a.cart && b.cart && JSON.stringify(a.cart) !== JSON.stringify(b.cart)) diffs.push(`cart changed: ${JSON.stringify(a.cart)} → ${JSON.stringify(b.cart)}`);
  return diffs;
}

async function backupDb(site, all_tables) {
  let r = await bridge(site, "POST", "/backups/db", { body: { all_tables } });
  while (!r.done) r = await bridge(site, "POST", "/backups/db", { body: { id: r.id } });
  return r;
}

/* ------------------------------------------------------------ formatting */

const ok = (data) => ({
  content: [{ type: "text", text: typeof data === "string" ? data : JSON.stringify(data, null, 2) }],
});
const fail = (e) => ({ content: [{ type: "text", text: `Error: ${e.message || e}` }], isError: true });
const run = (fn) => async (args) => {
  try { return ok(await fn(args)); } catch (e) { return fail(e); }
};

const restBase = (type) => {
  const map = { post: "posts", page: "pages", media: "media" };
  return map[type] || type;
};

/**
 * WordPress runs classic (non-block) content through wpautop, which injects
 * <p> tags at line breaks and can shred structured markup — an <a> spanning
 * lines, a heading inside an anchor. Wrapping the HTML in a raw-HTML block
 * makes WordPress render it verbatim. Content that already contains block
 * markup is left untouched.
 */
const blockSafe = (html) =>
  html && !html.includes("<!-- wp:") ? `<!-- wp:html -->\n${html}\n<!-- /wp:html -->` : html;

const briefContent = (item) => ({
  id: item.id,
  type: item.type,
  status: item.status,
  title: item.title?.rendered ?? item.title?.raw ?? item.title,
  slug: item.slug,
  modified: item.modified,
  link: item.link,
});

const MIME = {
  jpg: "image/jpeg", jpeg: "image/jpeg", png: "image/png", gif: "image/gif",
  webp: "image/webp", svg: "image/svg+xml", ico: "image/x-icon",
  pdf: "application/pdf", zip: "application/zip",
  mp4: "video/mp4", mov: "video/quicktime", mp3: "audio/mpeg", wav: "audio/wav",
  woff: "font/woff", woff2: "font/woff2", ttf: "font/ttf",
};

/* ------------------------------------------------------------------ tools */

const server = new McpServer({ name: "wp-mcp", version: VERSION });

server.tool(
  "wp_connect",
  "Connect to a WordPress site using a token generated in its wp-admin → Settings → WP MCP page (WP MCP Connector plugin must be installed there). Saves the connection under a short name used by every other tool.",
  {
    name: z.string().describe("Short name for this site, e.g. 'flh' or 'clientx'"),
    url: z.string().describe("Site URL, e.g. https://example.com"),
    token: z.string().describe("Connection token from the WP MCP settings page (starts with wpmcp_)"),
  },
  run(async ({ name, url, token }) => {
    const u = new URL(url);
    if (u.protocol !== "https:" && !["localhost", "127.0.0.1"].includes(u.hostname)) throw new Error("Use the https address: the token would travel unprotected over http.");
    const site = { url: url.replace(/\/+$/, ""), token };
    const info = await api(site, "GET", "/wp-mcp/v1/info");
    const sites = loadSites();
    sites[name] = {
      ...site,
      rescueToken: info.rescue_token || null,
      siteName: info.site_name,
      connectedAt: new Date().toISOString(),
    };
    saveSites(sites);
    delete info.rescue_token;
    const outdated = info.plugin !== `wp-mcp-connector ${VERSION}`;
    return { connected: name, ...info, ...(outdated ? { action_needed: "The connector on this site is an older version. Run wp_connector_update: before 1.1, backup files on the site can be read by anyone who guesses their address." } : {}) };
  })
);

server.tool(
  "wp_disconnect",
  "Disconnect from a site: revokes the token on the WordPress side (unless revoke=false) and removes it locally. Reconnect later with a freshly generated token.",
  {
    site: z.string().describe("Site name used at wp_connect"),
    revoke: z.boolean().optional().describe("Also revoke the token on the site (default true)"),
  },
  run(async ({ site, revoke = true }) => {
    let remote = "not revoked (revoke=false)";
    if (revoke) {
      try {
        const d = await bridge(site, "POST", "/disconnect");
        remote = "token revoked on site";
        if (d.backups_left_on_site) remote += `; ${d.backups_left_on_site} backup(s) remain there (Settings → WP MCP lists them)`;
      } catch (e) {
        remote = `revoke failed (${e.message}) — token removed locally anyway; it will die at its expiry`;
      }
    }
    const sites = loadSites();
    delete sites[site];
    saveSites(sites);
    return { disconnected: site, remote };
  })
);

server.tool(
  "wp_sites",
  "List connected sites, optionally checking each connection is still alive.",
  { check: z.boolean().optional().describe("Ping each site's /info endpoint (default false)") },
  run(async ({ check = false }) => {
    const sites = loadSites();
    const out = [];
    for (const [name, site] of Object.entries(sites)) {
      const row = { name, url: site.url, siteName: site.siteName, connectedAt: site.connectedAt };
      if (check) {
        try {
          const info = await api(site, "GET", "/wp-mcp/v1/info");
          row.status = "connected";
          row.wp = info.wp_version;
          row.theme = info.active_theme?.stylesheet;
          if (info.rescue_token && info.rescue_token !== site.rescueToken) {
            sites[name].rescueToken = info.rescue_token;
            saveSites(sites);
          }
        } catch (e) {
          row.status = `unreachable: ${e.message}`;
        }
      }
      out.push(row);
    }
    return out.length ? out : "No sites connected. Generate a token on the site (Settings → WP MCP) and use wp_connect.";
  })
);

/* ---- content ---- */

server.tool(
  "wp_content_list",
  "List posts, pages or any custom post type. Returns compact rows (id, title, status, slug, modified).",
  {
    site: z.string(),
    type: z.string().optional().describe("posts (default), pages, or a custom type's REST base"),
    search: z.string().optional(),
    status: z.string().optional().describe("publish, draft, future, pending, private, any"),
    per_page: z.number().optional().describe("Default 20, max 100"),
    page: z.number().optional(),
  },
  run(async ({ site, type = "posts", search, status, per_page = 20, page }) => {
    const data = await api(site, "GET", `/wp/v2/${restBase(type)}`, {
      params: { search, status, per_page, page, context: "edit" },
    });
    return Array.isArray(data) ? data.map(briefContent) : data;
  })
);

server.tool(
  "wp_content_get",
  "Get one post/page with full raw content (context=edit), for reading or before editing.",
  {
    site: z.string(),
    type: z.string().optional().describe("posts (default), pages, or a custom type's REST base"),
    id: z.number(),
  },
  run(async ({ site, type = "posts", id }) => {
    const d = await api(site, "GET", `/wp/v2/${restBase(type)}/${id}`, { params: { context: "edit" } });
    return {
      ...briefContent(d),
      content: d.content?.raw ?? d.content?.rendered,
      excerpt: d.excerpt?.raw,
      template: d.template,
      parent: d.parent,
      categories: d.categories,
      tags: d.tags,
      featured_media: d.featured_media,
    };
  })
);

server.tool(
  "wp_content_create",
  "Create a post, page or custom-type item. content is HTML (Gutenberg block markup also works).",
  {
    site: z.string(),
    type: z.string().optional().describe("posts (default), pages, or a custom type's REST base"),
    title: z.string(),
    content: z.string().optional(),
    status: z.string().optional().describe("draft (default), publish, future, private"),
    slug: z.string().optional(),
    excerpt: z.string().optional(),
    extra: z.string().optional().describe("JSON object of extra REST fields: categories, tags, meta, parent, template, date…"),
    autop_safe: z.boolean().optional().describe("Wrap HTML content in a raw-HTML block so WordPress cannot reformat it (default true; ignored when content already has block markup)"),
  },
  run(async ({ site, type = "posts", title, content, status = "draft", slug, excerpt, extra, autop_safe = true }) => {
    if (autop_safe && content) content = blockSafe(content);
    const body = { title, content, status, slug, excerpt, ...(extra ? JSON.parse(extra) : {}) };
    for (const k of Object.keys(body)) if (body[k] === undefined) delete body[k];
    const d = await api(site, "POST", `/wp/v2/${restBase(type)}`, { body });
    return briefContent(d);
  })
);

server.tool(
  "wp_content_update",
  "Update fields on an existing post/page. Only the fields you pass are changed.",
  {
    site: z.string(),
    type: z.string().optional(),
    id: z.number(),
    title: z.string().optional(),
    content: z.string().optional(),
    status: z.string().optional(),
    slug: z.string().optional(),
    excerpt: z.string().optional(),
    extra: z.string().optional().describe("JSON object of extra REST fields"),
    autop_safe: z.boolean().optional().describe("Wrap HTML content in a raw-HTML block so WordPress cannot reformat it (default true; ignored when content already has block markup)"),
  },
  run(async ({ site, type = "posts", id, extra, autop_safe = true, ...fields }) => {
    if (autop_safe && fields.content) fields.content = blockSafe(fields.content);
    const body = { ...fields, ...(extra ? JSON.parse(extra) : {}) };
    for (const k of Object.keys(body)) if (body[k] === undefined) delete body[k];
    if (!Object.keys(body).length) throw new Error("Nothing to update — pass at least one field.");
    const d = await api(site, "POST", `/wp/v2/${restBase(type)}/${id}`, { body });
    return briefContent(d);
  })
);

server.tool(
  "wp_content_delete",
  "Delete a post/page. Goes to trash by default; force=true deletes permanently.",
  {
    site: z.string(),
    type: z.string().optional(),
    id: z.number(),
    force: z.boolean().optional(),
  },
  run(async ({ site, type = "posts", id, force = false }) => {
    const d = await api(site, "DELETE", `/wp/v2/${restBase(type)}/${id}`, { params: { force } });
    return { deleted: id, trashed: !force, title: d.title?.rendered ?? d.previous?.title?.rendered };
  })
);

server.tool(
  "wp_media_upload",
  "Upload local files to the media library. Pass one file, or a folder to upload every image, video, audio or PDF directly inside it.",
  {
    site: z.string(),
    file_path: z.string().describe("Absolute path of a local file or folder"),
    title: z.string().optional().describe("Single file only"),
    alt_text: z.string().optional().describe("Single file only"),
    alt_texts: z.record(z.string(), z.string()).optional().describe("Folder upload: alt text per file name"),
  },
  run(async ({ site, file_path, title, alt_text, alt_texts = {} }) => {
    const send = async (file, meta) => {
      const filename = path.basename(file);
      const ext = filename.split(".").pop().toLowerCase();
      const d = await api(site, "POST", "/wp/v2/media", {
        rawBody: fs.readFileSync(file),
        headers: {
          "Content-Type": MIME[ext] || "application/octet-stream",
          "Content-Disposition": `attachment; filename="${filename.replace(/[^\x20-\x7e]|["\\]/g, "-")}"`,
        },
      });
      if (meta.title || meta.alt_text) await api(site, "POST", `/wp/v2/media/${d.id}`, { body: meta });
      return { id: d.id, url: d.source_url, link: d.link };
    };
    if (!fs.statSync(file_path).isDirectory()) return send(file_path, { title, alt_text });
    const files = fs.readdirSync(file_path).filter((f) => !f.startsWith(".") && MIME[f.split(".").pop().toLowerCase()] && !/\.(zip|woff2?|ttf)$/i.test(f)).sort();
    if (!files.length) throw new Error("No media files in that folder.");
    const rows = await pool(files, 3, async (f) => {
      try { return { file: f, ...(await send(path.join(file_path, f), { alt_text: alt_texts[f] })) }; }
      catch (e) { return { file: f, error: e.message }; }
    });
    return { uploaded: rows.filter((x) => !x.error).length, failed: rows.filter((x) => x.error).length, files: rows };
  })
);

/* ---- plugins & themes ---- */

server.tool(
  "wp_plugins",
  "Manage plugins: list | install (wp.org slug or zip_url) | activate | deactivate | update | delete. For routine updates prefer wp_upgrade, which backs up and checks the site. 'plugin' is the identifier from list, e.g. 'akismet/akismet'.",
  {
    site: z.string(),
    action: z.enum(["list", "install", "activate", "deactivate", "update", "delete"]),
    plugin: z.string().optional().describe("Plugin identifier for activate/deactivate/delete, e.g. 'akismet/akismet'"),
    slug: z.string().optional().describe("wp.org slug for install/update, e.g. 'wordpress-seo'"),
    zip_url: z.string().optional().describe("Direct zip URL for install (non-wp.org plugins)"),
    activate: z.boolean().optional().describe("Activate right after install (default true)"),
  },
  run(async ({ site, action, plugin, slug, zip_url, activate = true }) => {
    switch (action) {
      case "list": {
        const d = await api(site, "GET", "/wp/v2/plugins");
        return d.map((p) => ({ plugin: p.plugin, name: p.name, status: p.status, version: p.version }));
      }
      case "install":
      case "update": {
        if (zip_url || action === "update") {
          if (!slug && !zip_url) throw new Error("Provide slug or zip_url.");
          return bridge(site, "POST", "/install", { body: { type: "plugin", slug, zip_url, activate: action === "install" ? activate : false } });
        }
        const d = await api(site, "POST", "/wp/v2/plugins", { body: { slug, status: activate ? "active" : "inactive" } });
        return { installed: d.plugin, name: d.name, status: d.status, version: d.version };
      }
      case "activate":
      case "deactivate": {
        if (!plugin) throw new Error("Provide plugin (e.g. 'akismet/akismet').");
        const d = await api(site, "PUT", `/wp/v2/plugins/${plugin}`, { body: { status: action === "activate" ? "active" : "inactive" } });
        return { plugin: d.plugin, status: d.status };
      }
      case "delete": {
        if (!plugin) throw new Error("Provide plugin (e.g. 'akismet/akismet').");
        try { await api(site, "PUT", `/wp/v2/plugins/${plugin}`, { body: { status: "inactive" } }); } catch {}
        await api(site, "DELETE", `/wp/v2/plugins/${plugin}`);
        return { deleted: plugin };
      }
    }
  })
);

server.tool(
  "wp_themes",
  "Manage themes: list | install (wp.org slug or zip_url) | activate | delete. 'stylesheet' is the theme's folder name.",
  {
    site: z.string(),
    action: z.enum(["list", "install", "activate", "delete"]),
    stylesheet: z.string().optional().describe("Theme folder name for activate/delete"),
    slug: z.string().optional().describe("wp.org slug for install"),
    zip_url: z.string().optional().describe("Direct zip URL for install"),
    activate: z.boolean().optional().describe("Activate right after install (default false)"),
  },
  run(async ({ site, action, stylesheet, slug, zip_url, activate = false }) => {
    switch (action) {
      case "list": {
        const d = await api(site, "GET", "/wp/v2/themes");
        return d.map((t) => ({
          stylesheet: t.stylesheet,
          name: t.name?.rendered ?? t.name,
          status: t.status,
          version: t.version,
        }));
      }
      case "install":
        if (!slug && !zip_url) throw new Error("Provide slug or zip_url.");
        return bridge(site, "POST", "/install", { body: { type: "theme", slug, zip_url, activate } });
      case "activate":
      case "delete":
        if (!stylesheet) throw new Error("Provide stylesheet (theme folder name).");
        return bridge(site, "POST", "/theme", { body: { action, stylesheet } });
    }
  })
);

/* ---- updates, backups, checks ---- */

server.tool(
  "wp_updates",
  "List every update waiting on the site: WordPress core, plugins and themes, with current and new versions.",
  { site: z.string() },
  run(({ site }) => bridge(site, "GET", "/updates"))
);

server.tool(
  "wp_upgrade",
  "Update WordPress core, plugins or themes safely. Backs up the database, copies each plugin or theme, updates one at a time, checks the site after each, and puts a plugin or theme back if the site stops working. Compares pages before and after.",
  {
    site: z.string(),
    items: z.array(z.string()).describe("What to update, in order. 'core' or 'core:7.2', a plugin file from wp_updates such as 'akismet/akismet.php', or 'theme:<folder>'"),
    skip_db_backup: z.boolean().optional().describe("Skip the database backup (default false)"),
    paths: z.array(z.string()).optional().describe("Pages to compare before and after; default is a sensible set"),
    cart_product: z.number().optional().describe("WooCommerce: product id to put in a test cart before and after (no order is placed)"),
    cart_address: z.record(z.string(), z.string()).optional().describe("WooCommerce: address for delivery rates, e.g. {country, state, city}"),
  },
  run(async ({ site, items, skip_db_backup = false, ...check }) => {
    if (!items.length) throw new Error("Nothing to update.");
    if (!(await alive(site))) throw new Error("The site is already failing, so nothing was updated.");
    const before = await checkSite(site, check);
    const out = { database_backup: skip_db_backup ? "skipped" : (await backupDb(site)).id, done: [] };
    for (const it of items) {
      const type = /^core(:|$)/.test(it) ? "core" : it.startsWith("theme:") ? "theme" : "plugin";
      const item = type === "plugin" ? it : it.split(":")[1] || "";
      let r;
      try {
        r = await bridge(site, "POST", "/upgrade", { body: { type, item } });
        if (type === "core") r.database = await bridge(site, "POST", "/upgrade-db");
      } catch (e) {
        out.stopped = `${it}: ${e.message}`;
        const id = /previous copy: ([\w.-]+\.zip)/.exec(e.message)?.[1];
        if (id && !(await alive(site))) out.rolled_back = await rescue(site, { backup: id }).catch((x) => ({ error: x.message }));
        break;
      }
      if (await alive(site)) { out.done.push(r); continue; }
      out.stopped = `${it}: the site stopped working after this update`;
      if (r.rollback) out.rolled_back = await rescue(site, { backup: r.rollback }).catch((x) => ({ error: x.message }));
      break;
    }
    out.not_attempted = items.slice(out.done.length + (out.stopped ? 1 : 0));
    out.site_working = await alive(site);
    const after = await checkSite(site, { ...check, paths: before.pages.map((p) => p.path) });
    out.differences = compare(before, after);
    out.pages_checked = after.pages.length;
    return out;
  })
);

server.tool(
  "wp_rollback",
  "Put a plugin or theme back from a saved copy (ids from wp_upgrade or wp_backup list). Files only: database changes made by the newer version stay.",
  { site: z.string(), id: z.string() },
  run(async ({ site, id }) => {
    try { return await bridge(site, "POST", "/rollback", { body: { id } }); }
    catch (e) { if (e.status && e.status < 500) throw e; return rescue(site, { backup: id }); }
  })
);

server.tool(
  "wp_backup",
  "Backups held privately on the site: create (database, plugin or theme), list, download to this computer, or delete. Database backups contain customer data.",
  {
    site: z.string(),
    action: z.enum(["database", "plugin", "theme", "list", "download", "delete"]),
    slug: z.string().optional().describe("Folder name, for plugin or theme"),
    id: z.string().optional().describe("Backup id, for download or delete"),
    save_to: z.string().optional().describe("Absolute local folder, for download"),
    all: z.boolean().optional().describe("delete: remove every backup. database: include tables outside this site's prefix"),
  },
  run(async ({ site, action, slug, id, save_to, all }) => {
    switch (action) {
      case "database": return backupDb(site, all);
      case "plugin":
      case "theme":
        if (!slug) throw new Error("Provide slug (the folder name).");
        return bridge(site, "POST", "/backups/folder", { body: { type: action, slug } });
      case "list": return bridge(site, "GET", "/backups");
      case "delete":
        if (!id && !all) throw new Error("Provide id, or all=true.");
        return bridge(site, "POST", "/backups/delete", { body: all ? { all: true } : { ids: [id] } });
      case "download": {
        if (!id || !save_to || !path.isAbsolute(save_to)) throw new Error("Provide id and save_to (an absolute folder).");
        if (!/^[\w.-]+$/.test(id)) throw new Error("Not a backup id.");
        const dest = path.join(save_to, id);
        fs.mkdirSync(save_to, { recursive: true });
        const fd = fs.openSync(dest, "wx", 0o600);
        const hash = crypto.createHash("md5");
        let offset = 0, size = 1, md5;
        try {
          while (offset < size) {
            const r = await bridge(site, "GET", "/backups/read", { params: { id, offset: String(offset) } });
            const buf = Buffer.from(r.content_b64, "base64");
            if (!buf.length) throw new Error("The download stopped early.");
            size = r.size; md5 = r.md5 || md5; offset += buf.length;
            hash.update(buf); fs.writeSync(fd, buf);
          }
          if (hash.digest("hex") !== md5) throw new Error("The download did not match the original.");
        } catch (e) { fs.closeSync(fd); fs.unlinkSync(dest); throw e; }
        fs.closeSync(fd);
        return { saved: dest, bytes: size, verified: true };
      }
    }
  })
);

server.tool(
  "wp_check",
  "Visit the site's main pages as a stranger and report status, speed, size and any PHP error. Compares with the previous wp_check in this session. Can also fill a test WooCommerce cart to compare payment and delivery options; no order is placed.",
  {
    site: z.string(),
    paths: z.array(z.string()).optional(),
    cart_product: z.number().optional().describe("WooCommerce product id"),
    cart_address: z.record(z.string(), z.string()).optional().describe("e.g. {country, state, city}"),
  },
  run(async ({ site, ...opts }) => {
    const now = await checkSite(site, opts);
    const last = snapshots.get(site);
    snapshots.set(site, now);
    return last ? { ...now, compared_with: last.at, differences: compare(last, now) } : now;
  })
);

server.tool(
  "wp_log",
  "The changes made on the site through this connection, newest first. Kept on the site and shown in Settings → WP MCP.",
  { site: z.string(), limit: z.number().optional().describe("Default 50, max 500") },
  run(({ site, limit }) => bridge(site, "GET", "/log", { params: { limit } }))
);

server.tool(
  "wp_connector_update",
  "Update the WP MCP Connector plugin on the site to the version bundled with this server. The current connection keeps working. Updating from 1.0 also moves its publicly readable .wpmcp-bak files into private storage.",
  { site: z.string() },
  run(async ({ site }) => {
    const from = (await bridge(site, "GET", "/info")).plugin;
    // The main file goes last, so the site never runs new code with parts missing.
    const files = ["inc/store.php", "inc/ops.php", "rescue.php", "uninstall.php", "wp-mcp-connector.php"];
    for (const f of files) {
      await bridge(site, "POST", "/fs/write", {
        body: { path: `plugins/wp-mcp-connector/${f}`, content_b64: fs.readFileSync(path.join(CONNECTOR, f)).toString("base64"), no_backup: true },
      });
    }
    let info;
    for (let i = 0; i < 12; i++) { // 1.0 did not refresh PHP's code cache, so the new code can take a moment
      try { info = await bridge(site, "GET", "/info"); } catch (e) { if (e.status && e.status < 500) throw e; }
      if (info?.plugin?.endsWith(VERSION)) break;
      await new Promise((r) => setTimeout(r, 1500));
    }
    if (!info?.plugin?.endsWith(VERSION)) throw new Error("The files were written but the site still runs the old code. Check again in a minute with wp_sites.");
    const sites = loadSites();
    sites[site].rescueToken = null;
    saveSites(sites);
    const { entries } = await bridge(site, "GET", "/fs/list", { params: { path: "plugins/wp-mcp-connector" } });
    return { from, to: info.plugin, rescue_ready: info.rescue_ready, files: entries.length };
  })
);

/* ---- files ---- */

server.tool(
  "wp_file_list",
  "List a directory on the site. Paths are relative to wp-content (e.g. 'themes/twentytwentyfour'). Empty path = wp-content itself.",
  { site: z.string(), path: z.string().optional() },
  run(({ site, path: p = "" }) => bridge(site, "GET", "/fs/list", { params: { path: p } }))
);

server.tool(
  "wp_file_read",
  "Read a file from the site (relative to wp-content, e.g. 'themes/mytheme/functions.php'). Returns the text content.",
  { site: z.string(), path: z.string() },
  run(async ({ site, path: p }) => {
    const d = await bridge(site, "GET", "/fs/read", { params: { path: p } });
    const buf = Buffer.from(d.content_b64, "base64");
    const isText = !buf.subarray(0, 8000).includes(0);
    return isText
      ? `# ${d.path} (${d.size} bytes, modified ${d.modified}, saved versions: ${d.versions ?? (d.has_backup ? 1 : 0)})\n\n${buf.toString("utf8")}`
      : { ...d, content_b64: `<binary, ${d.size} bytes: use wp_file_download to save it>` };
  })
);

server.tool(
  "wp_file_write",
  "Write a file on the site (relative to wp-content). The previous version is kept. PHP with a syntax error is refused, and if a PHP change makes the site stop working it is undone automatically. For files already on this computer use wp_file_upload.",
  {
    site: z.string(),
    path: z.string(),
    content: z.string().describe("Full new file content"),
    no_backup: z.boolean().optional().describe("Do not keep the previous version (also disables automatic undo)"),
    force: z.boolean().optional().describe("Write PHP even if it has a syntax error"),
  },
  run(async ({ site, path: p, content, no_backup, force }) => {
    const write = () => bridge(site, "POST", "/fs/write", {
      body: { path: p, content_b64: Buffer.from(content, "utf8").toString("base64"), no_backup, force },
    });
    if (!isPhp(p) || no_backup || force) return write();
    return guarded(site, async () => { const result = await write(); return { written: [{ path: p, saved_version: result.saved_version }], result }; });
  })
);

const SKIP = /^(\.git|\.svn|node_modules|\.DS_Store|\.env.*|Thumbs\.db)$/;

server.tool(
  "wp_file_upload",
  "Send a file or a whole folder from this computer to the site (relative to wp-content), without passing it through the conversation. Existing files are kept as saved versions. .git, node_modules and .env files are skipped. If PHP files are sent and the site stops working, everything is undone.",
  {
    site: z.string(),
    local: z.string().describe("Absolute path of a local file or folder"),
    remote: z.string().describe("Destination path of the file or folder, e.g. 'themes/mytheme'"),
    no_backup: z.boolean().optional().describe("Do not keep previous versions (also disables automatic undo)"),
  },
  run(async ({ site, local, remote, no_backup }) => {
    const jobs = [], skipped = [];
    const base = remote.replace(/\/+$/, "");
    if (!fs.lstatSync(local).isDirectory()) jobs.push([local, base]);
    else (function walk(dir, rel) {
      for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const r = rel ? `${rel}/${e.name}` : e.name;
        if (SKIP.test(e.name) || e.isSymbolicLink()) skipped.push(r);
        else if (e.isDirectory()) walk(path.join(dir, e.name), r);
        else if (e.isFile()) jobs.push([path.join(dir, e.name), `${base}/${r}`]);
      }
    })(local, "");
    if (!jobs.length) throw new Error("Nothing to send.");
    // Included files first, entry files last, so a half-sent theme is less likely to load.
    jobs.sort((x, y) => (/(functions|index)\.php$/.test(x[1]) - /(functions|index)\.php$/.test(y[1])));
    const send = async () => {
      const failed = [], written = [];
      await pool(jobs, 3, async ([l, r]) => {
        try { const d = await sendFile(site, l, r, no_backup); written.push({ path: r, saved_version: d.saved_version, bytes: d.bytes }); }
        catch (e) { failed.push(`${r}: ${e.message}`); }
      });
      return { written, result: { sent: written.length, bytes: written.reduce((n, w) => n + w.bytes, 0), failed, skipped } };
    };
    return jobs.some(([, r]) => isPhp(r)) && !no_backup ? guarded(site, send) : (await send()).result;
  })
);

server.tool(
  "wp_file_download",
  "Save a file from the site (relative to wp-content) to this computer, any size.",
  { site: z.string(), path: z.string(), save_as: z.string().describe("Absolute local path; must not exist yet") },
  run(async ({ site, path: p, save_as }) => {
    if (!path.isAbsolute(save_as)) throw new Error("save_as must be an absolute path.");
    fs.mkdirSync(path.dirname(save_as), { recursive: true });
    const fd = fs.openSync(save_as, "wx");
    let offset = 0, size = 0;
    try {
      do {
        const r = await bridge(site, "GET", "/fs/read", { params: { path: p, offset: String(offset) } });
        const buf = Buffer.from(r.content_b64, "base64");
        size = r.size;
        if (!buf.length && offset < size) throw new Error("The download stopped early.");
        fs.writeSync(fd, buf);
        offset += buf.length;
      } while (offset < size);
    } catch (e) { fs.closeSync(fd); fs.unlinkSync(save_as); throw e; }
    fs.closeSync(fd);
    return { saved: save_as, bytes: size };
  })
);

server.tool(
  "wp_file_delete",
  "Delete a file (or a directory with recursive=true) on the site, relative to wp-content. A copy is kept first.",
  { site: z.string(), path: z.string(), recursive: z.boolean().optional(), no_backup: z.boolean().optional() },
  run(({ site, path: p, recursive, no_backup }) => bridge(site, "POST", "/fs/delete", { body: { path: p, recursive, no_backup } }))
);

server.tool(
  "wp_file_versions",
  "List the saved versions of a file, newest first. The original is always kept, plus the latest nine.",
  { site: z.string(), path: z.string() },
  run(({ site, path: p }) => bridge(site, "GET", "/fs/versions", { params: { path: p } }))
);

server.tool(
  "wp_file_restore",
  "Put a file back to a saved version (the latest one by default). Works even when a PHP error has taken WordPress down.",
  { site: z.string(), path: z.string(), version: z.string().optional().describe("From wp_file_versions") },
  run(async ({ site, path: p, version }) => {
    try {
      return await bridge(site, "POST", "/fs/restore", { body: { path: p, version } });
    } catch (e) {
      if (e.status && e.status < 500) throw e; // a real answer, such as "no saved version"
      return rescue(site, { path: p, ...(version ? { version } : {}) });
    }
  })
);

server.tool(
  "wp_cache_purge",
  "Clear page caches on the site (Jetpack Boost, WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed, SiteGround) and the WordPress object cache. Run when the live page still shows old content.",
  { site: z.string() },
  run(({ site }) => bridge(site, "POST", "/cache/purge"))
);

/* ---- escape hatch ---- */

server.tool(
  "wp_api",
  "Raw WordPress REST API request for anything not covered by the other tools (users, menus, settings, comments, WooCommerce, custom endpoints…). Path starts after /wp-json, e.g. '/wp/v2/settings' or '/wc/v3/orders'.",
  {
    site: z.string(),
    method: z.enum(["GET", "POST", "PUT", "PATCH", "DELETE"]),
    path: z.string().describe("REST path after /wp-json, starting with /"),
    body: z.string().optional().describe("JSON body for POST/PUT/PATCH"),
    params: z.string().optional().describe("JSON object of query parameters"),
  },
  run(async ({ site, method, path: p, body, params }) => {
    const data = await api(site, method, p.startsWith("/") ? p : "/" + p, {
      body: body ? JSON.parse(body) : undefined,
      params: params ? JSON.parse(params) : undefined,
    });
    const text = JSON.stringify(data, null, 2);
    return text.length > 60000 ? text.slice(0, 60000) + "\n… (truncated)" : data;
  })
);

/* ------------------------------------------------------------------ start */

const transport = new StdioServerTransport();
await server.connect(transport);
