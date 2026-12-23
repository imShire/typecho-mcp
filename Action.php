<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * MCP HTTP 入口
 *
 * 路由 /mcp (Helper::addRoute 注册), 由 Typecho 前端控制器分发到本 Widget。
 * 参考 ShireProApi 的做法在构造函数里完成分发, 路由与 action 两种入口都兼容。
 */
class McpServer_Action extends Typecho_Widget implements Widget_Interface_Do
{
    /**
     * 构造并立即分发 (与 ShireProApi 一致的模式)
     *
     * @access public
     * @param mixed $request
     * @param mixed $response
     * @param mixed $params
     * @return void
     */
    public function __construct($request, $response, $params = NULL)
    {
        parent::__construct($request, $response, $params);
        $this->dispatch();
    }

    /**
     * Widget_Interface_Do 要求的入口 (路由模式下不会被调用到)
     *
     * @access public
     * @return void
     */
    public function action()
    {
    }

    /**
     * 请求分发: 鉴权 → 方法检查 → JSON-RPC 处理
     *
     * @access private
     * @return void
     */
    private function dispatch()
    {
        // 只接受 POST (Streamable HTTP 的 JSON-RPC 消息体)
        if ('POST' !== strtoupper($this->request->getServer('REQUEST_METHOD', 'GET'))) {
            $this->send(405, McpServer_Protocol::errorResponse(
                NULL, -32000, 'Method Not Allowed: MCP 端点只接受 POST'));
            return;
        }

        // 请求体硬上限 (防止超大 body 在鉴权前耗尽内存; 上传 10MB 文件 base64 后约 14MB)
        $contentLength = (int)$this->request->getServer('CONTENT_LENGTH', 0);
        if ($contentLength > 16777216) {
            $this->send(413, McpServer_Protocol::errorResponse(
                NULL, -32000, 'Payload Too Large: 请求体超过 16MB 上限'));
            return;
        }

        // 鉴权失败会由 Auth 直接输出 401 并 exit
        McpServer_Auth::requireAuth();

        $rawBody = file_get_contents('php://input');
        $response = McpServer_Protocol::handle($rawBody);

        // 通知类请求: 202 Accepted, 无响应体
        if (NULL === $response) {
            if (!headers_sent()) {
                header('HTTP/1.1 202 Accepted');
                header('Content-Type: application/json; charset=utf-8');
            }
            return;
        }

        $this->send(200, $response);
    }

    /**
     * 输出 JSON 响应
     *
     * @access private
     * @param integer $status HTTP 状态码
     * @param array $body 响应体
     * @return void
     */
    private function send($status, array $body)
    {
        McpServer_Protocol::setHttpStatus($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
    }
}
