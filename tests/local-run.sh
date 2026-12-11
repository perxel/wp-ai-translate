#!/bin/sh
# Plan 009's local block (dev only, not shipped): set up WPML + this build on the perxel-theme
# DDEV site, run checks 1-18 with the stub provider, one real run, and tear everything down
# (EXIT trap). Run from the plugin folder, inside Perxel WP MCP's site lock, capped:
#
#   ~/PHUC-LOCAL/perxel/wp-ai-builder/tests/headless/locked.sh \
#     perl -e 'alarm shift; exec @ARGV' 1800 sh tests/local-run.sh
#
# Env: PXAT_REAL=0 skips the real run; PXAT_STEPS="c3 c9" runs only those PHP checks (setup and
# teardown always run). Never calls locked.sh itself. Prints "ok N ..." / "FAIL N ..." lines.
set -u
W=$(cd "$(dirname "$0")/.." && pwd)
T=$HOME/PHUC-LOCAL/perxel/perxel-theme
M=$HOME/PHUC-LOCAL/perxel/wp-ai-builder
PL=$T/public/wp-content/plugins
MU=$T/public/wp-content/mu-plugins
TD=$T/.pxat-009-tests
IN=/var/www/html/.pxat-009-tests
BASE=/tmp/pxat-009-baseline-plugins.csv
WPML_ZIP=$HOME/.cache/wp-vault/sitepress-multilingual-cms-4.9.7.zip
# WPML String Translation, as on ogcg.vn: with it WPML hooks its page-builder link filter, which
# needs the translation manager (not loaded on Perxel WP MCP's short addresses).
ST_ZIP=$HOME/.cache/wp-vault/wpml-string-translation-3.5.4.zip
TABLES=/tmp/pxat-009-baseline-tables.txt
STEPS=${PXAT_STEPS:-all}
WPML_BEFORE=0
ST_BEFORE=0
REAL=${PXAT_REAL:-1}

cap() { perl -e 'alarm shift; exec @ARGV' "$@"; }
dwp() { (cd "$T" && cap 600 ddev wp "$@" 2>&1) | grep -v -e 'wp_update_plugins' -e 'could not establish a secure connection'; }
ph() { dwp eval-file "$IN/wp/ai-tools.php" "$@" --user=pxat-009-admin; }
fpm() { (cd "$T" && cap 60 ddev exec 'kill -USR2 $(pgrep -o -f "php-fpm: master")' >/dev/null 2>&1); sleep 3; }
want() { [ "$STEPS" = all ] || echo " $STEPS " | grep -q " $1 "; }
say() { echo; echo "== $*"; }
node_t() { cap 600 node "$W/tests/headless/ai-tools.mjs" "$@"; }

export PXWM_MCP_CLIENT="$M/tests/headless/mcp-client.mjs"
export PXAT_THEME_DIR="$T"
export PXAT_SITE=https://perxel-theme.ddev.site
export NODE_EXTRA_CA_CERTS="$(mkcert -CAROOT)/rootCA.pem"

P=$(dwp db prefix | tail -1)

compare() {
  ok=1
  dwp plugin list --format=csv --fields=name,status,version | grep -v '^Warning' > /tmp/pxat-009-after.csv
  grep -v '^Warning' "$BASE" > /tmp/pxat-009-before.csv
  if diff -q /tmp/pxat-009-before.csv /tmp/pxat-009-after.csv >/dev/null 2>&1; then echo "ok T plugin list equals the baseline"; else echo "FAIL T plugin list differs"; diff /tmp/pxat-009-before.csv /tmp/pxat-009-after.csv; ok=0; fi
  dwp db query "SHOW TABLES" --skip-column-names | grep -v '^Warning' | sort > /tmp/pxat-009-tables-after.txt
  if diff -q "$TABLES" /tmp/pxat-009-tables-after.txt >/dev/null 2>&1; then echo "ok T table list equals the baseline"; else echo "FAIL T table list differs"; diff "$TABLES" /tmp/pxat-009-tables-after.txt; ok=0; fi
  if [ "$WPML_BEFORE" = 0 ]; then
    n=$(dwp db query "SHOW TABLES LIKE '${P}icl%'" --skip-column-names | grep -c . ); [ "$n" = 0 ] && echo "ok T no icl_* tables" || { echo "FAIL T $n icl_* tables left"; ok=0; }
  fi
  n=$(dwp db query "SHOW TABLES LIKE '${P}pxat%'" --skip-column-names | grep -c . ); [ "$n" = 0 ] && echo "ok T no pxat_* tables" || { echo "FAIL T $n pxat_* tables left"; ok=0; }
  n=$(dwp db query "SELECT COUNT(1) FROM ${P}options WHERE option_name LIKE '%pxat%'" --skip-column-names | grep -v "^$" | tail -1); [ "$n" = 0 ] && echo "ok T no pxat options (transients included)" || { echo "FAIL T $n pxat options left"; ok=0; }
  n=$(dwp db query "SELECT COUNT(1) FROM ${P}posts WHERE post_title LIKE '%pxat-test%'" --skip-column-names | grep -v "^$" | tail -1); [ "$n" = 0 ] && echo "ok T no pxat-test posts" || { echo "FAIL T $n pxat-test posts left"; ok=0; }
  n=$(dwp cron event list --hook=pxat_bg_tick --format=count | tail -1); [ "$n" = 0 ] && echo "ok T no scheduled pxat_bg_tick" || { echo "FAIL T $n pxat_bg_tick events left"; ok=0; }
  [ "$ok" = 1 ]
}

teardown() {
  set +e
  say "Teardown"
  # 17: deactivation clears scheduled ticks (one scheduled now to prove it), uninstall removes the rest.
  dwp eval 'wp_schedule_single_event( time() + 3600, "pxat_bg_tick", array( 999999 ) );' >/dev/null
  ph cleanup
  dwp user delete pxat-009-admin --yes >/dev/null
  dwp user delete pxat-009-gone --yes >/dev/null 2>&1
  for u in $(dwp user application-password list editor --name=pxat-009 --field=uuid); do dwp user application-password delete editor "$u" >/dev/null; done
  rm -f "$MU/pxat-test-stub.php"
  dwp plugin deactivate perxel-ai-translate
  n=$(dwp cron event list --hook=pxat_bg_tick --format=count | tail -1)
  [ "$n" = 0 ] && echo "ok 17 deactivating clears every scheduled pxat_bg_tick" || echo "FAIL 17 $n pxat_bg_tick events after deactivation"
  dwp plugin uninstall perxel-ai-translate
  n=$(dwp db query "SHOW TABLES LIKE '${P}pxat%'" --skip-column-names | grep -c .)
  o=$(dwp db query "SELECT COUNT(1) FROM ${P}options WHERE option_name LIKE '%pxat%'" --skip-column-names | grep -v "^$" | tail -1)
  [ "$n" = 0 ] && [ "$o" = 0 ] && echo "ok 17 uninstall removes the tables and every pxat option (pxat_bg_state, transients)" || echo "FAIL 17 after uninstall: $n tables, $o options"
  [ -d "$PL/perxel-ai-translate" ] && rm -rf "$PL/perxel-ai-translate"
  [ -d "$T/.pxat-009-aside" ] && mv "$T/.pxat-009-aside" "$PL/perxel-ai-translate"
  dwp plugin deactivate wpml-string-translation
  [ "$ST_BEFORE" = 0 ] && dwp plugin uninstall wpml-string-translation
  # Tables String Translation added (not in the baseline) go with it.
  [ "$ST_BEFORE" = 0 ] && for t in $(dwp db query "SHOW TABLES LIKE '${P}icl%'" --skip-column-names | grep -v '^Warning' | sort | comm -23 - "$TABLES"); do dwp db query "DROP TABLE IF EXISTS \`$t\`" >/dev/null; done
  dwp plugin deactivate sitepress-multilingual-cms
  # WPML installed (inactive) before the run: leave it so, with its tables and settings.
  [ "$WPML_BEFORE" = 0 ] && dwp plugin uninstall sitepress-multilingual-cms
  [ "$WPML_BEFORE" = 0 ] && for t in $(dwp db query "SHOW TABLES LIKE '${P}icl%'" --skip-column-names); do dwp db query "DROP TABLE IF EXISTS \`$t\`" >/dev/null; done
  [ "$WPML_BEFORE" = 0 ] && for o in $(dwp db query "SELECT option_name FROM ${P}options WHERE option_name LIKE 'icl\_%' OR option_name LIKE '\_icl\_%' OR option_name LIKE 'wpml%' OR option_name LIKE '\_wpml%' OR option_name LIKE 'WPML%'" --skip-column-names); do dwp option delete "$o" >/dev/null; done
  dwp option delete pxwm_abilities >/dev/null 2>&1
  rm -rf "$TD" "$T/sitepress-multilingual-cms-4.9.7.zip"
  rm -f "$T/$(basename "$ST_ZIP")" /tmp/pxat-009-tables-after.txt
  rm -f /tmp/pxat-009-admin-pass /tmp/pxat-009-editor-pass /tmp/pxat-009-admin-login /tmp/pxat-009-after.csv /tmp/pxat-009-before.csv
  fpm
  say "Compare with the baseline"
  if ! compare; then
    echo "restoring the snapshot pxat-before-009"
    (cd "$T" && cap 900 ddev snapshot restore pxat-before-009)
    fpm
    compare && echo "ok T clean after the snapshot restore" || echo "FAIL T still not clean after the restore"
  fi
}

# ---------------------------------------------------------------------------------------------
say "18 lint and zip (worktree)"
(cd "$W" && cap 600 composer run lint >/tmp/pxat-009-lint.txt 2>&1) && echo "ok 18 lint green" || { echo "FAIL 18 lint"; tail -20 /tmp/pxat-009-lint.txt; }
(cd "$W" && cap 1200 composer run build >/dev/null 2>&1)
ZIP=$W/dist/perxel-ai-translate.zip
L=$(unzip -l "$ZIP")
echo "$L" | grep -q 'includes/Background.php' && echo "$L" | grep -q 'includes/Ai_Tools.php' && ! echo "$L" | grep -q '/tests/' \
  && echo "ok 18 the zip has Background.php and Ai_Tools.php and no tests/" || echo "FAIL 18 zip contents"

say "Setup"
# A fresh snapshot each block (an old one would roll back what other plans did since).
(cd "$T" && cap 120 ddev snapshot --cleanup --name pxat-before-009 -y >/dev/null 2>&1)
(cd "$T" && cap 900 ddev snapshot --name pxat-before-009) | tail -1
# The baseline is taken here, inside the lock: other plans change the site between blocks.
dwp plugin list --format=csv --fields=name,status,version | grep -v '^Warning' > "$BASE"
WPML_BEFORE=$(grep -c '^sitepress-multilingual-cms,' "$BASE")
ST_BEFORE=$(grep -c '^wpml-string-translation,' "$BASE")
dwp db query "SHOW TABLES" --skip-column-names | grep -v '^Warning' | sort > "$TABLES"
trap teardown EXIT
dwp wp-mcp tools --user=phucbm >/dev/null && echo "ok setup wp wp-mcp tools runs" || echo "FAIL setup wp wp-mcp tools (mid-edit?)"
mkdir -p "$TD" && cp -R "$W/tests/wp" "$TD/"
if [ "$WPML_BEFORE" = 0 ]; then
  cp "$WPML_ZIP" "$T/" && dwp plugin install "/var/www/html/$(basename "$WPML_ZIP")" --activate | tail -1
  rm -f "$T/$(basename "$WPML_ZIP")"
else
  dwp plugin activate sitepress-multilingual-cms | tail -1
fi
dwp eval-file "$IN/wp/wpml-setup.php" --user=phucbm
dwp eval-file "$IN/wp/wpml-setup.php" verify --user=phucbm
if [ "$ST_BEFORE" = 0 ] && [ -f "$ST_ZIP" ]; then
  cp "$ST_ZIP" "$T/" && dwp plugin install "/var/www/html/$(basename "$ST_ZIP")" --activate | tail -1
  rm -f "$T/$(basename "$ST_ZIP")"
else
  dwp plugin activate wpml-string-translation | tail -1
fi
[ -d "$PL/perxel-ai-translate" ] && mv "$PL/perxel-ai-translate" "$T/.pxat-009-aside"
(cd "$PL" && unzip -q -o "$ZIP")
dwp plugin activate perxel-ai-translate | tail -1
cp "$W/tests/wp/stub-provider.php" "$MU/pxat-test-stub.php"
fpm
printf 'stub-key-not-real' | (cd "$T" && cap 120 ddev wp perxel-ai-translate config --provider=openrouter --key-stdin --batched=1 --input-price=1 --output-price=1 2>&1) | tail -1
PW=$(openssl rand -hex 16)
dwp user create pxat-009-admin pxat-009-admin@pxwm-tests.invalid --role=administrator --user_pass="$PW" --porcelain >/dev/null
umask 077
echo "pxat-009-admin:$PW" > /tmp/pxat-009-admin-login
dwp user application-password create pxat-009-admin pxat-009 --porcelain | tail -1 > /tmp/pxat-009-admin-pass
dwp user application-password create editor pxat-009 --porcelain | tail -1 > /tmp/pxat-009-editor-pass
export PXAT_ADMIN_AUTH="pxat-009-admin:$(cat /tmp/pxat-009-admin-pass)"
export PXAT_EDITOR_AUTH="editor:$(cat /tmp/pxat-009-editor-pass)"
export PXAT_ADMIN_LOGIN="$(cat /tmp/pxat-009-admin-login)"

say "Checks"
if want c1; then
  r=$(dwp --skip-plugins=perxel-wp-mcp eval 'echo ( class_exists( "Perxel_Ai_Translate\\Ai_Tools", false ) ? "loaded" : "not-loaded" ) . " " . did_action( "pxwm_register_tools" ) . " " . ( class_exists( "Perxel_Ai_Translate\\Plugin", false ) ? "booted" : "no-boot" );' | tail -1)
  [ "$r" = "not-loaded 0 booted" ] && echo "ok 1 Perxel WP MCP absent: PAT loads, Ai_Tools not loaded, pxwm_register_tools never fired" || echo "FAIL 1 absent: $r"
  dwp --skip-plugins=perxel-wp-mcp perxel-ai-translate runs >/dev/null && echo "ok 1 PAT works without it (wp perxel-ai-translate runs)" || echo "FAIL 1 PAT runs without Perxel WP MCP"
  ph c1
fi
want c2 && { ph c2; n=$(dwp wp-mcp tools --user=pxat-009-admin | grep -c -E 'translation_languages|translation_status|estimate_translation|translate_posts|get_translation_run|list_translation_runs|cancel_translation_run|resume_translation_run'); echo "   wp wp-mcp tools lists $n of the 8"; [ "$n" -ge 7 ] && echo "ok 2 wp wp-mcp tools shows them" || echo "FAIL 2 wp wp-mcp tools: $n"; }
if want mcp; then
  ids=$(ph prep_mcp | tail -1)
  noedit=$(echo "$ids" | sed 's/.*"noedit":\([0-9]*\).*/\1/')
  post=$(echo "$ids" | sed 's/.*"post":\([0-9]*\).*/\1/')
  node_t list "$noedit"
  node_t start "$post"
  tr=$(echo "$ids" | sed 's/.*"translated":\([0-9]*\).*/\1/')
  for u in /mcp /editor-mcp /wp-json/mcp/perxel-wp-mcp; do PXWM_MCP_URL="$PXAT_SITE$u" node_t links "$tr"; done
fi
for c in c3 c4 c5 c6 c7 c8 c9 c10; do want $c && ph $c; done
if want c11; then
  ph prep11
  ph tick11 & ph tick11 & ph claim11 &
  wait
  ph verify11
fi
if want c12; then
  ph prep12
  ph tick12 >/dev/null 2>&1 &
  sleep 10
  (cd "$T" && ddev exec "pkill -9 -f 'ai-tools.php tick12'")
  wait
  ph verify12
fi
for c in c13 c14; do want $c && ph $c; done
if want c15; then
  run=$(ph prep15 | sed -n 's/^run //p')
  node_t browser "$run"
  ph verify15
fi
want c16 && dwp eval-file "$IN/wp/run-model.php" --user=pxat-009-admin

if [ "$REAL" = 1 ]; then
  say "Real run (OpenRouter, the Mac's shared key)"
  rm -f "$MU/pxat-test-stub.php"
  fpm
  before=$(cap 60 ~/.claude/skills/perxel-openrouter/scripts/perxel-openrouter status 2>&1 | grep -i 'key limit')
  echo "   before: $before"
  grep '^OPENROUTER_API_KEY=' "$HOME/.config/perxel-openrouter/.env" | cut -d= -f2- | tr -d '"'"'" | tr -d '\n' \
    | (cd "$T" && cap 120 ddev wp perxel-ai-translate config --key-stdin --input-price=0 --output-price=0 2>&1) | grep -v 'api key'
  (cd "$T" && cap 120 ddev wp perxel-ai-translate config --test 2>&1) | grep -E 'OK|Error|model'
  dwp option delete pxat_test_stub >/dev/null
  post=$(ph prep_real | sed -n 's/^post //p')
  node_t real "$post"
  ph verify_real "$post"
  after=$(cap 60 ~/.claude/skills/perxel-openrouter/scripts/perxel-openrouter status 2>&1 | grep -i 'key limit')
  echo "   after: $after"
fi
