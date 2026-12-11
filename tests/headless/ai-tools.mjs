// Plan 009 checks over MCP (dev only, not shipped): the tools as an MCP client sees them, with
// two logins (a temporary administrator and the demo Editor), plus the Progress screen's browser
// loop over admin-ajax and the one real run.
//
//   node tests/headless/ai-tools.mjs list <noedit-post-id>
//   node tests/headless/ai-tools.mjs start <post-id>
//   node tests/headless/ai-tools.mjs links <translated-post-id>   (on the address in PXWM_MCP_URL)
//   node tests/headless/ai-tools.mjs browser <run-id>
//   node tests/headless/ai-tools.mjs real <post-id>
//
// Env: PXWM_MCP_CLIENT (path of wp-mcp's tests/headless/mcp-client.mjs), PXAT_ADMIN_AUTH
// ("login:application password"), PXAT_EDITOR_AUTH, PXAT_ADMIN_LOGIN ("login:password", for
// wp-login), PXAT_SITE (https://perxel-theme.ddev.site), PXAT_THEME_DIR (the DDEV project, for
// `ddev wp`), NODE_EXTRA_CA_CERTS (mkcert's CA). Every wait has its own timeout.
import { execFileSync } from 'node:child_process';

const { connect } = await import(process.env.PXWM_MCP_CLIENT);
const SITE = process.env.PXAT_SITE || 'https://perxel-theme.ddev.site';
const THEME = process.env.PXAT_THEME_DIR;
let failed = 0;

function ok(n, label, cond, detail = '') {
  if (!cond) failed++;
  console.log(`${cond ? 'ok' : 'FAIL'} ${n} ${label}${cond || !detail ? '' : ' - ' + (typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 600)}`);
}

function wp(...args) {
  return execFileSync('ddev', ['wp', ...args], { cwd: THEME, encoding: 'utf8', timeout: 300000, stdio: ['ignore', 'pipe', 'pipe'] });
}

async function as(who) {
  process.env.PXWM_MCP_AUTH = who === 'admin' ? process.env.PXAT_ADMIN_AUTH : process.env.PXAT_EDITOR_AUTH;
  return connect();
}

const OURS = ['translation_languages', 'translation_status', 'estimate_translation', 'translate_posts', 'get_translation_run', 'list_translation_runs', 'cancel_translation_run', 'resume_translation_run'];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const [cmd, arg] = process.argv.slice(2);

if (cmd === 'list') {
  const noedit = Number(arg);
  try { wp('option', 'delete', 'pxwm_abilities'); } catch { /* absent */ }
  let admin = await as('admin');
  let names = (await admin.list()).map((t) => t.name).filter((n) => OURS.includes(n));
  ok(2, `MCP tools/list as admin, translate_posts off by default: 7 of ours (${names.length})`, names.length === 7 && !names.includes('translate_posts'), names);
  let r = await admin.call('translate_posts', { post_ids: [noedit], languages: ['vi'], max_cost: 1 });
  ok(2, 'translate_posts refused as switched off', !r.ok && /switched off/.test(r.text), r.text);
  await admin.close();

  wp('option', 'update', 'pxwm_abilities', '{"translate_posts":true}', '--format=json');
  admin = await as('admin');
  names = (await admin.list()).map((t) => t.name).filter((n) => OURS.includes(n));
  ok(2, `switched on: admin sees all 8 (${names.length})`, names.length === 8, names);
  const langs = await admin.call('translation_languages', {});
  ok(3, 'admin: translation_languages has a credit field', langs.ok && 'credit' in langs.data, langs.text);
  await admin.close();

  const editor = await as('editor');
  names = (await editor.list()).map((t) => t.name).filter((n) => OURS.includes(n));
  ok(2, 'the Editor sees only the 3 reads', JSON.stringify(names.sort()) === JSON.stringify(['estimate_translation', 'translation_languages', 'translation_status']), names);
  r = await editor.call('translate_posts', { post_ids: [noedit], languages: ['vi'], max_cost: 1 });
  ok(2, 'the Editor is refused translate_posts with the capability and the role', !r.ok && /manage_options/.test(r.text) && /Editor/.test(r.text), r.text);
  const el = await editor.call('translation_languages', {});
  ok(3, 'the Editor sees no credit figure', el.ok && !('credit' in el.data), el.text);
  r = await editor.call('translation_status', { post: noedit });
  ok(3, "the Editor can't read a post they can't edit", !r.ok, r.text);
  await editor.close();
} else if (cmd === 'start') {
  const admin = await as('admin');
  const t0 = Date.now();
  const r = await admin.call('translate_posts', { post_ids: [Number(arg)], languages: ['vi'], max_cost: 0.5 });
  const ms = Date.now() - t0;
  ok(6, `over MCP translate_posts returns in ${ms} ms (< 3000) with a run_id`, r.ok && ms < 3000 && r.data.runs?.[0]?.run_id > 0, r.text);
  if (r.ok) {
    const g = await admin.call('get_translation_run', { run_id: r.data.runs[0].run_id });
    ok(6, 'get_translation_run over MCP: running, cap 0.5', g.ok && g.data.status === 'running' && g.data.cap_usd === 0.5, g.text);
    const c = await admin.call('cancel_translation_run', { run_id: r.data.runs[0].run_id });
    ok(10, 'cancel_translation_run over MCP', c.ok && c.data.status === 'stopped', c.text);
  }
  await admin.close();
} else if (cmd === 'links') {
  // A post with a translation, read over the address in PXWM_MCP_URL: on Perxel WP MCP's short
  // addresses (/mcp, /editor-mcp) WPML hasn't loaded its translation manager, so a bare
  // get_edit_post_link() threw (plan 013 on ogcg.vn).
  const post = Number(arg);
  const where = new URL(process.env.PXWM_MCP_URL || `${SITE}/wp-json/mcp/perxel-wp-mcp`).pathname;
  const admin = await as('admin');
  const safe = (p) => p.catch((e) => ({ ok: false, text: e.message, data: null })); // a PHP fatal is HTTP 500, not JSON
  const st = await safe(admin.call('translation_status', { post }));
  const vi = st.ok ? st.data.posts?.[0]?.languages?.vi : null;
  ok('L', `${where}: translation_status of a translated post answers with its edit link`, st.ok && vi && vi.id > 0 && /post\.php\?post=\d+&action=edit/.test(vi.edit_link || ''), st.text);
  const est = await safe(admin.call('estimate_translation', { post_ids: [post], languages: ['vi'] }));
  ok('L', `${where}: estimate_translation of a translated post answers`, est.ok, est.text);
  await admin.close();
} else if (cmd === 'browser') {
  // The Progress screen's JS: log in, read the nonce the page localizes, call pxat_process until done.
  const runId = Number(arg);
  const [log, pwd] = process.env.PXAT_ADMIN_LOGIN.split(':');
  const jar = new Map();
  const cookies = () => [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
  const keep = (res) => {
    for (const c of res.headers.getSetCookie?.() || []) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      jar.set(pair.slice(0, i), pair.slice(i + 1));
    }
  };
  let res = await fetch(`${SITE}/wp-login.php`, { headers: { Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' }, signal: AbortSignal.timeout(30000) });
  keep(res);
  jar.set('wordpress_test_cookie', 'WP%20Cookie%20check');
  res = await fetch(`${SITE}/wp-login.php`, {
    method: 'POST',
    redirect: 'manual',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: cookies() },
    body: new URLSearchParams({ log, pwd, 'wp-submit': 'Log In', redirect_to: `${SITE}/wp-admin/`, testcookie: '1' }),
    signal: AbortSignal.timeout(30000),
  });
  keep(res);
  res = await fetch(`${SITE}/wp-admin/admin.php?page=pxat-progress&run_id=${runId}`, { headers: { Cookie: cookies() }, signal: AbortSignal.timeout(60000) });
  const html = await res.text();
  const loc = (html.match(/PXAT_Progress = (\{.*?\});/) || [])[1];
  const nonce = loc ? JSON.parse(loc).nonce : '';
  ok(15, 'logged in, the Progress screen gives its nonce', !!nonce, `HTTP ${res.status}`);
  let phase = '';
  for (let i = 0; nonce && i < 20 && phase !== 'complete'; i++) {
    res = await fetch(`${SITE}/wp-admin/admin-ajax.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: cookies() },
      body: new URLSearchParams({ action: 'pxat_process', nonce, run_id: String(runId) }),
      signal: AbortSignal.timeout(200000),
    });
    const text = await res.text();
    let j = {};
    try { j = JSON.parse(text); } catch { /* shown below */ }
    phase = j?.data?.phase || '';
    if (!phase) console.log(`   pxat_process HTTP ${res.status}: ${text.slice(0, 300)}`);
  }
  ok(15, `pxat_process calls brought the run to complete (${phase})`, phase === 'complete');
} else if (cmd === 'real') {
  const post = Number(arg);
  const admin = await as('admin');
  const langs = await admin.call('translation_languages', {});
  ok('R', `translation_languages: ${langs.ok ? langs.data.model.id + ', key ' + langs.data.key_set : langs.text}`, langs.ok && langs.data.key_set);
  const est = await admin.call('estimate_translation', { post_ids: [post], languages: ['vi'] });
  ok('R', `estimate_translation: ${est.ok ? '$' + est.data.total.cost_usd + ', ' + est.data.total.tokens + ' tokens' : est.text}`, est.ok && est.data.total.posts === 1);
  const t = await admin.call('translate_posts', { post_ids: [post], languages: ['vi'], max_cost: 0.25 });
  ok('R', 'translate_posts started (max_cost 0.25)', t.ok, t.text);
  if (t.ok) {
    const runId = t.data.runs[0].run_id;
    console.log(`   run ${runId}: ${t.data.changes[0]}`);
    const start = Date.now();
    let g;
    let ticked = false;
    while (Date.now() - start < 300000) {
      await sleep(10000);
      g = await admin.call('get_translation_run', { run_id: runId });
      const s = g.ok ? g.data : {};
      console.log(`   ${Math.round((Date.now() - start) / 1000)} s: ${s.status} done ${s.counts?.done}/${s.counts?.total} $${s.cost_usd} runner ${JSON.stringify(s.runner)}`);
      if (s.status !== 'running') break;
      if (!ticked && Date.now() - start > 60000 && s.counts?.done === 0) {
        console.log('   cron path did not fire within 60 s: running wp perxel-ai-translate tick (cron path unproven locally)');
        console.log(wp('perxel-ai-translate', 'tick', `--run=${runId}`).trim());
        ticked = true;
      }
    }
    ok('R', `the run is done ${ticked ? 'after a manual tick (cron path unproven locally)' : 'through WP-Cron + the poll nudge only'}`, g?.ok && g.data.status === 'done', g?.text);
    ok('R', `cost $${g?.data?.cost_usd} > 0 and <= 0.25`, g?.ok && g.data.cost_usd > 0 && g.data.cost_usd <= 0.25);
    console.log(`REAL_COST ${g?.data?.cost_usd} CRON ${ticked ? 'unproven' : 'proven'}`);
    const safe = (p) => p.catch((e) => ({ ok: false, text: e.message, data: null })); // a PHP fatal is HTTP 500, not JSON
  const st = await safe(admin.call('translation_status', { post }));
    ok('R', 'translation_status now says translated', st.ok && st.data.posts[0].languages.vi.state === 'translated', st.text);
  }
  await admin.close();
} else {
  console.error('usage: ai-tools.mjs list|start|browser|real <id>');
  process.exit(2);
}
if (failed) console.log(`ai-tools.mjs ${cmd}: ${failed} failed`);
process.exit(failed ? 1 : 0);
