<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * McpServer - Typecho MCP 插件
 *
 * 在站点上暴露 MCP (Model Context Protocol) Streamable HTTP 端点 /mcp,
 * 使 MCP 客户端可以通过 JSON-RPC 2.0 管理站点内容。
 *
 * @package McpServer
 * @author Shire
 * @version 1.0.0
 * @link https://ixu.me
 */
class McpServer_Plugin implements Typecho_Plugin_Interface
{
    /** 协议版本 */
    const PROTOCOL_VERSION = '2025-03-26';

    /** 插件版本 */
    const VERSION = '1.0.0';

    /**
     * 激活插件
     *
     * @access public
     * @return void
     * @throws Typecho_Plugin_Exception
     */
    public static function activate()
    {
        Helper::addRoute('mcp', '/mcp', 'McpServer_Action');
    }

    /**
     * 禁用插件
     *
     * @access public
     * @return void
     * @throws Typecho_Plugin_Exception
     */
    public static function deactivate()
    {
        Helper::removeRoute('mcp');
    }

    /**
     * 插件配置面板
     *
     * @access public
     * @param Typecho_Widget_Helper_Form $form 配置面板
     * @return void
     */
    public static function config(Typecho_Widget_Helper_Form $form)
    {
        $token = new Typecho_Widget_Helper_Form_Element_Text(
            'token', NULL, self::randomToken(),
            _t('API Token'),
            _t('MCP 客户端请求时必须携带 Authorization: Bearer &lt;token&gt;。请使用至少 20 位的随机串, 且只通过 HTTPS + 请求头传递 (切勿拼在 URL 上, 会泄露到访问日志)。')
        );
        $token->input->setAttribute('style', 'font-family:monospace;letter-spacing:1px');
        $form->addInput($token);

        // 自动生成 32 位随机 token 的辅助按钮 (crypto.getRandomValues, 均匀映射到 62 字符表)
        $gen = new Typecho_Widget_Helper_Layout('div', array('class' => 'typecho-option'));
        $gen->html('<button type="button" class="btn" id="mcp-gen-token">' . _t('生成随机 Token') . '</button>
<script>
(function () {
    var btn = document.getElementById("mcp-gen-token");
    if (!btn) { return; }
    btn.addEventListener("click", function () {
        var chars = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";
        var buf = new Uint8Array(32);
        (window.crypto || window.msCrypto).getRandomValues(buf);
        var out = "";
        for (var i = 0; i < 32; i++) { out += chars.charAt(buf[i] % chars.length); }
        var input = btn.closest("form").querySelector("input[name=token]");
        if (input) {
            input.value = out;
            input.dispatchEvent(new Event("input", { bubbles: true }));
            input.dispatchEvent(new Event("change", { bubbles: true }));
        }
    });
})();
</script>');
        $form->addItem($gen);

        $maxUpload = new Typecho_Widget_Helper_Form_Element_Text(
            'maxUploadKb', NULL, '10240',
            _t('附件上传大小上限 (KB)'),
            _t('upload_attachment 工具接受的 base64 解码后大小上限, 默认 10240 (10MB)。')
        );
        $maxUpload->input->setAttribute('class', 'w-10');
        $form->addInput($maxUpload->addRule('isInteger', _t('请填写整数')));

        // 当前支持的能力清单 (从 Protocol 注册表动态生成, 与 tools/list 保持同步)
        $tools = McpServer_Protocol::toolList();
        $rows = '';
        foreach ($tools as $tool) {
            $rows .= '<tr><td style="font-family:monospace;white-space:nowrap">'
                . htmlspecialchars($tool['name']) . '</td><td>'
                . htmlspecialchars($tool['description']) . '</td></tr>';
        }
        $info = new Typecho_Widget_Helper_Layout('div', array('class' => 'typecho-option'));
        $info->html('<label class="typecho-label">'
            . _t('当前支持的能力 (%d 个工具)', count($tools)) . '</label>'
            . '<p class="description">' . _t('MCP 端点: <code>POST %s</code>,请求头 <code>Authorization: Bearer &lt;token&gt;</code>', '{站点地址}/mcp') . '</p>'
            . '<table class="typecho-list-table" style="max-width:760px"><thead><tr><th width="180">'
            . _t('工具') . '</th><th>' . _t('说明') . '</th></tr></thead><tbody>'
            . $rows . '</tbody></table>');
        $form->addItem($info);
    }

    /**
     * 个人配置面板
     *
     * @access public
     * @param Typecho_Widget_Helper_Form $form
     * @return void
     */
    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    /**
     * 密码学安全的 32 位随机 token (Typecho_Common::randString 基于 mt_rand, 不能用于凭据)
     *
     * @access private
     * @return string
     */
    private static function randomToken()
    {
        return function_exists('random_bytes')
            ? bin2hex(random_bytes(16))
            : Typecho_Common::randString(32);
    }
}
