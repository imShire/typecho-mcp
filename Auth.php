<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * MCP 端点鉴权: 固定 Bearer Token
 *
 * Token 存于插件配置 (options 表 name = 'plugin:McpServer'),
 * 这里直接读库, 避免依赖 Widget 会话上下文, 同时用 hash_equals 做常量时间比较。
 */
class McpServer_Auth
{
    /** 未授权错误码 */
    const ERR_UNAUTHORIZED = -32001;

    /**
     * 校验当前请求, 失败直接输出 JSON-RPC 401 响应并结束脚本
     *
     * @access public
     * @return void
     */
    public static function requireAuth()
    {
        $token = self::configuredToken();
        $presented = self::bearerToken();

        $valid = !empty($token) && !empty($presented) && hash_equals($token, $presented);

        if (!$valid) {
            $body = array(
                'jsonrpc' => '2.0',
                'id' => NULL,
                'error' => array(
                    'code' => self::ERR_UNAUTHORIZED,
                    'message' => 'Unauthorized: 缺少或无效的 Bearer token'
                )
            );
            McpServer_Protocol::setHttpStatus(401);
            if (!headers_sent()) {
                header('WWW-Authenticate: Bearer realm="mcp"');
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode($body, JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * 从插件配置读取 token
     *
     * @access private
     * @return string
     */
    private static function configuredToken()
    {
        static $cache = NULL;
        if (NULL !== $cache) {
            return $cache;
        }

        $cache = '';
        $db = Typecho_Db::get();
        $row = $db->fetchRow($db->select('value')->from('table.options')
            ->where('name = ?', 'plugin:McpServer'));

        if (!empty($row)) {
            $config = json_decode($row['value'], true);
            if (!is_array($config)) {
                // Typecho 1.2 及更早版本使用 PHP serialize
                $config = @unserialize($row['value']);
            }
            if (is_array($config) && !empty($config['token'])) {
                $cache = (string)$config['token'];
            }
        }
        return $cache;
    }

    /**
     * 提取请求中的 Bearer token
     *
     * @access private
     * @return string
     */
    private static function bearerToken()
    {
        if (isset($_SERVER['HTTP_AUTHORIZATION'])
            && preg_match('/^Bearer\s+(.+)$/i', trim($_SERVER['HTTP_AUTHORIZATION']), $m)) {
            return trim($m[1]);
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
            && preg_match('/^Bearer\s+(.+)$/i', trim($_SERVER['REDIRECT_HTTP_AUTHORIZATION']), $m)) {
            return trim($m[1]);
        }
        // 注意: 不接受 ?access_token= query 传参 (token 会进访问日志/浏览器历史, OWASP 反模式)
        return '';
    }
}
