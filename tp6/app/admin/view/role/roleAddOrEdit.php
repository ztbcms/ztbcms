<div id="app" style="padding: 8px;" v-cloak>
    <el-card>
        <el-row>
            <el-col :span="8">
                <div class="grid-content ">
                    <el-form ref="form" :model="form" label-width="80px">

                        <?php if ($is_superior == true){ ?>
                        <el-form-item label="父角色">
                            <el-select v-model="form.parentid" placeholder="请选择">
                                <el-option
                                        :key="parentRole.id"
                                        :label="parentRole.name"
                                        :value="parentRole.id">
                                </el-option>
                                <el-option
                                        v-for="item in roleList"
                                        :key="item.id"
                                        :label="item.name"
                                        :value="item.id">
                                            <template v-for="i in item.level * 2"><span>&nbsp;</span></template>
                                            <template v-if="item.level > 0"><span> ∟</span></template>
                                            <span>{{ item.name }}</span>
                                </el-option>
                            </el-select>
                        </el-form-item>
                        <?php } ?>


                        <el-form-item label="角色名称">
                            <el-input v-model="form.name"></el-input>
                        </el-form-item>
                        <el-form-item label="角色描述">
                            <el-input type="textarea" v-model="form.remark" rows="3"></el-input>
                        </el-form-item>
                        <el-form-item label="是否启用">
                            <el-radio-group v-model="form.status">
                                <el-radio label="1">开启</el-radio>
                                <el-radio label="0">关闭</el-radio>
                            </el-radio-group>
                        </el-form-item>

                        <?php
                        $isEditMode = !empty($id);
                        $adminUserService = \app\admin\service\AdminUserService::getInstance();
                        $canSubmitRole = $isEditMode
                            ? ($adminUserService->hasPermission('admin', 'Role', 'roleDetail') && $adminUserService->hasPermission('admin', 'Role', 'updateRole'))
                            : $adminUserService->hasPermission('admin', 'Role', 'createRole');
                        ?>
                        <?php if ($canSubmitRole) { ?>
                        <el-form-item>
                            <el-button type="primary" :disabled="!detailLoaded" @click="onSubmit">保存</el-button>
                        </el-form-item>
                        <?php } ?>
                    </el-form>
                </div>
            </el-col>
            <el-col :span="16">
                <div class="grid-content "></div>
            </el-col>
        </el-row>


    </el-card>
</div>

<style>

</style>

<script>
    $(document).ready(function () {
        new Vue({
            el: '#app',
            data: {
                form: {
                    id: "{$id|default=''}",
                    name: '',
                    remark: '',
                    status: '1'
                },
                detailLoaded: {:empty($id) ? 'true' : 'false'},
                detailLoadError: '',
                roleList: [],
                parentRole: {
                    id: 0,
                    name: '无',
                }
            },
            watch: {},
            filters: {},
            methods: {
                onSubmit: function () {
                    var that = this;
                    if (this.form.id && !this.detailLoaded) {
                        that.$message.error(that.detailLoadError || '角色详情未加载完成，禁止保存');
                        return;
                    }
                    var url = "{:api_url('/admin/Role/createRole')}"
                    if(this.form.id){
                        url = "{:api_url('/admin/Role/updateRole')}"
                    }
                    $.ajax({
                        url: url,
                        dataType: "json",
                        type: "post",
                        data: that.form,
                        success: function (res) {
                            if (res.status) {
                                that.$message.success(res.msg);
                                if (window !== window.parent) {
                                    setTimeout(function () {
                                        window.parent.layer.closeAll();
                                    }, 1000);
                                }
                            } else {
                                that.$message.error(res.msg);
                            }
                        }
                    })

                },
                //获取所有角色
                getRoleList: function () {
                    var that = this;
                    $.ajax({
                        url: "{:api_url('/admin/Role/getRoleList')}",
                        type: "get",
                        dataType: "json",
                        success: function (res) {
                            if (res.status) {
                                that.roleList = res.data
                            }
                        }
                    })
                },
                getDetail: function (id) {
                    var that = this;
                    that.detailLoaded = false;
                    that.detailLoadError = '';
                    $.ajax({
                        url: "{:api_url('/admin/Role/roleDetail')}",
                        data: {id: id},
                        type: "get",
                        dataType: "json",
                        success: function (res) {
                            if (res && res.status && res.data) {
                                that.form = res.data;
                                that.form.status = that.form.status + ''
                                that.detailLoaded = true;
                            } else {
                                that.detailLoaded = false;
                                that.detailLoadError = (res && res.msg) ? res.msg : '角色详情加载失败，禁止保存';
                                that.$message.error(that.detailLoadError);
                            }
                        },
                        error: function () {
                            that.detailLoaded = false;
                            that.detailLoadError = '角色详情加载失败，请刷新后重试';
                            that.$message.error(that.detailLoadError);
                        }
                    })
                }
            },
            mounted: function () {
                this.getRoleList();
                if(this.form.id){
                    this.getDetail(this.form.id)
                }
            }
        })
    })
</script>