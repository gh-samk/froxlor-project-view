<?php

/**
 * Webmail direct login: settings (off by default). The secret key and the
 * time of the last error are written by the root cron.
 *
 * A PHP migration like 005. Idempotent, may run any number of times.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}

return static function (PDO $pdo): void {
	$settings = [
		'webmail_login' => '0',
		'webmail_login_secret_key' => '',
		'webmail_login_failed_at' => '0',
	];
	$stmt = $pdo->prepare("
		INSERT INTO `panel_settings` (`settinggroup`, `varname`, `value`)
		SELECT 'ext_projectview', ?, ? FROM DUAL
		WHERE NOT EXISTS (SELECT 1 FROM `panel_settings` WHERE `settinggroup` = 'ext_projectview' AND `varname` = ?)
	");
	foreach ($settings as $varname => $value) {
		$stmt->execute([$varname, $value, $varname]);
	}
};
