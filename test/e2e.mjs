/**
 * End-to-end test against a THROWAWAY local WordPress. It upgrades, breaks and
 * repairs the site, so never point it at a real one.
 *
 *   WP_PATH=/path/to/wordpress WP_URL=http://127.0.0.1:8080 node test/e2e.mjs
 *
 * Needs wp-cli. Start from an older WordPress to exercise the core upgrade.
 */
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { StdioClientTransport } from "@modelcontextprotocol/sdk/client/stdio.js";
import { execFileSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import crypto from "node:crypto";
import zlib from "node:zlib";

const { WP_PATH, WP_URL } = process.env;
if (!WP_PATH || !/^http:\/\/(127\.0\.0\.1|localhost)(:|\/|$)/.test(WP_URL || "")) throw new Error("Set WP_PATH and a localhost WP_URL.");
const ROOT = path.resolve(import.meta.dirname, "..");
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), "wpmcp-e2e-"));
const CONTENT = path.join(WP_PATH, "wp-content");
const PLUGIN = path.join(CONTENT, "plugins/wp-mcp-connector");

const wp = (...a) => execFileSync("wp", [...a, `--path=${WP_PATH}`], { encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] })
  .split("\n").filter((l) => !/^(PHP )?(Deprecated|Warning|Notice):/.test(l)).join("\n").trim(); // wp-cli prints these on newer PHP
const get = async (p, o) => { const r = await fetch(WP_URL + p, o); return { status: r.status, body: await r.text() }; };
let pass = 0; const bad = [];
const ok = (name, cond, note = "") => { cond ? pass++ : bad.push(name); console.log(`${cond ? "ok  " : "FAIL"} ${name}${cond ? "" : "  " + JSON.stringify(note)?.slice(0, 600)}`); };

const mint = (hours = 1) => {
  const token = "wpmcp_" + crypto.randomBytes(20).toString("hex");
  wp("eval", `update_option('wpmcp_tokens', [['hash'=>password_hash('${token}', PASSWORD_DEFAULT),'user'=>1,'created'=>time(),'expires'=>time()+${hours * 3600}]], false); if (method_exists('WPMCP_Connector','write_rescue_config')) WPMCP_Connector::write_rescue_config();`);
  return token;
};

const client = new Client({ name: "e2e", version: "1" });
await client.connect(new StdioClientTransport({ command: "node", args: [path.join(ROOT, "server.mjs")], env: { ...process.env, WP_MCP_SITES: path.join(TMP, "sites.json") } }));
const call = async (name, args) => {
  const r = await client.callTool({ name, arguments: { site: "t", ...args } }, undefined, { timeout: 280000 });
  const text = r.content[0].text;
  let data; try { data = JSON.parse(text); } catch { data = text; }
  return { err: !!r.isError, data, text };
};

/* 1. Start from connector 1.0, with a public backup on disk */
fs.rmSync(PLUGIN, { recursive: true, force: true });
fs.mkdirSync(PLUGIN, { recursive: true });
for (const f of ["wp-mcp-connector.php", "rescue.php"]) fs.writeFileSync(path.join(PLUGIN, f), execFileSync("git", ["-C", ROOT, "show", `5e173dc:bridge/wp-mcp-connector/${f}`]));
for (const o of ["wpmcp_version", "wpmcp_store", "wpmcp_tokens"]) try { wp("option", "delete", o); } catch {}
wp("plugin", "activate", "wp-mcp-connector");
fs.mkdirSync(path.join(CONTENT, "mu-plugins"), { recursive: true });
fs.writeFileSync(path.join(CONTENT, "mu-plugins/demo.php"), "<?php // v2\n");
fs.writeFileSync(path.join(CONTENT, "mu-plugins/demo.php.wpmcp-bak"), "<?php // v1 original\n");
const token = mint();
let r = await call("wp_connect", { name: "t", url: WP_URL, token });
ok("connects to a 1.0 site and says it is outdated", !r.err && /wp_connector_update/.test(r.data.action_needed), r);
r = await call("wp_updates");
ok("new tools explain themselves on a 1.0 site", r.err && /wp_connector_update/.test(r.text), r);
ok("1.0 leaves backups public", (await get("/wp-content/mu-plugins/demo.php.wpmcp-bak")).status === 200);
r = await call("wp_connector_update");
ok("connector updates itself to 1.1", !r.err && r.data.to.endsWith("1.1.0") && r.data.rescue_ready, r);
ok("old public backup is gone", !fs.existsSync(path.join(CONTENT, "mu-plugins/demo.php.wpmcp-bak")));
ok("old permanent rescue secret is gone", !fs.existsSync(path.join(PLUGIN, ".rescue-secret")) && wp("eval", "echo get_option('wpmcp_rescue_token', 'gone');") === "gone");
r = await call("wp_file_versions", { path: "mu-plugins/demo.php" });
ok("old backup kept as a private version", r.data.versions?.length === 1, r);
const store = wp("option", "get", "wpmcp_store");
ok("rescue config shows nothing in a browser", (await get("/wp-content/plugins/wp-mcp-connector/rescue-config.php")).body === "");
if (store.startsWith(CONTENT)) ok("private folder name cannot be guessed", /\/wpmcp-[a-z0-9]{24}$/.test(store), store);
ok("strangers are refused", (await get("/wp-json/wp-mcp/v1/backups")).status === 401);

/* 2. Files */
r = await call("wp_file_write", { path: "mu-plugins/demo.php", content: "<?php\nfunction ( {\n" });
ok("PHP syntax error is refused", r.err && /syntax error on line/.test(r.text) && fs.readFileSync(path.join(CONTENT, "mu-plugins/demo.php"), "utf8") === "<?php // v2\n", r);
r = await call("wp_file_write", { path: "mu-plugins/crash.php", content: "<?php\nthis_function_does_not_exist();\n" });
ok("a new file that crashes the site is undone", r.err && /working again/.test(r.text) && !fs.existsSync(path.join(CONTENT, "mu-plugins/crash.php")), r);
r = await call("wp_file_write", { path: "mu-plugins/demo.php", content: "<?php\nthis_function_does_not_exist();\n" });
ok("an edit that crashes the site is undone", r.err && fs.readFileSync(path.join(CONTENT, "mu-plugins/demo.php"), "utf8") === "<?php // v2\n", r);
ok("site is up", (await get("/")).status === 200);
for (let i = 0; i < 13; i++) await call("wp_file_write", { path: "uploads/n.txt", content: `n${i}` });
r = await call("wp_file_versions", { path: "uploads/n.txt" });
ok("ten versions kept, original included", r.data.versions.length === 10 && r.data.versions.at(-1).state === "file did not exist", r);
r = await call("wp_file_restore", { path: "uploads/n.txt", version: r.data.versions[2].version });
ok("restores a chosen version", !r.err && fs.readFileSync(path.join(CONTENT, "uploads/n.txt"), "utf8") === "n9", r);
for (const p of ["../wp-config.php", "uploads/../../wp-config.php", "a/./b"]) { r = await call("wp_file_read", { path: p }); ok(`path refused: ${p}`, r.err && /traversal/.test(r.text), r); }
for (const p of ["plugins", "themes", "uploads", "plugins/wp-mcp-connector", ""]) { r = await call("wp_file_delete", { path: p, recursive: true }); ok(`refuses to delete '${p}'`, r.err, r); }

const dir = path.join(TMP, "up"); fs.mkdirSync(path.join(dir, "sub/.git"), { recursive: true });
const big = crypto.randomBytes(5_300_000);
fs.writeFileSync(path.join(dir, "big.bin"), big); fs.writeFileSync(path.join(dir, "sub/a.txt"), "සිංහල"); fs.writeFileSync(path.join(dir, "empty.txt"), "");
fs.writeFileSync(path.join(dir, ".env"), "SECRET=1"); fs.writeFileSync(path.join(dir, "sub/.git/x"), "x");
r = await call("wp_file_upload", { local: dir, remote: "uploads/up" });
ok("folder upload, secrets skipped", r.data.sent === 3 && !r.data.failed.length && r.data.skipped.length === 2, r);
ok("large file arrives intact", fs.readFileSync(path.join(CONTENT, "uploads/up/big.bin")).equals(big));
r = await call("wp_file_download", { path: "uploads/up/big.bin", save_as: path.join(TMP, "back.bin") });
ok("large file downloads intact", !r.err && fs.readFileSync(path.join(TMP, "back.bin")).equals(big), r);
fs.symlinkSync(TMP, path.join(CONTENT, "uploads/up/link"));
r = await call("wp_file_delete", { path: "uploads/up", recursive: true });
ok("folder delete keeps a copy and does not follow links", !r.err && /^folder-/.test(r.data.backup) && fs.existsSync(path.join(TMP, "back.bin")), r);
const png = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
const media = path.join(TMP, "media"); fs.mkdirSync(media); for (const n of ["a.png", "b.png", "රූපය.png"]) fs.writeFileSync(path.join(media, n), png); fs.writeFileSync(path.join(media, "notes.txt"), "x");
r = await call("wp_media_upload", { file_path: media, alt_texts: { "a.png": "First" } });
ok("media folder upload", r.data.uploaded === 3 && r.data.failed === 0, r);

/* 3. Updates. A mu-plugin offers local packages so good and crashing updates can both be tried */
const zip = (slug, ver, body) => {
  const d = path.join(TMP, "pk", ver, slug); fs.mkdirSync(d, { recursive: true });
  fs.writeFileSync(path.join(d, `${slug}.php`), `<?php\n/* Plugin Name: ${slug}\nVersion: ${ver} */\n${body}\n`);
  const z = path.join(TMP, `${slug}-${ver}.zip`); execFileSync("zip", ["-qr", z, slug], { cwd: path.dirname(d) }); return z;
};
const good = zip("t-good", "2.0", ""), crash = zip("t-crash", "2.0", "this_function_does_not_exist();");
for (const s of ["t-good", "t-crash"]) { const d = path.join(CONTENT, "plugins", s); fs.mkdirSync(d, { recursive: true }); fs.writeFileSync(path.join(d, `${s}.php`), `<?php\n/* Plugin Name: ${s}\nVersion: 1.0 */\n`); wp("plugin", "activate", s); }
fs.writeFileSync(path.join(CONTENT, "mu-plugins/offers.php"), `<?php add_filter('site_transient_update_plugins', function ($t) { if (!is_object($t)) $t = new stdClass; foreach (['t-good' => '${good}', 't-crash' => '${crash}'] as $s => $z) { $f = "$s/$s.php"; $p = WP_PLUGIN_DIR . "/$f"; if (is_file($p) && strpos(file_get_contents($p), 'Version: 1.0')) $t->response[$f] = (object) ['slug' => $s, 'plugin' => $f, 'new_version' => '2.0', 'package' => $z]; } return $t; });`);
r = await call("wp_updates");
const names = r.data.plugins?.map((p) => p.plugin) || [];
ok("lists waiting updates", names.includes("t-good/t-good.php") && names.includes("t-crash/t-crash.php"), r);
const core = r.data.core?.[0]?.version, real = names.find((n) => !n.startsWith("t-"));
r = await call("wp_check"); ok("site check", !r.err && r.data.pages.length > 3 && r.data.pages.every((p) => p.status === 200 && !p.php_error), r);
r = await call("wp_upgrade", { items: ["t-good/t-good.php", ...(real ? [real] : []), "t-crash/t-crash.php", "never/reached.php"] });
ok("good updates applied and still active", r.data.done?.length === (real ? 2 : 1) && r.data.done.every((d) => d.active === d.was_active && d.to !== d.from), r);
ok("crashing update is rolled back", /stopped working/.test(r.data.stopped) && r.data.rolled_back?.rolled_back === "t-crash" && r.data.site_working, r);
ok("crashed plugin is on its old version", /Version: 1\.0/.test(fs.readFileSync(path.join(CONTENT, "plugins/t-crash/t-crash.php"), "utf8")));
ok("later items not attempted", r.data.not_attempted?.[0] === "never/reached.php", r);
const goodBackup = r.data.done?.[0]?.rollback, dbId = r.data.database_backup;
r = await call("wp_rollback", { id: goodBackup });
ok("manual rollback", !r.err && /Version: 1\.0/.test(fs.readFileSync(path.join(CONTENT, "plugins/t-good/t-good.php"), "utf8")), r);
r = await call("wp_upgrade", { items: ["t-good/t-good.php"], skip_db_backup: true });
ok("updates again after rollback", r.data.done?.[0]?.to === "2.0", r);
if (core) { r = await call("wp_upgrade", { items: ["core"], skip_db_backup: true }); ok(`core upgrade to ${core}`, r.data.done?.[0]?.to === core && wp("core", "version") === core && r.data.site_working && r.data.pages_checked > 3, r); }
else console.log("--   core already current, upgrade not tested");

/* 4. Backups */
r = await call("wp_backup", { action: "download", id: dbId, save_to: path.join(TMP, "dl") });
ok("database backup downloads and verifies", r.data.verified && (fs.statSync(r.data.saved).mode & 0o777) === 0o600, r);
if (process.env.KEEP_DUMP) fs.copyFileSync(r.data.saved, process.env.KEEP_DUMP);
const sql = zlib.gunzipSync(fs.readFileSync(r.data.saved)).toString("latin1");
ok("dump is complete", sql.trimEnd().endsWith("-- complete") && /CREATE TABLE `\w+options`/.test(sql));
for (const id of ["../../wp-config.php", "db-x/../../y.sql.gz"]) { r = await call("wp_backup", { action: "delete", id }); ok(`backup id refused: ${id}`, r.err && /Not a backup id/.test(r.text), r); }
r = await call("wp_backup", { action: "delete", all: true });
const left = await call("wp_backup", { action: "list" });
ok("all backups deleted", !r.err && left.data.backups.length === 0, left);
r = await call("wp_cache_purge"); ok("cache purge", !r.err, r);
r = await call("wp_log", { limit: 200 });
ok("changes are logged without content or token", r.data.entries.some((e) => e.action.endsWith("/upgrade")) && !r.text.includes(token) && !/this_function/.test(r.text), r);

/* 5. Rescue and disconnect */
const rescue = (o) => get("/wp-content/plugins/wp-mcp-connector/rescue.php", { method: "POST", body: new URLSearchParams(o) });
ok("rescue refuses a wrong token", (await rescue({ token: "wpmcp_no", path: "uploads/n.txt" })).status === 403);
ok("rescue refuses path tricks", (await rescue({ token, path: "../wp-config.php" })).status === 400);
ok("rescue works with the live token", (await rescue({ token, path: "uploads/n.txt" })).status === 200);
r = await call("wp_disconnect"); ok("disconnects", /revoked/.test(r.data.remote), r);
ok("token is dead after disconnect", (await get("/wp-json/wp-mcp/v1/info", { headers: { "X-WPMCP-Token": token } })).status === 401);
ok("rescue is dead after disconnect", (await rescue({ token, path: "uploads/n.txt" })).status === 403);
const old = mint(-1);
ok("expired token refused", (await get("/wp-json/wp-mcp/v1/info", { headers: { "X-WPMCP-Token": old } })).status === 401);
const evil = await client.callTool({ name: "wp_connect", arguments: { name: "x", url: "http://example.com", token: "wpmcp_x" } });
ok("refuses plain http", evil.isError && /https/.test(evil.content[0].text));
r = JSON.parse(fs.readFileSync(path.join(TMP, "sites.json"), "utf8")); ok("nothing left locally", !Object.keys(r).length);
wp("plugin", "deactivate", "wp-mcp-connector"); wp("plugin", "uninstall", "wp-mcp-connector");
ok("uninstall removes private storage", !fs.existsSync(store) && !fs.existsSync(PLUGIN));

await client.close();
for (const f of ["mu-plugins/demo.php", "mu-plugins/offers.php", "uploads/n.txt"]) fs.rmSync(path.join(CONTENT, f), { force: true });
fs.rmSync(TMP, { recursive: true, force: true });
console.log(`\n${pass} passed, ${bad.length} failed${bad.length ? ": " + bad.join("; ") : ""}`);
process.exit(bad.length ? 1 : 0);
