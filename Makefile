main:
	echo "Hello ZTBCMS"

# 使用 PHP 内置服务器运行，扩展可用时启用 OPcache
serve:
	@echo "🚀 点击访问 ==> http://localhost:8081/"
	@echo ''
	@opcache_extension=$$(php -r 'if (!extension_loaded("Zend OPcache") && is_file(ini_get("extension_dir") . "/opcache." . PHP_SHLIB_SUFFIX)) { echo "-d zend_extension=opcache"; }'); \
	exec php $$opcache_extension -d opcache.enable=1 -d opcache.validate_timestamps=1 \
		-d opcache.revalidate_freq=1 -S 127.0.0.1:8081 -t ./tp6/public/

# 清除安装目录
clean-install:
	-@rm -rf tp6/app/install
	@echo '清除安装目录完毕!'

# 清理tp6
clean:
	@rm -f tp6/runtime/*.php
	@rm -f tp6/runtime/*/*.php
	@rm -f tp6/runtime/*/*/*.php
	@rm -f tp6/runtime/*/*/*/*.php
	@echo "清空完毕!"
	
	
.PHONY: main serve setup-env setup-ubuntu-env clean-runtime clean-install
