#!/usr/bin/env bash
# 线上 MCP 功能冒烟测试
# 原则: 读写闭环全部自包含(自建自删), 不触碰真实文章/评论/选项
# 用法: bash tests/live-smoke-test.sh [base-url] [token]

BASE="${1:-https://nav.ixu.me/mcp}"
TOKEN="${2:-}"
if [ -z "$TOKEN" ]; then
    echo "需要 token: bash tests/live-smoke-test.sh <base-url> <token>"; exit 1
fi
PASS=0; FAIL=0

call() {
    local name="$1"; local args="$2"
    if [ -z "$args" ]; then args='{}'; fi
    curl -s --noproxy '*' --max-time 20 -X POST "$BASE" \
        -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
        -d "{\"jsonrpc\":\"2.0\",\"id\":99,\"method\":\"tools/call\",\"params\":{\"name\":\"$name\",\"arguments\":$args}}" \
    | python3 -c "
import sys, json
try:
    d = json.load(sys.stdin)
except Exception:
    print('INVALID-RESPONSE'); sys.exit()
if 'error' in d:
    print('RPC_ERROR: ' + str(d['error'].get('message'))); sys.exit()
r = d.get('result', {})
text = r.get('content', [{}])[0].get('text', '')
print('ERROR: ' + text if r.get('isError') else text)"
}

check() { if echo "$2" | grep -q "$3"; then PASS=$((PASS+1)); echo "  ✓ $1"; else FAIL=$((FAIL+1)); echo "  ✗ $1"; echo "    实际: $(echo "$2" | head -c 250)"; fi }

echo "== 鉴权与协议 =="
R=$(curl -s --noproxy '*' -o /dev/null -w "%{http_code}" "$BASE"); check "GET -> 405" "$R" "405"
R=$(curl -s --noproxy '*' -X POST "$BASE" -d '{}' -o /dev/null -w "%{http_code}"); check "无 token -> 401" "$R" "401"
R=$(curl -s --noproxy '*' -X POST "$BASE" -H "Authorization: Bearer wrong" -d '{}' -o /dev/null -w "%{http_code}"); check "错 token -> 401" "$R" "401"
R=$(call initialize '{}'); check "initialize" "$R" '2025-03-26'
R=$(call ping '{}'); check "ping" "$R" '^{}'
R=$(curl -s --noproxy '*' -X POST "$BASE" -H "Authorization: Bearer $TOKEN" -d '{"jsonrpc":"2.0","id":5,"method":"tools/list"}' | python3 -c "import sys,json; print(len(json.load(sys.stdin)['result']['tools']))")
check "tools/list 26 个工具" "$R" "^26$"
R=$(curl -s --noproxy '*' -X POST "$BASE" -H "Authorization: Bearer $TOKEN" -d 'bad-json')
check "非法 JSON -> -32700" "$R" '\-32700'
R=$(call nope_tool '{}'); check "未知工具" "$R" 'RPC_ERROR'
R=$(curl -s --noproxy '*' -X POST "$BASE" -H "Authorization: Bearer $TOKEN" -d '{"jsonrpc":"2.0","method":"notifications/initialized"}')
if [ -z "$R" ]; then PASS=$((PASS+1)); echo "  ✓ 通知 -> 202 无响应体"; else FAIL=$((FAIL+1)); echo "  ✗ 通知: $R"; fi

echo "== 只读工具 =="
R=$(call get_site_info '{}'); check "get_site_info" "$R" '"generator":"Typecho 1.3.0"'
R=$(call list_posts '{"page":1,"pageSize":5}'); check "list_posts" "$R" '"items"'
R=$(call list_pages '{}'); check "list_pages" "$R" '"items"'
R=$(call list_categories '{}'); check "list_categories" "$R" '"items"'
R=$(call list_tags '{}'); check "list_tags" "$R" '"total"'
R=$(call list_comments '{"page":1,"pageSize":5}'); check "list_comments" "$R" '"items"'
R=$(call list_attachments '{}'); check "list_attachments" "$R" '"total"'
REAL_CID=$(echo "$R" > /dev/null; call list_posts '{"page":1,"pageSize":1}' | python3 -c "import sys,json; print(json.load(sys.stdin)['items'][0]['cid'])" 2>/dev/null)
R=$(call get_post "{\"cid\":$REAL_CID}"); check "get_post (真实文章 cid=$REAL_CID)" "$R" '"title"'
R=$(call get_post '{"cid":99999999}'); check "get_post 不存在 -> isError" "$R" '^ERROR:'

echo "== 文章 CRUD 闭环(自包含) =="
R=$(call create_post '{"title":"MCP线上验证-将删除","text":"smoke","markdown":true,"categorySlugs":["mcp-verify-tmp"],"tags":["mcp-smoke"]}')
check "create_post" "$R" '"cid"'
CID=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
R=$(call get_post "{\"cid\":$CID}"); check "get_post 新文章" "$R" 'MCP线上验证-将删除'
R=$(call update_post "{\"cid\":$CID,\"title\":\"MCP线上验证-改\",\"status\":\"draft\"}"); check "update_post" "$R" '"updated"'
R=$(call list_posts '{"keyword":"MCP线上验证","status":"draft"}'); check "list_posts 关键词+状态过滤" "$R" 'MCP线上验证-改'
R=$(call delete_post "{\"cid\":$CID}"); check "delete 无 confirm 被拒" "$R" '^ERROR:.*confirm'
R=$(call delete_post "{\"cid\":$CID,\"confirm\":true}"); check "delete confirm 成功" "$R" '"deleted"'
R=$(call get_post "{\"cid\":$CID}"); check "已删文章不可读" "$R" '^ERROR:'
R=$(call create_post '{"title":"MCP临时挂类-将删除","categorySlugs":["mcp-verify-tmp"]}' >/dev/null)
CID2=$(call list_posts '{"keyword":"MCP临时挂类"}' | python3 -c "import sys,json; print(json.load(sys.stdin)['items'][0]['cid'])")
R=$(call create_category '{"name":"MCP验证分类-将删除"}'); check "create_category" "$R" '"mid"'
MID=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['mid'])")
R=$(call delete_category "{\"mid\":$MID,\"confirm\":true}"); check "有文章的分类删除被拒" "$R" '^ERROR:.*仍有'
call delete_post "{\"cid\":$CID2,\"confirm\":true}" > /dev/null
R=$(call delete_category "{\"mid\":$MID,\"confirm\":true}"); check "空分类删除成功" "$R" '"deleted"'

echo "== 附件闭环(自包含) =="
PNG="iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
R=$(call upload_attachment "{\"filename\":\"mcp-smoke-test.png\",\"contentBase64\":\"$PNG\"}")
check "upload_attachment" "$R" '"url"'
ATT=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
URL=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['url'])")
CODE=$(curl -s --noproxy '*' -o /dev/null -w "%{http_code}" "$URL"); check "附件 URL 可访问 ($CODE)" "$CODE" "200"
R=$(call delete_attachment "{\"cid\":$ATT}"); check "delete 附件无 confirm 被拒" "$R" '^ERROR:.*confirm'
R=$(call delete_attachment "{\"cid\":$ATT,\"confirm\":true}"); check "delete 附件成功" "$R" '"fileDeleted":true'
CODE=$(curl -s --noproxy '*' -o /dev/null -w "%{http_code}" "$URL"); check "附件文件已删 ($CODE)" "$CODE" "404"

echo "== 输入校验与注入 =="
R=$(call list_posts '{"pageSize":9999}'); check "pageSize 收敛到 100" "$R" '"pageSize": 100'
R=$(call create_post '{"title":"注入测试-将删除","slug":"'"'"' OR 1=1--"}'); check "slug 注入清洗" "$R" '"cid"'
CIDX=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
call delete_post "{\"cid\":$CIDX,\"confirm\":true}" > /dev/null
R=$(call create_post '{}'); check "create_post 缺 title 被拒" "$R" '^ERROR:'
R=$(call get_page "{\"cid\":$REAL_CID}"); check "get_page 拒绝 post 类型" "$R" '^ERROR:'

echo
echo "结果: $PASS 通过, $FAIL 失败"
[ "$FAIL" = "0" ]
