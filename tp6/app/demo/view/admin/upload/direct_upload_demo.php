<div>
    <div id="app" style="padding: 8px;" v-cloak>
        <el-card>
            <h3>客户端直传示例</h3>
            <p style="color: #666; margin-bottom: 20px;">
                统一直传模式：前端通过统一接口获取上传凭证，然后根据驱动类型直接上传到目标存储（本地服务器/阿里云OSS/七牛云）。
            </p>

            <!-- 驱动切换 -->
            <div style="margin-bottom: 20px;">
                <el-row :gutter="20">
                    <el-col :span="8">
                        <span style="margin-right: 10px;">上传驱动：</span>
                        <el-select v-model="selectedDriver" placeholder="选择驱动" @change="onDriverChange" style="width: 200px;">
                            <el-option label="系统默认" value=""></el-option>
                            <el-option label="本地存储 (Local)" value="Local"></el-option>
                            <el-option label="阿里云 OSS (Aliyun)" value="Aliyun"></el-option>
                            <el-option label="七牛云 (Qiniu)" value="Qiniu"></el-option>
                        </el-select>
                    </el-col>
                </el-row>
            </div>

            <!-- 驱动状态 -->
            <el-alert
                v-if="driverChecked && supportsDirectUpload"
                :title="'当前驱动: ' + (credential ? credential.driver : '未知') + ' - 支持直传'"
                type="success"
                :closable="false"
                show-icon
                style="margin-bottom: 20px;">
            </el-alert>
            <el-alert
                v-if="driverChecked && !supportsDirectUpload"
                title="当前驱动不支持直传"
                type="warning"
                :closable="false"
                show-icon
                style="margin-bottom: 20px;">
            </el-alert>

            <!-- 上传配置 -->
            <el-card v-if="uploadConfig" shadow="never" style="margin-bottom: 20px;">
                <div slot="header">上传配置</div>
                <p>允许后缀: {{ uploadConfig.allow_ext_str || '-' }}</p>
                <p>大小限制: {{ formatFileSize(uploadConfig.max_size_bytes || 0) }}</p>
            </el-card>



            <!-- 上传区域 -->
            <div style="margin-bottom: 20px;">
                <el-upload
                    ref="directUpload"
                    drag
                    action="#"
                    :auto-upload="false"
                    :on-change="handleFileChange"
                    :show-file-list="false"
                    :disabled="!flowReady"
                    :accept="acceptValue">
                    <i class="el-icon-upload"></i>
                    <div class="el-upload__text">将文件拖到此处，或<em>点击选择</em></div>
                    <div class="el-upload__tip" slot="tip">支持 {{ uploadConfig ? (uploadConfig.allow_ext_str || '-') : '-' }}，大小不超过 {{ formatFileSize(uploadConfig ? (uploadConfig.max_size_bytes || 0) : 0) }}</div>
                </el-upload>
            </div>

            <!-- 上传按钮 -->
            <div style="margin-bottom: 20px;">
                <el-button
                    type="primary"
                    @click="startDirectUpload"
                    :loading="uploading"
                    :disabled="!selectedFile || !flowReady">
                    {{ uploading ? '上传中...' : '开始直传' }}
                </el-button>
                <el-button @click="refreshCredential">刷新凭证</el-button>
            </div>

            <!-- 进度条 -->
            <el-progress
                v-if="uploading || uploadProgress > 0"
                :percentage="uploadProgress"
                :status="uploadProgress === 100 ? 'success' : undefined"
                style="margin-bottom: 20px;">
            </el-progress>

            <!-- 已选文件信息 -->
            <el-card v-if="selectedFile" shadow="never" style="margin-bottom: 20px;">
                <div slot="header">已选文件</div>
                <p>文件名: {{ selectedFile.name }}</p>
                <p>大小: {{ formatFileSize(selectedFile.size) }}</p>
                <p>类型: {{ selectedFile.type }}</p>
            </el-card>

            <!-- 上传结果 -->
            <el-card v-if="uploadResult" shadow="never">
                <div slot="header">上传结果</div>
                <el-image
                    v-if="uploadResult.fileurl"
                    :src="uploadResult.fileurl"
                    style="max-width: 300px; max-height: 200px;"
                    fit="contain">
                </el-image>
                <pre style="background: #f5f7fa; padding: 10px; margin-top: 10px; overflow: auto;">{{ JSON.stringify(uploadResult, null, 2) }}</pre>
            </el-card>
        </el-card>

        <!-- 直传凭证信息 -->
        <el-card style="margin-top: 20px;">
            <h3>直传凭证信息</h3>
            <p style="color: #666; margin-bottom: 10px;">以下是从服务端获取的直传凭证，用于客户端直接上传到云存储。</p>
            <pre v-if="credential" style="background: #f5f7fa; padding: 10px; overflow: auto;">{{ JSON.stringify(credential, null, 2) }}</pre>
            <el-empty v-else description="暂无凭证信息"></el-empty>
        </el-card>

        <!-- 代码示例 -->
        <el-card style="margin-top: 20px;">
            <h3>二次开发指南</h3>

            <el-collapse>
                <el-collapse-item title="1. 获取直传凭证" name="1">
                    <pre style="background: #f5f7fa; padding: 10px; overflow: auto;">
// 获取直传凭证接口
GET /api/upload/credential?filename=test.jpg

// 响应示例 (本地存储)
{
    "status": true,
    "data": {
        "driver": "Local",
        "module": "image",
        "fileext": "jpg",
        "file_dir": "image/20240101/",
        "upload_url": "/api/upload/local-direct",
        "domain": "http://localhost"
    }
}

// 响应示例 (阿里云 OSS)
{
    "status": true,
    "data": {
        "driver": "Aliyun",
        "module": "image",
        "fileext": "jpg",
        "file_dir": "image/20240101/",
        "object_key": "image/20240101/120001_abcd1234ef.jpg",
        "region": "oss-cn-hangzhou",
        "endpoint": "https://oss-cn-hangzhou.aliyuncs.com",
        "bucket": "your-bucket",
        "accessKeyId": "临时AccessKeyId",
        "accessKeySecret": "临时AccessKeySecret",
        "stsToken": "SecurityToken",
        "expiration": "2024-01-01T12:00:00Z"
    }
}

// 响应示例 (七牛云)
{
    "status": true,
    "data": {
        "driver": "Qiniu",
        "module": "image",
        "fileext": "jpg",
        "file_dir": "image/20240101/",
        "object_key": "image/20240101/120001_abcd1234ef.jpg",
        "upload_url": "https://up-z2.qiniup.com",
        "domain": "https://cdn.example.com",
        "bucket": "your-bucket",
        "token": "上传Token",
        "expireTime": 1704096000
    }
}
                    </pre>
                </el-collapse-item>

                <el-collapse-item title="2. 本地存储直传示例" name="2">
                    <pre style="background: #f5f7fa; padding: 10px; overflow: auto;">
// 本地存储"直传"是指直接上传到服务器 API

async function uploadToLocal(file, credential, jwtToken) {
    const formData = new FormData();
    formData.append('file', file);
    formData.append('module', credential.module);

    const response = await fetch(credential.upload_url, {
        method: 'POST',
        headers: {
            'Authorization': 'Bearer ' + jwtToken
        },
        body: formData
    });

    const result = await response.json();

    if (result.status) {
        return result.data;  // 仅返回上传结果，不包含附件记录
    } else {
        throw new Error(result.msg || '上传失败');
    }
}
                    </pre>
                </el-collapse-item>

                <el-collapse-item title="3. 阿里云 OSS 直传示例" name="3">
                    <pre style="background: #f5f7fa; padding: 10px; overflow: auto;">
// 安装阿里云 OSS SDK
// npm install ali-oss

import OSS from 'ali-oss';

async function uploadToAliyun(file, credential) {
    const client = new OSS({
        region: credential.region,
        accessKeyId: credential.accessKeyId,
        accessKeySecret: credential.accessKeySecret,
        stsToken: credential.stsToken,
        bucket: credential.bucket,
    });

    // 生成文件名
    const key = credential.object_key;

    // 上传文件
    const result = await client.put(key, file);

    return {
        filepath: key,
        fileurl: result.url
    };
}
                    </pre>
                </el-collapse-item>

                <el-collapse-item title="4. 七牛云直传示例" name="4">
                    <pre style="background: #f5f7fa; padding: 10px; overflow: auto;">
// 使用七牛云 JS SDK 或 FormData 直传

async function uploadToQiniu(file, credential) {
    const formData = new FormData();
    const key = credential.object_key;

    formData.append('file', file);
    formData.append('token', credential.token);
    formData.append('key', key);

    // upload_url 由后端根据 bucket 区域自动匹配
    const response = await fetch(credential.upload_url, {
        method: 'POST',
        body: formData
    });

    const result = await response.json();

    return {
        filepath: result.key,
        fileurl: credential.domain + '/' + result.key
    };
}
                    </pre>
                </el-collapse-item>

                <el-collapse-item title="5. 上传完成后保存记录（所有驱动）" name="5">
                    <pre style="background: #f5f7fa; padding: 10px; overflow: auto;">
// 直传完成后，调用接口保存附件记录到数据库
POST /api/upload/record

// 请求参数
{
    "filepath": "image/20240101/xxx.jpg",  // 存储中的文件路径
    "filename": "原始文件名.jpg",
    "filesize": 102400,
    "fileext": "jpg",
    "module": "image",  // image/video/file
    "is_private": 0,    // 0=公开, 1=私有
    "upload_ticket": "服务端签发的一次性直传票据"
}

// 响应
{
    "status": true,
    "data": {
        "aid": 123,
        "filename": "原始文件名.jpg",
        "fileurl": "https://xxx.com/image/20240101/xxx.jpg",
        "filethumb": "image/20240101/xxx.jpg"
    }
}
                    </pre>
                </el-collapse-item>

                <el-collapse-item title="6. 完整流程封装" name="6">
                    <pre style="background: #f5f7fa; padding: 10px; overflow: auto;">
/**
 * 通用直传上传类
 */
class DirectUploader {
    constructor(options = {}) {
        this.apiBase = options.apiBase || '';
        this.token = options.token || '';  // JWT Token
    }

    // 设置请求头
    getHeaders() {
        return {
            'Authorization': 'Bearer ' + this.token
        };
    }

    // 获取直传凭证
    async getCredential(filename) {
        const res = await fetch(this.apiBase + '/api/upload/credential?filename=' + encodeURIComponent(filename), {
            headers: this.getHeaders()
        });
        return res.json();
    }

    // 上传文件
    async upload(file, onProgress) {
        // 1. 获取凭证
        const credRes = await this.getCredential(file.name);
        if (!credRes.status) {
            throw new Error(credRes.msg || '获取凭证失败');
        }
        const credential = credRes.data;

        // 2. 根据驱动类型执行直传
        let result;
        if (credential.driver === 'Local') {
            result = await this.uploadToLocal(file, credential, onProgress);
        } else if (credential.driver === 'Aliyun') {
            result = await this.uploadToAliyun(file, credential, onProgress);
        } else if (credential.driver === 'Qiniu') {
            result = await this.uploadToQiniu(file, credential, onProgress);
        } else {
            throw new Error('不支持的驱动类型: ' + credential.driver);
        }

        // 3. 所有驱动统一保存记录
        const saveRes = await fetch(this.apiBase + '/api/upload/record', {
            method: 'POST',
            headers: {
                ...this.getHeaders(),
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                filepath: result.filepath,
                filename: file.name,
                filesize: file.size,
                fileext: credential.fileext,
                module: credential.module,
                is_private: 0,
                driver: credential.driver,
                upload_ticket: result.upload_ticket || credential.upload_ticket || ''
            })
        });

        return saveRes.json();
    }

    // 本地服务器上传实现
    async uploadToLocal(file, credential, onProgress) {
        const formData = new FormData();
        formData.append('file', file);
        
        // 使用 XHR 支持进度回调
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('POST', this.apiBase + credential.upload_url, true);
            xhr.setRequestHeader('Authorization', 'Bearer ' + this.token);
            
            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable && onProgress) {
                    onProgress(e.loaded / e.total);
                }
            };
            
            xhr.onload = () => {
                if (xhr.status === 200) {
                    const res = JSON.parse(xhr.responseText);
                    if (res.status) {
                        resolve(res.data || {});
                    } else {
                        reject(new Error(res.msg || '上传失败'));
                    }
                } else {
                    reject(new Error('上传失败: ' + xhr.statusText));
                }
            };
            
            xhr.onerror = () => reject(new Error('网络错误'));
            xhr.send(formData);
        });
    }

    // 阿里云上传实现
    async uploadToAliyun(file, credential, onProgress) {
        // 需要引入 ali-oss SDK
        // ...
    }

    // 七牛云上传实现
    async uploadToQiniu(file, credential, onProgress) {
        // ...
    }
}

// 使用示例
const uploader = new DirectUploader({
    apiBase: 'http://your-domain.com',
    token: 'your-jwt-token'
});

uploader.upload(file, (percent) => {
    console.log('上传进度:', percent);
}).then(res => {
    console.log('上传成功:', res);
});
                    </pre>
                </el-collapse-item>
            </el-collapse>
        </el-card>
    </div>

    <!-- 阿里云 OSS SDK -->
    <script src="https://gosspublic.alicdn.com/aliyun-oss-sdk-6.17.1.min.js"></script>

    <script>
        $(document).ready(function() {
            new Vue({
                el: '#app',
                data: {
                    credential: null,
                    credentialPromise: null,
                    credentialPromiseKey: '',
                    credentialReqSeq: 0,
                    uploadConfig: null,
                    acceptValue: '',
                    supportsDirectUpload: false,
                    driverChecked: false,
                    flowReady: false,
                    selectedFile: null,
                    uploading: false,
                    uploadProgress: 0,
                    uploadResult: null,
                    jwtToken: '',
                    selectedDriver: '' // 空字符串表示使用系统默认
                },
                methods: {
                    // 初始化四步流程：配置 -> 凭证 -> 上传 -> 保存
                    initUploadFlow: async function() {
                        this.flowReady = false;
                        this.uploadResult = null;
                        this.uploadProgress = 0;
                        try {
                            await this.fetchJwtToken();
                            await this.fetchUploadConfig();
                            this.flowReady = true;
                        } catch (e) {
                            this.flowReady = false;
                            this.$message.error(e.message || '初始化失败');
                        }
                    },

                    // 获取 JWT Token
                    fetchJwtToken: function() {
                        var that = this;
                        return new Promise(function(resolve, reject) {
                            $.ajax({
                                url: "{:api_url('admin/upload.upload/getUploadToken')}",
                                type: 'GET',
                                success: function(res) {
                                    if (res.status && res.data.token) {
                                        that.jwtToken = res.data.token;
                                        resolve(res.data.token);
                                    } else {
                                        reject(new Error(res.msg || '获取 Token 失败'));
                                    }
                                },
                                error: function() {
                                    reject(new Error('获取 Token 请求失败'));
                                }
                            });
                        });
                    },

                    // 获取上传配置（允许后缀、大小）
                    fetchUploadConfig: function() {
                        var that = this;
                        return new Promise(function(resolve, reject) {
                            $.ajax({
                                url: "{:api_url('api/upload/config')}",
                                type: 'GET',
                                headers: {
                                    'Authorization': 'Bearer ' + that.jwtToken
                                },
                                success: function(res) {
                                    if (res.status && res.data) {
                                        var allowExt = [];
                                        if (Array.isArray(res.data.allow_ext)) {
                                            allowExt = res.data.allow_ext;
                                        } else if (res.data.allow_ext_str) {
                                            allowExt = String(res.data.allow_ext_str).split('|');
                                        }
                                        allowExt = allowExt.map(function(item) {
                                            return String(item || '').trim().toLowerCase();
                                        }).filter(function(item) {
                                            return !!item;
                                        });
                                        var uploadConfig = Object.assign({}, res.data, {
                                            allow_ext: allowExt,
                                            allow_ext_str: allowExt.join('|')
                                        });
                                        that.uploadConfig = uploadConfig;
                                        that.acceptValue = that.buildAcceptValue(allowExt);
                                        resolve(uploadConfig);
                                    } else {
                                        reject(new Error(res.msg || '获取上传配置失败'));
                                    }
                                },
                                error: function() {
                                    reject(new Error('获取上传配置请求失败'));
                                }
                            });
                        });
                    },

                    // 获取直传凭证（合并同一文件/驱动的并发请求并防乱序覆盖）
                    fetchCredential: function(forceRefresh) {
                        var that = this;
                        if (!this.selectedFile) {
                            return Promise.reject(new Error('请先选择文件'));
                        }

                        var reqKey = (this.selectedDriver || '') + '|' + this.selectedFile.name + '|' + this.selectedFile.size;
                        if (!forceRefresh && this.credentialPromise && this.credentialPromiseKey === reqKey) {
                            return this.credentialPromise;
                        }

                        var seq = ++this.credentialReqSeq;
                        this.driverChecked = false;
                        var requestData = {
                            filename: this.selectedFile.name
                        };
                        // 如果选择了特定驱动，传入 driver 参数
                        if (this.selectedDriver) {
                            requestData.driver = this.selectedDriver;
                        }

                        var pending = new Promise(function(resolve, reject) {
                            $.ajax({
                                url: "{:api_url('api/upload/credential')}",
                                type: 'GET',
                                data: requestData,
                                headers: {
                                    'Authorization': 'Bearer ' + that.jwtToken
                                },
                                success: function(res) {
                                    var isLatest = (seq === that.credentialReqSeq);
                                    if (isLatest) {
                                        that.credentialPromise = null;
                                        that.credentialPromiseKey = '';
                                        that.driverChecked = true;
                                    }
                                    if (res.status) {
                                        if (isLatest) {
                                            that.credential = res.data;
                                            that.supportsDirectUpload = true;
                                            that.flowReady = !!that.uploadConfig;
                                        }
                                        resolve(res.data);
                                    } else {
                                        if (isLatest) {
                                            that.supportsDirectUpload = false;
                                            that.credential = null;
                                            that.flowReady = !!that.uploadConfig;
                                        }
                                        reject(new Error(res.msg || '获取凭证失败'));
                                    }
                                },
                                error: function() {
                                    if (seq === that.credentialReqSeq) {
                                        that.credentialPromise = null;
                                        that.credentialPromiseKey = '';
                                        that.driverChecked = true;
                                        that.supportsDirectUpload = false;
                                        that.credential = null;
                                        that.flowReady = !!that.uploadConfig;
                                    }
                                    reject(new Error('获取凭证请求失败'));
                                }
                            });
                        });

                        this.credentialPromise = pending;
                        this.credentialPromiseKey = reqKey;
                        return pending;
                    },

                    // 校验文件格式与大小
                    validateSelectedFileByConfig: function(file, showMessage) {
                        if (!file) {
                            return false;
                        }
                        if (!this.uploadConfig) {
                            if (showMessage) {
                                this.$message.error('上传配置未就绪，请先刷新页面');
                            }
                            return false;
                        }

                        var ext = this.getFileExt(file.name);
                        var allowExt = this.uploadConfig.allow_ext || [];
                        var maxSizeBytes = this.uploadConfig.max_size_bytes || 0;

                        if (allowExt.length > 0 && allowExt.indexOf(ext) === -1) {
                            if (showMessage) {
                                this.$message.error('不支持该文件格式，仅允许: ' + (this.uploadConfig.allow_ext_str || ''));
                            }
                            return false;
                        }

                        if (maxSizeBytes > 0 && file.size > maxSizeBytes) {
                            if (showMessage) {
                                this.$message.error('文件大小超限，最大支持 ' + this.formatFileSize(maxSizeBytes));
                            }
                            return false;
                        }

                        return true;
                    },

                    getFileExt: function(fileName) {
                        if (!fileName || fileName.indexOf('.') === -1) {
                            return '';
                        }
                        return fileName.split('.').pop().toLowerCase();
                    },

                    buildAcceptValue: function(allowExt) {
                        if (!allowExt || allowExt.length === 0) {
                            return '';
                        }
                        return allowExt.map(function(ext) {
                            return '.' + ext;
                        }).join(',');
                    },

                    // 切换驱动时重新获取凭证
                    onDriverChange: function() {
                        this.credential = null;
                        this.credentialPromise = null;
                        this.credentialPromiseKey = '';
                        this.credentialReqSeq++;
                        this.driverChecked = false;
                        this.flowReady = !!this.uploadConfig;
                        this.uploadResult = null;
                        this.selectedFile = null;
                        this.uploadProgress = 0;
                    },

                    // 刷新凭证
                    refreshCredential: function() {
                        if (!this.selectedFile) {
                            this.$message.error('请先选择文件');
                            return;
                        }
                        var that = this;
                        this.fetchCredential(true).then(function() {
                            that.$message.success('凭证已刷新');
                        }).catch(function(e) {
                            that.$message.error(e.message || '获取凭证失败');
                        });
                    },

                    // 选择文件
                    handleFileChange: function(file) {
                        if (!file || !file.raw) {
                            this.selectedFile = null;
                            return;
                        }

                        if (!this.validateSelectedFileByConfig(file.raw, true)) {
                            this.selectedFile = null;
                            if (this.$refs.directUpload) {
                                this.$refs.directUpload.clearFiles();
                            }
                            return;
                        }

                        this.selectedFile = file.raw;
                        this.credential = null;
                        this.credentialPromise = null;
                        this.credentialPromiseKey = '';
                        this.uploadProgress = 0;
                        this.uploadResult = null;
                        var that = this;
                        this.fetchCredential(false).catch(function(e) {
                            that.$message.error(e.message || '获取凭证失败');
                        });
                    },

                    // 开始直传
                    startDirectUpload: async function() {
                        if (this.uploading) {
                            return;
                        }
                        if (!this.selectedFile) {
                            this.$message.error('请先选择文件');
                            return;
                        }

                        if (!this.validateSelectedFileByConfig(this.selectedFile, true)) {
                            return;
                        }

                        if (!this.flowReady) {
                            this.$message.error('上传流程未就绪，请稍后重试');
                            return;
                        }

                        var activeFile = this.selectedFile;
                        this.uploading = true;
                        this.uploadProgress = 0;

                        try {
                            var activeCredential = this.credential || await this.fetchCredential(false);
                            if (!activeCredential) {
                                throw new Error('上传凭证未就绪，请先刷新凭证');
                            }

                            var result = await this.uploadByDriver(activeFile, activeCredential);
                            result = await this.saveUploadRecord(result, activeFile, activeCredential);

                            this.uploadResult = result;
                            // 云存储直传票据为一次性消费，保存成功后清除已消费凭证，确保再次上传时申请全新票据与对象键
                            if (activeCredential && activeCredential.upload_ticket && this.credential === activeCredential) {
                                this.credential = null;
                                this.driverChecked = false;
                            }
                            this.$message.success('上传成功');
                        } catch (e) {
                            this.$message.error('上传失败: ' + e.message);
                            console.error(e);
                        } finally {
                            this.uploading = false;
                        }
                    },

                    // 根据驱动执行上传
                    uploadByDriver: async function(file, cred) {
                        var activeFile = file || this.selectedFile;
                        var activeCred = cred || this.credential;
                        if (activeCred.driver === 'Local') {
                            return await this.uploadToLocal(activeFile, activeCred);
                        }
                        if (activeCred.driver === 'Aliyun') {
                            return await this.uploadToAliyun(activeFile, activeCred);
                        }
                        if (activeCred.driver === 'Qiniu') {
                            return await this.uploadToQiniu(activeFile, activeCred);
                        }
                        throw new Error('不支持的驱动: ' + activeCred.driver);
                    },

                    // 本地服务器直传
                    uploadToLocal: function(file, credArg) {
                        var that = this;
                        var activeFile = file || this.selectedFile;
                        var cred = credArg || this.credential;

                        return new Promise(function(resolve, reject) {
                            var formData = new FormData();
                            formData.append('file', activeFile);
                            formData.append('module', cred.module || 'file');

                            var xhr = new XMLHttpRequest();
                            xhr.open('POST', cred.upload_url, true);
                            xhr.setRequestHeader('Authorization', 'Bearer ' + that.jwtToken);

                            xhr.upload.onprogress = function(e) {
                                if (e.lengthComputable) {
                                    that.uploadProgress = Math.round((e.loaded / e.total) * 100);
                                }
                            };

                            xhr.onload = function() {
                                if (xhr.status === 200) {
                                    var res = JSON.parse(xhr.responseText);
                                    if (res.status) {
                                        resolve(res.data);
                                    } else {
                                        reject(new Error(res.msg || '上传失败'));
                                    }
                                } else {
                                    reject(new Error('上传失败: ' + xhr.statusText));
                                }
                            };

                            xhr.onerror = function() {
                                reject(new Error('网络错误'));
                            };

                            xhr.send(formData);
                        });
                    },

                    // 阿里云 OSS 直传
                    uploadToAliyun: function(file, credArg) {
                        var that = this;
                        var activeFile = file || this.selectedFile;
                        var cred = credArg || this.credential;

                        return new Promise(function(resolve, reject) {
                            var client = new OSS({
                                region: cred.region,
                                accessKeyId: cred.accessKeyId,
                                accessKeySecret: cred.accessKeySecret,
                                stsToken: cred.stsToken,
                                bucket: cred.bucket,
                            });

                            var key = cred.object_key;
                            if (!key) {
                                reject(new Error('缺少 object_key'));
                                return;
                            }

                            client.multipartUpload(key, activeFile, {
                                progress: function(p) {
                                    that.uploadProgress = Math.round(p * 100);
                                }
                            }).then(function(result) {
                                resolve({
                                    filepath: key,
                                    fileurl: 'https://' + cred.bucket + '.' + cred.endpoint.replace('https://', '') + '/' + key
                                });
                            }).catch(function(err) {
                                reject(err);
                            });
                        });
                    },

                    // 七牛云直传
                    uploadToQiniu: function(file, credArg) {
                        var that = this;
                        var activeFile = file || this.selectedFile;
                        var cred = credArg || this.credential;

                        return new Promise(function(resolve, reject) {
                            var formData = new FormData();
                            var key = cred.object_key;
                            if (!key) {
                                reject(new Error('缺少 object_key'));
                                return;
                            }

                            formData.append('file', activeFile);
                            formData.append('token', cred.token);
                            formData.append('key', key);

                            var xhr = new XMLHttpRequest();
                            xhr.open('POST', cred.upload_url, true);

                            xhr.upload.onprogress = function(e) {
                                if (e.lengthComputable) {
                                    that.uploadProgress = Math.round((e.loaded / e.total) * 100);
                                }
                            };

                            xhr.onload = function() {
                                if (xhr.status === 200) {
                                    var result = JSON.parse(xhr.responseText);
                                    resolve({
                                        filepath: result.key,
                                        fileurl: cred.domain + '/' + result.key
                                    });
                                } else {
                                    reject(new Error('上传失败: ' + xhr.statusText));
                                }
                            };

                            xhr.onerror = function() {
                                reject(new Error('网络错误'));
                            };

                            xhr.send(formData);
                        });
                    },

                    // 保存上传记录
                    saveUploadRecord: function(result, file, credArg) {
                        var that = this;
                        var activeFile = file || this.selectedFile;
                        var activeCred = credArg || this.credential;
                        var ext = (activeCred && activeCred.fileext) ? activeCred.fileext : this.getFileExt(activeFile.name);
                        var module = (activeCred && activeCred.module) ? activeCred.module : 'file';

                        return new Promise(function(resolve, reject) {
                            $.ajax({
                                url: "{:api_url('api/upload/record')}",
                                type: 'POST',
                                headers: {
                                    'Authorization': 'Bearer ' + that.jwtToken
                                },
                                data: {
                                    filepath: result.filepath,
                                    filename: activeFile.name,
                                    filesize: activeFile.size,
                                    fileext: ext,
                                    module: module,
                                    is_private: 0,
                                    driver: (activeCred && activeCred.driver) ? activeCred.driver : (that.selectedDriver || ''),
                                    upload_ticket: (result && result.upload_ticket) ? result.upload_ticket : ((activeCred && activeCred.upload_ticket) ? activeCred.upload_ticket : '')
                                },
                                success: function(res) {
                                    if (res.status) {
                                        resolve(res.data);
                                    } else {
                                        reject(new Error(res.msg || '保存记录失败'));
                                    }
                                },
                                error: function() {
                                    reject(new Error('保存记录请求失败'));
                                }
                            });
                        });
                    },

                    // 格式化文件大小
                    formatFileSize: function(bytes) {
                        if (bytes === 0) return '0 B';
                        var k = 1024;
                        var sizes = ['B', 'KB', 'MB', 'GB'];
                        var i = Math.floor(Math.log(bytes) / Math.log(k));
                        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
                    }
                },
                mounted: function() {
                    this.initUploadFlow();
                }
            });
        });
    </script>
</div>
