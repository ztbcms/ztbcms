<?php

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int    $severity 错误级别
     * @param string $message  错误信息
     * @param string $file     错误文件
     * @param int    $line     错误行号
     * @return bool
     */
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   失败说明
 * @return void
 */
function assertViewTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 提取视图文件中的 <script> 块内容并将 ThinkPHP 模板标签替换为占位 URL 字符串
 *
 * @param string $viewContent 视图源码
 * @return string
 */
function extractViewScriptForNode(string $viewContent): string
{
    assertViewTrue(
        preg_match('/<script>(.*?)<\/script>/s', $viewContent, $matches) === 1,
        '视图必须包含 <script> 代码块'
    );
    $script = $matches[1];
    // 将 {:api_url('/downloader/...')} 替换为真实路径字面量供 JS 沙箱直接执行
    $script = preg_replace('/\{:api_url\((["\'])(.*?)\1\)\}/', '$2', $script);
    return (string) $script;
}

$exitCode = 0;

try {
    $viewDir = dirname(__DIR__) . '/app/downloader/view';
    $logView = (string) file_get_contents($viewDir . '/log/index.php');
    $panelView = (string) file_get_contents($viewDir . '/panel/index.php');
    $configView = (string) file_get_contents($viewDir . '/config/index.php');

    // -------------------------------------------------------------------------
    // 1. log/index.php 模板结构与字段一致性校验
    // -------------------------------------------------------------------------
    assertViewTrue(strpos($logView, 'v-model="listQuery.downloader_state"') !== false, 'log/index.php tabs 必须绑定 listQuery.downloader_state');
    assertViewTrue(strpos($logView, 'downloader_status') === false, 'log/index.php 不得残留错误字段名 downloader_status');
    assertViewTrue(strpos($logView, "downloader_state: '0'") !== false, 'log/index.php data.listQuery 必须定义 downloader_state');
    assertViewTrue(strpos($logView, 'that.listQuery.page = 1') !== false, 'log/index.php doSearch 必须重置 listQuery.page = 1');
    assertViewTrue(strpos($logView, 'that.page = 1') === false, 'log/index.php doSearch 不得再错误重置 that.page = 1');
    assertViewTrue(strpos($logView, ':page-size="10"') === false, 'log/index.php 分页组件不得重复绑定 :page-size="10"');
    assertViewTrue(strpos($logView, ':page-size.sync="listQuery.limit"') !== false, 'log/index.php 分页组件必须绑定 :page-size.sync="listQuery.limit"');
    assertViewTrue(strpos($logView, '@size-change="handleSizeChange"') !== false, 'log/index.php 分页组件必须监听 @size-change');
    assertViewTrue(strpos($logView, 'res.data.current_page') !== false, 'log/index.php 必须读取 res.data.current_page');
    assertViewTrue(strpos($logView, 'res.data.page;') === false, 'log/index.php 不得再读取不存在的 res.data.page');

    // -------------------------------------------------------------------------
    // 2. panel/index.php 失败重试路由、分页绑定与轮询清理校验
    // -------------------------------------------------------------------------
    assertViewTrue(strpos($panelView, 'v-if="props.row.downloader_state != 30"') === false, 'panel/index.php 不得对所有非 30 状态统一调用立即执行');
    assertViewTrue(strpos($panelView, 'v-if="props.row.downloader_state == 10"') !== false, 'panel/index.php 仅状态 10 显示立即执行按钮');
    assertViewTrue(strpos($panelView, 'v-if="props.row.downloader_state == 40"') !== false, 'panel/index.php 状态 40 必须显示重新下载按钮');
    assertViewTrue(strpos($panelView, "hasPermission('downloader', 'Panel', 'retry')") !== false, 'panel/index.php 状态 40 按钮必须校验 Panel/retry 权限');
    assertViewTrue(strpos($panelView, '/downloader/Panel/retry') !== false, 'panel/index.php 状态 40 必须调用 /downloader/Panel/retry');
    assertViewTrue(strpos($panelView, ':page-count="totalCount"') === false, 'panel/index.php 不得把 totalCount 错传给 :page-count');
    assertViewTrue(strpos($panelView, ':total="totalCount"') !== false, 'panel/index.php 分页必须绑定 :total="totalCount"');
    assertViewTrue(strpos($panelView, 'beforeDestroy') !== false, 'panel/index.php 必须在 beforeDestroy 清理定时器');
    assertViewTrue(strpos($panelView, 'clearInterval(') !== false, 'panel/index.php 必须调用 clearInterval 清理轮询定时器');

    // -------------------------------------------------------------------------
    // 3. config/index.php 表单校验 prop 绑定校验
    // -------------------------------------------------------------------------
    assertViewTrue(
        preg_match('/label="任务超时时间（秒）"\s+prop="downloader_timeout"/', $configView) === 1,
        'config/index.php 超时时间表单项必须绑定 prop="downloader_timeout"'
    );
    assertViewTrue(
        preg_match('/label="任务超时时间（秒）"\s+prop="downloader_retry_num"/', $configView) === 0,
        'config/index.php 超时时间表单项不得再错绑 prop="downloader_retry_num"'
    );
    assertViewTrue(strpos($configView, 'downloader_timeout: [{') !== false, 'config/index.php 必须配置 downloader_timeout 校验规则');

    // -------------------------------------------------------------------------
    // 4. 若本机存在 Node.js，实际在 JS 沙箱中执行三个视图脚本验证运行时交互行为
    // -------------------------------------------------------------------------
    $nodeBin = trim((string) @shell_exec('which node 2>/dev/null'));
    if ($nodeBin !== '' && is_executable($nodeBin)) {
        $logJs = extractViewScriptForNode($logView);
        $panelJs = extractViewScriptForNode($panelView);
        $configJs = extractViewScriptForNode($configView);

        $harness = <<<'JS'
const assert = require('assert');
const vm = require('vm');

function mountVueScript(scriptSource) {
    let capturedInstance = null;
    let nextTimerId = 1;
    const intervals = new Map();
    const clearedIds = [];
    const httpGetCalls = [];
    const httpPostCalls = [];
    const layerMsgs = [];
    let nextGetResponse = null;
    let nextPostResponse = null;

    function Vue(opts) {
        const dataObj = typeof opts.data === 'function' ? opts.data.call(this) : JSON.parse(JSON.stringify(opts.data || {}));
        Object.assign(this, dataObj);
        this.$refs = { elForm: { validate: (cb) => cb(true) } };
        this.httpGet = (url, data, cb) => {
            httpGetCalls.push({ url, data: JSON.parse(JSON.stringify(data)) });
            if (nextGetResponse) {
                cb(typeof nextGetResponse === 'function' ? nextGetResponse(url, data) : nextGetResponse);
            }
        };
        this.httpPost = (url, data, cb) => {
            httpPostCalls.push({ url, data: JSON.parse(JSON.stringify(data)) });
            if (nextPostResponse) {
                cb(typeof nextPostResponse === 'function' ? nextPostResponse(url, data) : nextPostResponse);
            }
        };
        const methods = opts.methods || {};
        for (const k of Object.keys(methods)) {
            this[k] = methods[k].bind(this);
        }
        this._beforeDestroy = opts.beforeDestroy ? opts.beforeDestroy.bind(this) : null;
        capturedInstance = this;
        if (opts.created) opts.created.call(this);
        if (opts.mounted) opts.mounted.call(this);
    }

    const readyCallbacks = [];
    const $ = (arg) => {
        if (typeof arg === 'function') {
            readyCallbacks.push(arg);
            return;
        }
        return { ready: (fn) => readyCallbacks.push(fn) };
    };

    const sandbox = {
        window: {},
        document: {},
        $,
        Vue,
        layer: {
            msg: (m) => layerMsgs.push(m),
            confirm: (_msg, _opt, cb) => cb(),
        },
        setInterval: (fn, ms) => {
            const id = nextTimerId++;
            intervals.set(id, { fn, ms });
            return id;
        },
        clearInterval: (id) => {
            clearedIds.push(id);
            intervals.delete(id);
        },
        Number,
        String,
        parseInt,
        Error,
        RegExp,
    };

    vm.runInNewContext(scriptSource, sandbox);
    for (const cb of readyCallbacks) cb();

    return {
        vm: capturedInstance,
        intervals,
        clearedIds,
        httpGetCalls,
        httpPostCalls,
        layerMsgs,
        setNextGet: (r) => { nextGetResponse = r; },
        setNextPost: (r) => { nextPostResponse = r; },
    };
}

const payload = JSON.parse(process.argv[1]);

// 1) log/index.php 运行时行为测试
{
    const ctx = mountVueScript(payload.logJs);
    assert.strictEqual(ctx.vm.listQuery.downloader_state, '0');
    assert.strictEqual(ctx.httpGetCalls.length, 1);
    assert.strictEqual(ctx.httpGetCalls[0].data.downloader_state, '0');
    assert.strictEqual(ctx.httpGetCalls[0].data._action, 'list');
    assert.strictEqual(ctx.vm.listQuery._action, undefined, 'getList 不应污染响应式 listQuery._action');

    ctx.vm.listQuery.page = 3;
    ctx.vm.listQuery.downloader_state = '40';
    ctx.setNextGet({
        status: true,
        data: { data: [{ downloader_id: 9 }], total: 42, current_page: 1, per_page: 20, last_page: 3 },
    });
    ctx.vm.doSearch();
    assert.strictEqual(ctx.vm.listQuery.page, 1, 'doSearch 必须重置 listQuery.page 为 1');
    assert.strictEqual(ctx.httpGetCalls[1].data.page, 1);
    assert.strictEqual(ctx.httpGetCalls[1].data.downloader_state, '40');
    assert.strictEqual(ctx.vm.total, 42);
    assert.strictEqual(ctx.vm.page_count, 3);

    ctx.vm.listQuery.page = 2;
    ctx.setNextGet({
        status: true,
        data: { data: [], total: 42, current_page: 1, per_page: 50, last_page: 1 },
    });
    ctx.vm.handleSizeChange(50);
    assert.strictEqual(ctx.vm.listQuery.limit, 50);
    assert.strictEqual(ctx.vm.listQuery.page, 1);
    assert.strictEqual(ctx.httpGetCalls[2].data.limit, 50);
}

// 2) panel/index.php 运行时行为测试（无空轮询、失败走 retry、删除清理 ID、beforeDestroy 清理定时器）
{
    const ctx = mountVueScript(payload.panelJs);
    assert.strictEqual(ctx.httpGetCalls.length, 0, '初始 downloader_ids 为空时不得发起无意义 GET 请求');
    assert.strictEqual(ctx.intervals.size, 1, 'mounted 应注册轮询定时器');
    const [timerId, timerEntry] = Array.from(ctx.intervals.entries())[0];

    // 触发定时回调时 downloader_ids 为空 -> 不得空轮询
    timerEntry.fn();
    assert.strictEqual(ctx.httpGetCalls.length, 0, 'downloader_ids 为空时定时回调不得空轮询');

    // 提交新任务 -> 加入 downloader_ids 并刷新列表
    ctx.vm.url = 'https://example.com/a.mp4';
    ctx.setNextPost({ status: true, data: { downloader_id: 101 }, msg: 'ok' });
    ctx.setNextGet({
        status: true,
        data: { data: [{ downloader_id: 101, downloader_state: 20 }], total: 1, current_page: 1, per_page: 10, last_page: 1 },
    });
    ctx.vm.createDownloaderTask();
    assert.deepStrictEqual(Array.from(ctx.vm.downloader_ids), [101]);
    assert.strictEqual(ctx.httpGetCalls.length, 1);

    // 列表含状态 20（下载中）-> 定时回调正常轮询，返回终态 40（失败）
    ctx.setNextGet({
        status: true,
        data: { data: [{ downloader_id: 101, downloader_state: 40 }], total: 1, current_page: 1, per_page: 10, last_page: 1 },
    });
    timerEntry.fn();
    assert.strictEqual(ctx.httpGetCalls.length, 2, '存在下载中任务时定时回调应轮询');

    // 全部进入终态 40 -> 定时回调不再无意义轮询
    timerEntry.fn();
    assert.strictEqual(ctx.httpGetCalls.length, 2, '所有任务进入终态后不得继续空轮询');

    // 状态 40 点击重新下载 -> 调用 /downloader/Panel/retry；若首次列表刷新失败，后续轮询仍可自动恢复
    ctx.setNextPost({ status: true, msg: '下载任务已重启' });
    ctx.setNextGet({ status: false, msg: '临时网络错误' });
    ctx.vm.retryDownloaderTask(101);
    const retryCall = ctx.httpPostCalls[ctx.httpPostCalls.length - 1];
    assert.strictEqual(retryCall.url, '/downloader/Panel/retry');
    assert.deepStrictEqual(retryCall.data, { downloader_id: 101 });
    assert.strictEqual(ctx.httpGetCalls.length, 3);
    assert.strictEqual(ctx.vm.hasPendingTasks(), true, '重试后首次列表刷新失败时应保持待刷新状态以便轮询恢复');

    ctx.setNextGet({
        status: true,
        data: { data: [{ downloader_id: 101, downloader_state: 10 }], total: 1, current_page: 1, per_page: 10, last_page: 1 },
    });
    timerEntry.fn();
    assert.strictEqual(ctx.httpGetCalls.length, 4, '下一轮定时回调应自动恢复拉取最新状态');

    // 删除任务 -> 从 downloader_ids 中清理，不发多余请求
    ctx.setNextPost({ status: true, msg: '操作成功' });
    ctx.vm.deleteDownloaderTask(101);
    assert.deepStrictEqual(Array.from(ctx.vm.downloader_ids), []);
    assert.deepStrictEqual(Array.from(ctx.vm.lists), []);

    // 组件销毁 -> 清理定时器防泄漏
    assert.ok(ctx.vm._beforeDestroy, '必须定义 beforeDestroy 生命周期钩子');
    ctx.vm._beforeDestroy();
    assert.deepStrictEqual(ctx.clearedIds, [timerId], 'beforeDestroy 必须 clearInterval 对应定时器');
    assert.strictEqual(ctx.intervals.size, 0);
}

// 3) config/index.php 运行时表单校验规则测试
{
    const ctx = mountVueScript(payload.configJs);
    const runRule = (ruleList, val) => {
        let err = null;
        ruleList[0].validator({}, val, (e) => { err = e || null; });
        return err;
    };

    assert.ok(runRule(ctx.vm.rules.downloader_timeout, '') instanceof Error, '超时时间为空应校验失败');
    assert.ok(runRule(ctx.vm.rules.downloader_timeout, '0') instanceof Error, '超时时间为 0 应校验失败');
    assert.ok(runRule(ctx.vm.rules.downloader_timeout, '030') instanceof Error, '含前导零的超时时间 030 应校验失败以与后端一致');
    assert.ok(runRule(ctx.vm.rules.downloader_timeout, '86401') instanceof Error, '超时时间超 86400 应校验失败');
    assert.strictEqual(runRule(ctx.vm.rules.downloader_timeout, '300'), null, '合法超时时间 300 应校验通过');

    ctx.vm.formData.downloader_retry_switch = '0';
    assert.strictEqual(runRule(ctx.vm.rules.downloader_retry_num, ''), null, '关闭重试时重试次数允许为空');
    assert.strictEqual(runRule(ctx.vm.rules.downloader_retry_num, '0'), null, '关闭重试时重试次数允许为 0');
    assert.ok(runRule(ctx.vm.rules.downloader_retry_num, '00') instanceof Error, '关闭重试时含前导零 00 应校验失败以与后端一致');

    ctx.vm.formData.downloader_retry_switch = '1';
    assert.ok(runRule(ctx.vm.rules.downloader_retry_num, '0') instanceof Error, '开启重试时重试次数为 0 应校验失败');
    assert.ok(runRule(ctx.vm.rules.downloader_retry_num, '03') instanceof Error, '开启重试时含前导零 03 应校验失败以与后端一致');
    assert.ok(runRule(ctx.vm.rules.downloader_retry_num, '101') instanceof Error, '开启重试时重试次数超 100 应校验失败');
    assert.strictEqual(runRule(ctx.vm.rules.downloader_retry_num, '3'), null, '开启重试时重试次数 3 应校验通过');
}

console.log('NODE_VIEW_BEHAVIOR_PASSED');
JS;

        $payloadJson = json_encode([
            'logJs'    => $logJs,
            'panelJs'  => $panelJs,
            'configJs' => $configJs,
        ], JSON_UNESCAPED_UNICODE);

        $cmd = escapeshellarg($nodeBin) . ' -e ' . escapeshellarg($harness) . ' ' . escapeshellarg((string) $payloadJson) . ' 2>&1';
        $output = [];
        $nodeExit = 0;
        exec($cmd, $output, $nodeExit);
        $joined = implode("\n", $output);
        assertViewTrue(
            $nodeExit === 0 && strpos($joined, 'NODE_VIEW_BEHAVIOR_PASSED') !== false,
            'Node.js 视图运行时行为测试失败: ' . $joined
        );
    } else {
        echo "SKIPPED: 未检测到可用 node，跳过 JS 运行时沙箱交互验证\n";
    }

    echo "ALL TESTS PASSED: downloader_frontend_views_test\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
}

exit($exitCode);
