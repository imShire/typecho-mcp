#!/usr/bin/env bash
# MCP 插件集成测试
# 前置: test-site 已安装、插件已激活 (tests/activate-plugin.php)、php -S 8080 运行中
# 用法: bash tests/integration-test.sh [base-url] [token]

BASE="${1:-http://127.0.0.1:8080/mcp}"
TOKEN="${2:-dev-test-token-123456}"
PASS=0; FAIL=0

# call <name> <json-args> -> 输出 result.text (JSON), isError 时输出 ERROR: 前缀
call() {
    local name="$1"
    local args="$2"
    if [ -z "$args" ]; then args='{}'; fi
    # 输出工具返回的内部 JSON (isError 时加 ERROR: 前缀)
    curl -s -X POST "$BASE" \
        -H "Authorization: Bearer $TOKEN" \
        -H "Content-Type: application/json" \
        -d "{\"jsonrpc\":\"2.0\",\"id\":99,\"method\":\"tools/call\",\"params\":{\"name\":\"$name\",\"arguments\":$args}}" \
    | python3 -c "
import sys, json
d = json.load(sys.stdin)
if 'error' in d:
    print('RPC_ERROR: ' + d['error']['message']); sys.exit()
r = d['result']
text = r['content'][0]['text']
print('ERROR: ' + text if r.get('isError') else text)"
}

check() { # <描述> <实际> <期望包含>
    if echo "$2" | grep -q "$3"; then
        PASS=$((PASS+1)); echo "  ✓ $1"
    else
        FAIL=$((FAIL+1)); echo "  ✗ $1"; echo "    实际: $(echo "$2" | head -c 300)"
    fi
}

check_status() { # <描述> <期望状态码> [curl 参数...]
    local desc="$1" expect="$2"; shift 2
    local code=$(curl -s -o /dev/null -w "%{http_code}" "$@")
    if [ "$code" = "$expect" ]; then PASS=$((PASS+1)); echo "  ✓ $1 ($code)"
    else FAIL=$((FAIL+1)); echo "  ✗ $1 (期望 $expect 实际 $code)"; fi
}

echo "== 安全 =="
check_status "GET /mcp -> 405" 405 "$BASE"
check_status "无 token -> 401" 401 -X POST "$BASE" -d '{}'
check_status "错误 token -> 401" 401 -X POST "$BASE" -H "Authorization: Bearer nope" -d '{}'
R=$(curl -s -X POST "$BASE" -H "Authorization: Bearer nope" -d '{"jsonrpc":"2.0","id":1,"method":"initialize"}')
check "401 响应体带 Unauthorized" "$R" "Unauthorized"

echo "== 协议 =="
R=$(curl -s -X POST "$BASE" -H "Authorization: Bearer $TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"initialize"}')
check "initialize 协议版本" "$R" '2025-03-26'
R=$(curl -s -X POST "$BASE" -H "Authorization: Bearer $TOKEN" -d 'not-json')
check "非法 JSON -> -32700" "$R" '\-32700'
R=$(call unknown_tool '{}')
check "未知工具返回 RPC 错误" "$R" "Unknown tool"
R=$(curl -s -X POST "$BASE" -H "Authorization: Bearer $TOKEN" -d '{"jsonrpc":"2.0","method":"notifications/initialized"}')
if [ -z "$R" ]; then PASS=$((PASS+1)); echo "  ✓ 通知 -> 202 无响应体"
else FAIL=$((FAIL+1)); echo "  ✗ 通知 -> 202 无响应体 (实际: $R)"; fi

echo "== 内容 CRUD 闭环 =="
R=$(call create_post '{"title":"MCP测试文章","text":"hello","markdown":true,"categorySlugs":["测试分类"],"tags":["mcp","测试"]}')
check "create_post 返回 cid" "$R" '"cid"'
CID=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
R=$(call get_post "{\"cid\":$CID}")
check "get_post 读到标题" "$R" 'MCP测试文章'
check "get_post 分类关联" "$R" '测试分类'
check "get_post markdown 前缀已剥" "$R" '"text":"hello"'
R=$(call update_post "{\"cid\":$CID,\"title\":\"MCP测试文章改\",\"status\":\"draft\"}")
check "update_post 返回 updated 字段" "$R" '"updated"'
R=$(call list_posts '{"keyword":"MCP测试"}')
check "list_posts 关键词过滤命中" "$R" 'MCP测试文章改'
R=$(call delete_post "{\"cid\":$CID}")
check "delete_post 无 confirm 被拒" "$R" 'confirm'
R=$(call delete_post "{\"cid\":$CID,\"confirm\":true}")
check "delete_post 带 confirm 成功" "$R" '"deleted"'
R=$(call get_post "{\"cid\":$CID}")
check "已删文章 get_post 报未找到" "$R" '未找到'

echo "== 分类/标签 =="
R=$(call create_category '{"name":"MCP分类","description":"测试"}')
check "create_category 返回 mid" "$R" '"mid"'
MID=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['mid'])")
R=$(call create_post '{"title":"临时挂类文章","categorySlugs":["MCP分类"]}')
CID2=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
R=$(call delete_category "{\"mid\":$MID,\"confirm\":true}")
check "有文章的分类删除被拒" "$R" '仍有'
R=$(call delete_post "{\"cid\":$CID2,\"confirm\":true}")
R=$(call delete_category "{\"mid\":$MID,\"confirm\":true}")
check "空分类删除成功" "$R" '"deleted"'

echo "== 评论 =="
R=$(call list_comments '{}')
check "list_comments 有初始评论" "$R" '欢迎加入'
COID=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['items'][0]['coid'])")
R=$(call reply_comment "{\"coid\":$COID,\"text\":\"MCP回复\"}")
check "reply_comment 返回新 coid" "$R" '"coid"'
R=$(call set_comment_status "{\"coid\":$COID,\"status\":\"spam\"}")
check "set_comment_status 标记垃圾" "$R" '"spam"'

echo "== 附件 =="
PNG="iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
R=$(call upload_attachment "{\"filename\":\"mcp-test.png\",\"contentBase64\":\"$PNG\"}")
check "upload_attachment 返回 URL" "$R" '"url"'
ATT=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
URL=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['url'])")
check_status "附件 URL 可访问" 200 "http://127.0.0.1:8080${URL#http://127.0.0.1:8080}"
R=$(call delete_attachment "{\"cid\":$ATT}")
check "delete_attachment 无 confirm 被拒" "$R" 'confirm'
R=$(call delete_attachment "{\"cid\":$ATT,\"confirm\":true}")
check "delete_attachment 成功" "$R" '"fileDeleted":true'
check_status "附件文件已删除" 404 "http://127.0.0.1:8080${URL#http://127.0.0.1:8080}"

echo "== 注入与越界 =="
R=$(call create_post '{"title":"注入测试","slug":"'"'"' OR 1=1--"}')
check "slug 注入被清洗" "$R" '"cid"'
CID3=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['cid'])")
R=$(call get_post "{\"cid\":$CID3}"); check "注入文章可读" "$R" '注入测试'
call delete_post "{\"cid\":$CID3,\"confirm\":true}" > /dev/null
R=$(call get_post '{"cid":1}'); check "get_post 类型校验 (cid=1 是 post)" "$R" '欢迎使用'
R=$(call get_page '{"cid":1}'); check "get_page 拒绝 post 类型" "$R" '未找到'
R=$(call list_posts '{"pageSize":9999}')
check "pageSize 上限收敛到 100" "$R" '"pageSize":100'

echo
echo "结果: $PASS 通过, $FAIL 失败"
[ "$FAIL" = "0" ]
