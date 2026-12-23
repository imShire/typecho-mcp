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
        // 顶部 Tab 栏: 基本设置 / 能力清单 / 客户端配置
        // (表单项在 DOMContentLoaded 后由脚本按标记分拣进三个面板, 无需滚动长页)
        $tabbar = new Typecho_Widget_Helper_Layout('div', array('class' => 'typecho-option'));
        $tabbar->html('<style>
.mcp-tabs { border-bottom: 1px solid #ddd; margin-bottom: 0; padding: 0; }
.mcp-tabs button {
    display: inline-block; padding: 8px 18px; margin: 0 4px -1px 0;
    border: 1px solid transparent; border-bottom: none; background: #f6f6f3;
    cursor: pointer; font-size: 13px; color: #666; border-radius: 3px 3px 0 0;
}
.mcp-tabs button.active { background: #fff; border-color: #ddd; color: #333; font-weight: bold; }
.mcp-tab-panel { padding-top: 12px; }
</style>
<div class="mcp-tabs" id="mcp-tabbar">
    <button type="button" class="active" data-mcp-panel="basic">' . _t('基本设置') . '</button>
    <button type="button" data-mcp-panel="tools">' . _t('能力清单') . '</button>
    <button type="button" data-mcp-panel="client">' . _t('客户端配置') . '</button>
</div>
<script>
document.addEventListener("DOMContentLoaded", function () {
    var bar = document.getElementById("mcp-tabbar");
    if (!bar) { return; }
    var form = bar.closest("form");
    if (!form) { return; }

    // 按内容把表单项分拣进三个面板
    var buckets = { basic: [], tools: [], client: [] };
    Array.prototype.forEach.call(form.children, function (el) {
        if (el === bar || el.id === "mcp-tabbar") { return; }
        if (el.querySelector && el.querySelector("[data-mcp-role=capabilities]")) {
            buckets.tools.push(el);
        } else if (el.querySelector && el.querySelector("[data-mcp-role=clientcopy]")) {
            buckets.client.push(el);
        } else if (el.querySelector && (el.querySelector("input[name=token]")
                || el.querySelector("input[name=maxUploadKb]")
                || el.querySelector("#mcp-gen-token"))) {
            buckets.basic.push(el);
        }
    });

    // 建面板容器并搬入对应元素 (保持先后顺序)
    // 注意: tabbar 本身包在一层 .typecho-option 容器里, 面板要插到那层容器之后
    var anchor = bar.parentElement;
    var panels = {};
    ["basic", "tools", "client"].forEach(function (key) {
        var panel = document.createElement("div");
        panel.className = "mcp-tab-panel";
        panel.setAttribute("data-mcp-panel-body", key);
        buckets[key].forEach(function (el) { panel.appendChild(el); });
        form.insertBefore(panel, anchor.nextSibling);
        panels[key] = panel;
    });

    function activate(key) {
        Array.prototype.forEach.call(bar.querySelectorAll("button"), function (b) {
            b.classList.toggle("active", b.getAttribute("data-mcp-panel") === key);
        });
        Object.keys(panels).forEach(function (k) {
            panels[k].style.display = (k === key) ? "" : "none";
        });
        try { sessionStorage.setItem("mcp-active-tab", key); } catch (e) {}
    }
    bar.addEventListener("click", function (ev) {
        var btn = ev.target.closest ? ev.target.closest("button[data-mcp-panel]") : null;
        if (btn) { activate(btn.getAttribute("data-mcp-panel")); }
    });

    var saved = "basic";
    try { saved = sessionStorage.getItem("mcp-active-tab") || "basic"; } catch (e) {}
    activate(panels[saved] ? saved : "basic");
});
</script>');
        $form->addItem($tabbar);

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
        $info->html('<div data-mcp-role="capabilities"><label class="typecho-label">'
            . _t('当前支持的能力 (%d 个工具)', count($tools)) . '</label>'
            . '<p class="description">' . _t('MCP 端点: <code>POST %s</code>,请求头 <code>Authorization: Bearer &lt;token&gt;</code>', '{站点地址}/mcp') . '</p>'
            . '<table class="typecho-list-table" style="max-width:760px"><thead><tr><th width="180">'
            . _t('工具') . '</th><th>' . _t('说明') . '</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>');
        $form->addItem($info);

        // MCP 客户端快捷配置 (基于已保存的站点地址与 token 生成, 一键复制)
        $db = Typecho_Db::get();
        $cfgRow = $db->fetchRow($db->select('value')->from('table.options')
            ->where('name = ?', 'plugin:McpServer'));
        $saved = array();
        if ($cfgRow) {
            $saved = json_decode($cfgRow['value'], true);
            if (!is_array($saved)) {
                $saved = @unserialize($cfgRow['value']);
            }
            if (!is_array($saved)) {
                $saved = array();
            }
        }
        $savedToken = isset($saved['token']) ? (string)$saved['token'] : '';
        $siteRow = $db->fetchRow($db->select('value')->from('table.options')
            ->where('name = ?', 'siteUrl')->where('user = ?', 0));
        $endpoint = '';
        if ($siteRow && '' !== trim($siteRow['value'])) {
            $endpoint = rtrim(trim($siteRow['value']), '/') . '/mcp';
        }
        $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $ccJson = json_encode(array(
            'mcpServers' => array('typecho' => array(
                'type' => 'http',
                'url' => $endpoint,
                'headers' => array('Authorization' => 'Bearer ' . $savedToken),
            )),
        ), $jsonFlags);

        $copy = new Typecho_Widget_Helper_Layout('div', array('class' => 'typecho-option'));
        $copy->html('<div data-mcp-role="clientcopy"><label class="typecho-label">' . _t('MCP 客户端快捷配置') . '</label>'
            . ('' === $savedToken
                ? '<p class="description" style="color:#c0494c">' . _t('尚未保存 token, 请先设置并保存, 下方配置才会包含有效凭据。') . '</p>'
                : '')
            . '<p style="margin:6px 0 4px"><strong>' . _t('Claude Code') . '</strong> <code>~/.claude.json</code></p>'
            . '<pre id="mcp-cc-config" style="background:#f6f6f3;border:1px solid #ddd;padding:8px;max-width:760px;overflow:auto;font-size:12px">'
            . htmlspecialchars($ccJson) . '</pre>'
            . '<p><button type="button" class="btn" data-copy-target="mcp-cc-config">' . _t('复制配置') . '</button></p>'
            . '<script>
(function () {
    function copyText(text, btn) {
        var done = function () {
            var old = btn.textContent;
            btn.textContent = "' . _t('已复制 ✓') . '";
            setTimeout(function () { btn.textContent = old; }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () { legacy(); });
        } else { legacy(); }
        function legacy() {
            var ta = document.createElement("textarea");
            ta.value = text;
            ta.style.position = "fixed";
            ta.style.opacity = "0";
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand("copy"); done(); } catch (e) {}
            document.body.removeChild(ta);
        }
    }
    Array.prototype.forEach.call(document.querySelectorAll("[data-copy-target]"), function (btn) {
        btn.addEventListener("click", function () {
            var target = document.getElementById(btn.getAttribute("data-copy-target"));
            if (target) { copyText(target.textContent, btn); }
        });
    });
})();
</script></div>');
        $form->addItem($copy);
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
