<div id="app" style="padding: 8px;" v-cloak>
    <el-card>

        <div slot="header" class="clearfix">
            <span>下载配置</span>
        </div>

        <el-col :sm="24" :md="18">
            <el-form ref="elForm"
                     :model="formData"
                     :rules="rules" size="medium"
                     label-width="180px"
                     style="margin-top: 6px">
                <el-form-item label="访问域名" prop="downloader_domain">
                    <el-input type="text" v-model="formData.downloader_domain" placeholder="" clearable :style="{width: '100%'}">
                    </el-input>
                    <small>* 填写示例：http://ztbcms.com 请勿以 / 结尾</small>
                </el-form-item>
                <el-form-item label="任务超时时间（秒）" prop="downloader_timeout">
                    <el-input type="number" v-model="formData.downloader_timeout" placeholder="" clearable :style="{width: '100%'}">
                    </el-input>
                    <small>* 执行超过X秒视为执行失败</small>
                </el-form-item>

                <el-form-item label="任务失败时" prop="downloader_retry_switch">
                    <el-radio-group v-model="formData.downloader_retry_switch" size="medium">
                        <el-radio v-for="(item, index) in downloaderRetrySwitchOptions" :key="index"
                                  :label="item.value"
                                  :disabled="item.disabled">
                            {{item.label}}
                        </el-radio>
                    </el-radio-group>
                </el-form-item>

                <el-form-item label="重试的次数" prop="downloader_retry_num">
                    <el-input :disabled="formData.downloader_retry_switch == '0'" type="number" v-model="formData.downloader_retry_num" placeholder="请输入需要重启的次数" clearable :style="{width: '100%'}">
                    </el-input>
                </el-form-item>


                <?php if (\app\admin\service\AdminUserService::getInstance()->hasPermission('downloader', 'Config', 'save')){ ?>
                <el-form-item size="large">
                    <el-button type="primary" @click="submitForm">保存</el-button>
                </el-form-item>
                <?php } ?>
            </el-form>

        </el-col>
    </el-card>
</div>

<script>
    $(document).ready(function () {
        new Vue({
            el: '#app',
            components: {},
            props: [],
            data: function() {
                var that = this;
                var validateTimeout = function(rule, value, callback) {
                    var trimmed = String(value === null || value === undefined ? '' : value).trim();
                    if (!/^(0|[1-9]\d*)$/.test(trimmed)) {
                        callback(new Error('请输入 1-86400 的整数超时时间'));
                        return;
                    }
                    var num = parseInt(trimmed, 10);
                    if (num < 1 || num > 86400) {
                        callback(new Error('任务超时时间需在 1-86400 秒之间'));
                        return;
                    }
                    callback();
                };
                var validateRetryNum = function(rule, value, callback) {
                    var isRetryEnabled = String(that.formData.downloader_retry_switch) === '1';
                    var trimmed = String(value === null || value === undefined ? '' : value).trim();
                    if (!isRetryEnabled && trimmed === '') {
                        callback();
                        return;
                    }
                    if (!/^(0|[1-9]\d*)$/.test(trimmed)) {
                        callback(new Error(isRetryEnabled ? '请输入 1-100 的整数重试次数' : '请输入 0-100 的整数重试次数'));
                        return;
                    }
                    var num = parseInt(trimmed, 10);
                    var minVal = isRetryEnabled ? 1 : 0;
                    if (num < minVal || num > 100) {
                        callback(new Error('重试次数需在 ' + minVal + '-100 之间'));
                        return;
                    }
                    callback();
                };
                return {
                    request_url: "{:api_url('/downloader/Config/index')}",
                    formData: {
                        downloader_retry_switch: "",
                        downloader_retry_num: "",
                        downloader_timeout: "",
                        downloader_domain: "",
                    },
                    rules: {
                        downloader_timeout: [{
                            required: true,
                            validator: validateTimeout,
                            trigger: 'blur'
                        }],
                        downloader_retry_switch: [{
                            required: true,
                            message: '请输入任务启动失败是否重启',
                            trigger: 'change'
                        }],
                        downloader_retry_num: [{
                            validator: validateRetryNum,
                            trigger: 'blur'
                        }],
                    },
                    downloaderRetrySwitchOptions: [{
                        "label": "重试",
                        "value": '1'
                    }, {
                        "label": "不重试",
                        "value": '0'
                    }]
                }
            },
            computed: {},
            watch: {},
            created: function() {
            },
            mounted: function() {
                this.getDetail()
            },
            methods: {
                submitForm: function() {
                    var that = this
                    this.$refs['elForm'].validate(function(valid){
                        if (!valid) return
                        that.httpPost("{:api_url('/downloader/Config/save')}", that.formData, function(res){
                            layer.msg(res.msg)
                        })
                    })
                },
                // 获取详情
                getDetail: function() {
                    var that = this
                    var formData = {}
                    formData['_action'] = 'getDetail'
                    that.httpGet(that.request_url, formData, function(res){
                        if (res.status && res.data) {
                            that.formData = {
                                downloader_retry_switch: String(res.data.downloader_retry_switch !== undefined && res.data.downloader_retry_switch !== null ? res.data.downloader_retry_switch : ''),
                                downloader_retry_num: String(res.data.downloader_retry_num !== undefined && res.data.downloader_retry_num !== null ? res.data.downloader_retry_num : ''),
                                downloader_timeout: String(res.data.downloader_timeout !== undefined && res.data.downloader_timeout !== null ? res.data.downloader_timeout : ''),
                                downloader_domain: String(res.data.downloader_domain !== undefined && res.data.downloader_domain !== null ? res.data.downloader_domain : ''),
                            }
                        } else {
                            layer.msg(res.msg || '获取配置失败')
                        }
                    })
                }
            }
        });
    });
</script>

<style>

</style>
