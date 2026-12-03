#!/usr/bin/env bash
# HTTP smoke test through the real PHP server + router, against a disposable *_commtest DB.
# The live inventory_db is only read (table structures are copied, no data).
set -uo pipefail
cd "$(dirname "$0")/.."
PHP=${PHP:-/c/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe}
MYSQL=${MYSQL:-/c/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe}
SESS_DIR=${SESS_DIR:-/c/laragon/tmp}
# Own database per run (process ID), so a concurrent run cannot wipe this one's data.
TEST=${TEST_DB:-inventory_smoke$$_commtest}
case "$TEST" in
  *_commtest) ;;
  *) echo "Refusing to run: TEST_DB must end in _commtest (got '$TEST')." >&2; exit 2 ;;
esac
PORT=8099
URL="http://127.0.0.1:$PORT"
M="$MYSQL -uroot -h127.0.0.1"
PASS=0
FAIL=0

ok() {
  if [ "${2:-}" = "1" ]; then PASS=$((PASS+1)); echo "  PASS $1"
  else FAIL=$((FAIL+1)); echo "  FAIL $1 ${3:-}"; fi
}
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
jsonget() { "$PHP" -r "\$d=json_decode(stream_get_contents(STDIN),true); $1"; }

$M -e "DROP DATABASE IF EXISTS $TEST; CREATE DATABASE $TEST CHARACTER SET utf8mb4;"
for t in users categories suppliers products customers notifications user_permissions user_activity_log invoices \
         business_adviser_profile sales sale_items invoice_items reservations inventory_logs locations product_locations \
         rate_limits chatbot_logs notification_settings; do
  $M -e "CREATE TABLE $TEST.$t LIKE inventory_db.$t;" 2>/dev/null || true
done

export DB_NAME=$TEST DB_HOST=127.0.0.1 META_APP_ID=111111 META_APP_SECRET=test_app_secret \
       META_WEBHOOK_VERIFY_TOKEN=vt_test_123 APP_BASE_URL=https://pos.example.test OPENAI_API_KEY=
export COMM_ENCRYPTION_KEY=a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=
"$PHP" database/migrations/20261113_communication_centre.php > /dev/null
"$PHP" database/migrations/20261117_ai_customer_assistant.php > /dev/null
"$PHP" database/migrations/20261122_comm_adverts.php > /dev/null
$M $TEST -e "INSERT INTO users (id,username,password,role) VALUES (1,'admin1','x','admin'),(3,'cashier1','x','cashier');
  INSERT INTO categories (id,name) VALUES (1,'Flooring');
  INSERT INTO products (id,product_name,category_id,price,stock_quantity,reorder_level,is_active)
  VALUES (1,'Black Interlocking Rubber Tile',1,12.50,140,20,1);"
"$PHP" -r 'require "includes/communication/repository.php"; (new CommRepository())->saveAccount("facebook","PAGE1",["name"=>"Test Page"],"INVALID_TEST_TOKEN_0000000000",1);'

"$PHP" -S 127.0.0.1:$PORT -t . dev_server_router.php > /dev/null 2>&1 &
SERVER=$!
sleep 1.5

CSRF=abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789
printf 'user_id|i:1;role|s:5:"admin";username|s:6:"admin1";csrf_token|s:64:"%s";' "$CSRF" > "$SESS_DIR/sess_commtestadmin00000000000000"
printf 'user_id|i:3;role|s:7:"cashier";username|s:8:"cashier1";csrf_token|s:64:"%s";' "$CSRF" > "$SESS_DIR/sess_commtestcashier000000000000"
A="Cookie: PHPSESSID=commtestadmin00000000000000"
C="Cookie: PHPSESSID=commtestcashier000000000000"

echo "== Webhook endpoint =="
R=$(curl -s "$URL/webhooks/meta.php?hub.mode=subscribe&hub.verify_token=vt_test_123&hub.challenge=987654")
ok "verification handshake echoes challenge" "$([ "$R" = "987654" ] && echo 1)" "$R"
ok "wrong verify token rejected (403)" "$([ "$(code "$URL/webhooks/meta.php?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=1")" = 403 ] && echo 1)"
NOW_MS=$(( $(date +%s) * 1000 ))
BODY='{"object":"page","entry":[{"id":"PAGE1","time":1,"messaging":[{"sender":{"id":"PSID77"},"recipient":{"id":"PAGE1"},"timestamp":'$NOW_MS',"message":{"mid":"m_http1","text":"Do you have black rubber tiles?"}}]}]}'
SIG="sha256=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac test_app_secret | sed 's/^.* //')"
ok "unsigned POST rejected (403)" "$([ "$(code -X POST -H 'Content-Type: application/json' -d "$BODY" "$URL/webhooks/meta.php")" = 403 ] && echo 1)"
ok "bad signature rejected (403)" "$([ "$(code -X POST -H 'X-Hub-Signature-256: sha256=deadbeef' -d "$BODY" "$URL/webhooks/meta.php")" = 403 ] && echo 1)"
R1=$(curl -s -X POST -H "X-Hub-Signature-256: $SIG" -H 'Content-Type: application/json' -d "$BODY" "$URL/webhooks/meta.php")
ok "signed POST accepted" "$([ "$R1" = EVENT_RECEIVED ] && echo 1)" "$R1"
sleep 1
R2=$(curl -s -X POST -H "X-Hub-Signature-256: $SIG" -H 'Content-Type: application/json' -d "$BODY" "$URL/webhooks/meta.php")
ok "redelivery detected as duplicate" "$([ "$R2" = DUPLICATE ] && echo 1)" "$R2"
N=$($M -N $TEST -e "SELECT COUNT(*) FROM comm_messages WHERE external_message_id='m_http1'")
ok "message stored exactly once" "$([ "$N" = 1 ] && echo 1)" "$N"
# The webhook fetched the customer's profile from the real Graph API with the fake token:
ST0=$($M -N $TEST -e "SELECT status FROM comm_accounts WHERE external_id='PAGE1'")
ok "invalid token detected during webhook processing (real Graph API) → token_expired" "$([ "$ST0" = token_expired ] && echo 1)" "$ST0"
NT=$($M -N $TEST -e "SELECT COUNT(*) FROM notifications WHERE title='Facebook connection needs attention' AND user_id=1")
ok "administrator notified about the expired token" "$([ "$NT" = 1 ] && echo 1)" "$NT"
$M $TEST -e "UPDATE comm_accounts SET status='connected', last_error=NULL WHERE external_id='PAGE1'"

echo "== Access control =="
RD=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$URL/communication_centre.php")
ok "Communication Centre redirects signed-out users to login" "$(echo "$RD" | grep -q '^302 .*login.php' && echo 1)" "$RD"
ok "inbox API returns 401 when signed out" "$([ "$(code "$URL/api/communication.php?action=list")" = 401 ] && echo 1)"
ok "media endpoint returns 403 when signed out" "$([ "$(code "$URL/api/comm_media.php?id=1")" = 403 ] && echo 1)"
ok "config/communication.local.php not served" "$([ "$(code "$URL/config/communication.local.php")" = 404 ] && echo 1)"
ok "storage/ not served" "$([ "$(code "$URL/storage/.htaccess")" = 404 ] && echo 1)"
ok "tests/ not served" "$([ "$(code "$URL/tests/communication_selftest.php")" = 404 ] && echo 1)"
ok "cashier without grant gets 403 on Communication Centre" "$([ "$(code -H "$C" "$URL/communication_centre.php")" = 403 ] && echo 1)"
ok "cashier gets 403 from inbox API" "$([ "$(code -H "$C" "$URL/api/communication.php?action=list")" = 403 ] && echo 1)"
ok "cashier cannot open Communication Settings" "$([ "$(code -H "$C" "$URL/communication_settings.php")" = 403 ] && echo 1)"
ok "cashier cannot call admin API" "$([ "$(code -X POST -H "$C" -H "X-CSRF-Token: $CSRF" -d '{"action":"retry_failed"}' "$URL/api/communication_admin.php")" = 403 ] && echo 1)"

echo "== Pages (admin) =="
PAGE=$(curl -s -H "$A" "$URL/communication_centre.php")
ok "Communication Centre renders" "$(echo "$PAGE" | grep -q 'id="ccShell"' && echo 1)"
ok "sidebar shows Communication Centre link with unread badge 1" "$(echo "$PAGE" | grep -A1 'id="ccSidebarBadge"' | grep -q '>1<' && echo 1)"
SET=$(curl -s -H "$A" "$URL/communication_settings.php")
ok "Settings page renders" "$(echo "$SET" | grep -q 'id="pane-connections"' && echo 1)"
ok "Settings page never prints the app secret, encryption key or access tokens" "$(echo "$SET" | grep -qE 'test_app_secret|INVALID_TEST_TOKEN|a2tra2tr' || echo 1)"
ok "Settings page shows the webhook verify token for pasting into Facebook" "$(echo "$SET" | grep -q 'vt_test_123' && echo 1)"
ok "webhook URL uses APP_BASE_URL" "$(echo "$SET" | grep -q 'https://pos.example.test/webhooks/meta.php' && echo 1)"
for p in dashboard.php products.php business_adviser.php invoices.php inventory.php reports.php; do
  ok "existing page $p still renders (admin)" "$([ "$(code -H "$A" "$URL/$p")" = 200 ] && echo 1)"
done
CI=$(curl -s -H "$C" "$URL/create_invoice.php")
ok "create_invoice.php renders for cashier without the Communication link" "$(echo "$CI" | grep -q 'New Sale' && ! echo "$CI" | grep -q 'communication_centre.php' && echo 1)"

echo "== Inbox API (admin) =="
LIST=$(curl -s -H "$A" "$URL/api/communication.php?action=list")
CID=$(echo "$LIST" | jsonget 'echo $d["conversations"][0]["id"] ?? "";')
ok "list returns the conversation" "$([ -n "$CID" ] && echo 1)" "$LIST"
GET=$(curl -s -H "$A" "$URL/api/communication.php?action=get&id=$CID")
ok "get returns messages and open messaging window" "$(echo "$GET" | jsonget 'echo (($d["messages"][0]["body"] ?? "") === "Do you have black rubber tiles?" && $d["window"]["can_free_text"]) ? 1 : 0;')"
ok "get response contains no access token" "$(echo "$GET" | grep -q 'INVALID_TEST_TOKEN' || echo 1)"
ok "POST without CSRF token rejected" "$([ "$(code -X POST -H "$A" -H 'Content-Type: application/json' -d '{"action":"mark_read","id":1}' "$URL/api/communication.php")" = 403 ] && echo 1)"
AI=$(curl -s -X POST -H "$A" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' -d "{\"action\":\"ai_suggest\",\"id\":$CID}" "$URL/api/communication.php")
ok "AI suggest drafts a reply with the real POS price & stock" "$(echo "$AI" | jsonget '$r = $d["suggestion"]["reply"] ?? ""; echo (strpos($r, "12.50") !== false && strpos($r, "140") !== false) ? 1 : 0;')" "$AI"
SID=$(echo "$AI" | jsonget 'echo $d["suggestion"]["suggestion_id"] ?? 0;')
NOAPP=$(curl -s -X POST -H "$A" -H "X-CSRF-Token: $CSRF" -F action=send -F id=$CID -F "text=Test" -F ai_suggestion_id=$SID "$URL/api/communication.php")
ok "sending an AI draft without approval is refused" "$(echo "$NOAPP" | grep -q 'approve' && echo 1)" "$NOAPP"
QT=$(curl -s -X POST -H "$A" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' -d "{\"action\":\"build_quote\",\"id\":$CID,\"items\":[{\"product_id\":1,\"quantity\":10}]}" "$URL/api/communication.php")
ok "quotation built from POS price (10 x 12.50 = 125.00)" "$(echo "$QT" | jsonget 'echo (abs(($d["quote"]["total"] ?? 0) - 125) < 0.001) ? 1 : 0;')" "$QT"

echo "== Real Meta Graph API: invalid / expired token handling =="
SEND=$(curl -s -X POST -H "$A" -H "X-CSRF-Token: $CSRF" -F action=send -F id=$CID -F "text=Hello from test" "$URL/api/communication.php")
echo "    POS response: $SEND"
KIND=$(echo "$SEND" | jsonget 'echo $d["kind"] ?? "";')
ok "graph.facebook.com rejected the token and the POS classified it as token_expired" "$([ "$KIND" = token_expired ] && echo 1)" "kind=$KIND"
ST=$($M -N $TEST -e "SELECT status FROM comm_accounts WHERE external_id='PAGE1'")
ok "account flagged token_expired for administrators" "$([ "$ST" = token_expired ] && echo 1)" "$ST"
FM=$($M -N $TEST -e "SELECT status FROM comm_messages WHERE body='Hello from test'")
ok "failed send kept in conversation history as failed" "$([ "$FM" = failed ] && echo 1)" "$FM"
BLOCK=$(curl -s -X POST -H "$A" -H "X-CSRF-Token: $CSRF" -F action=send -F id=$CID -F "text=Again" "$URL/api/communication.php")
ok "further sends blocked with a reconnect message" "$(echo "$BLOCK" | grep -q 'reconnect' && echo 1)" "$BLOCK"

kill $SERVER 2>/dev/null
wait $SERVER 2>/dev/null
rm -f "$SESS_DIR/sess_commtestadmin00000000000000" "$SESS_DIR/sess_commtestcashier000000000000"
$M -e "DROP DATABASE IF EXISTS $TEST;"
echo
echo "HTTP result: $PASS passed, $FAIL failed"
[ $FAIL -eq 0 ]
