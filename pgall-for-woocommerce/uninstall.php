<?php

// WordPress 가 플러그인을 삭제할 때만 실행한다 (직접 접근 차단).
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( PHP_VERSION_ID < 80000 || ! file_exists( __DIR__ . '/src/Autoloader.php' ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';

\CodeMShop\PAFW\Autoloader::register( 'CodeMShop\\PAFW\\', __DIR__ . '/src' );
\CodeMShop\PAFW\Subscription\Database\Uninstaller::maybe_run();
