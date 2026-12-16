<div id="app" v-cloak>
    <el-card>
        <el-form style="width: 800px" ref="form" label-width="140px">

            <el-form-item label="启用状态">
                <template v-if="cron_config.enable_cron == 1">
                    <span style="color: green">启用中 </span>
                    <?php if (\app\admin\service\AdminUserService::getInstance()->hasPermission('admin', 'cron.dashboard', 'setCronEnable')){ ?>
                    <el-button type="danger" size="mini" @click="toSetCronEnable(0)">停用</el-button>
                    <?php } ?>
                </template>
                <template v-else>
                    <span style="color: red">停用中 </span>
                    <?php if (\app\admin\service\AdminUserService::getInstance()->hasPermission('admin', 'cron.dashboard', 'setCronEnable')){ ?>
                    <el-button type="success" size="mini" @click="toSetCronEnable(1)">启用</el-button>
                    <?php } ?>
                </template>
                <p style="margin: 0;font-size: 12px;color: grey"><span style="color: red;">*</span> 停用计划任务是平滑进行。需要等待该轮的任务调度执行完成后，再完全停止。</p>
            </el-form-item>

            <el-form-item label="密钥">
                <el-input v-model="cron_config.secret_key">
                    <?php if (\app\admin\service\AdminUserService::getInstance()->hasPermission('admin', 'cron.dashboard', 'setCronSecretKey')){ ?>
                    <el-button slot="append" @click="toSetSecretKey">更新</el-button>
                    <?php } ?>
                </el-input>
            </el-form-item>

            <el-form-item label="HTTP启动入口">
                <template v-if="cron_entry_url">
                    <a :href="cron_entry_url" target="_blank">{{cron_entry_url}}</a>
                </template>
                <template v-else>
                    <span style="color: #E6A23C">未配置有效密钥，HTTP 调度入口已禁用</span>
                </template>
                <p style="margin: 0;font-size: 12px;color: grey">* 接入方式请参考<a href="http://ztbcms.com/module/cron/" target="_blank">计划任务文档</a></p>
            </el-form-item>
            <el-form-item label="命令方式启动">
                <p style="margin: 0;font-size: 12px;color: grey">建议以命令行模式运行</p>
                <p style="margin: 0;font-size: 12px;color: grey">1）启动计划任务调度 ： php think cron:run --progress 1</p>
                <p style="margin: 0;font-size: 12px;color: grey">2）执行指定任务 ： php think cron:exec --id 1   (执行ID为1的任务)</p>
                <p style="margin: 0;font-size: 12px;color: grey">3）执行指定任务 ： php think cron:exec --class "app\common\cronscript\DeleteCronLogScript"</p>
                <p style="margin: 0;font-size: 12px;color: grey">4）计划任务清理 ： php think cron:clean</p>
            </el-form-item>

            <el-form-item label="正在执行数量">
                <strong>{{cron_status.current_exec_amount}}</strong>
            </el-form-item>
            <el-form-item label="当前执行任务">
                <div v-for="cron in cron_status.current_exec_cron" :key="cron.cron_id">
                    <strong>{{cron.subject}}({{cron.cron_file}})</strong>
                </div>
                <strong v-if="cron_status.current_exec_cron.length == 0">暂无</strong>
            </el-form-item>
            <el-form-item>
                <el-button type="primary" @click="getStatus">获取最新状态</el-button>
            </el-form-item>
        </el-form>
    </el-card>
</div>
<script>
    $(function () {
        new Vue({
            el: "#app",
            data: {
                form: {},
                items: [],
                cron_config: {
                    enable_cron: 0,
                    secret_key: ''
                },
                cron_status: {
                    current_exec_amount: 0,
                    current_exec_cron: [],
                },
                cron_entry_url: '',
            },
            mounted: function () {
                this.getStatus();
            },
            methods: {
                getStatus: function () {
                    var that = this;
                    var data = {
                        '_action': 'getCronStatus'
                    };
                    $.ajax({
                        url: "{:api_url('/admin/cron.dashboard/index')}",
                        data: data,
                        dataType: 'json',
                        type: 'get',
                        success: function (res) {
                            var data = res.data;
                            that.cron_config = data.cron_config;
                            that.cron_status = data.cron_status;
                            that.cron_entry_url = data.cron_entry_url
                        }
                    })
                },
                toSetCronEnable: function (value) {
                    var that = this;
                    layer.confirm('修改密钥将会影响计划任务运行，请在用户流量少的情况下进行操作。确认要操作？', {title: '提示'}, function () {
                        that.setCronEnable(value);
                    }, function () {

                    })
                },
                setCronEnable: function (value) {
                    var that = this;
                    var data = {
                        enable: value
                    };
                    $.ajax({
                        url: "{:api_url('/admin/cron.dashboard/setCronEnable')}",
                        data: data,
                        dataType: 'json',
                        type: 'post',
                        success: function (res) {
                            layer.msg(res.msg);
                            setTimeout(function () {
                                that.getStatus()
                            }, 1000)
                        }
                    })
                },
                toSetSecretKey: function () {
                    var that = this;
                    layer.confirm('修改密钥将会影响计划任务运行，请在用户流量少的情况下进行操作。确认要操作？', {title: '提示'}, function () {
                        that.setSecretKey()
                    }, function () {

                    })
                },
                setSecretKey: function () {
                    var that = this;
                    var data = {
                        secret_key: that.cron_config.secret_key
                    };
                    $.ajax({
                        url: "{:api_url('/admin/cron.dashboard/setCronSecretKey')}",
                        data: data,
                        dataType: 'json',
                        type: 'post',
                        success: function (res) {
                            layer.msg(res.msg);
                            setTimeout(function () {
                                that.getStatus()
                            }, 1000)
                        }
                    })
                }
            }
        });
    })
</script>

<style>
    a {
        color: #337ab7;
        text-decoration: none;
    }
</style>