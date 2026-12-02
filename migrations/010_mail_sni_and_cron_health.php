<?php

/**
 * Setting mail_sni (certificates of the e-mail domains for Postfix and Dovecot)
 * and the store for the last cron errors (CronHealth).
 *
 * mail_sni is off for a new installation. An installation that already runs
 * the mail SNI (its Postfix table exists) keeps it on: switching it off would
 * take the setup down at the next cron run.
 *
 * A PHP migration like 005. Idempotent, may run any number of times: existing
 * settings are never overwritten.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}

return static function (PDO $pdo): void {
	$settings = [
		// MailSni::DEFAULTS['postfix_map']; fixed here so the migration needs no other file.
		'mail_sni' => is_file('/etc/postfix/froxlor-project-view-sni') ? '1' : '0',
		// Last error per cron step (JSON), see CronHealth.
		'cron_errors' => '{}',
		// Reasons why a certificate was not handed over (also made by 005; repeated so 010 stands on its own).
		'mail_sni_notes' => '{}',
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
