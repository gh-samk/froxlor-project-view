<?php

/**
 * Removes the traces of Project View from the database, the customer sites
 * and the mail configuration.
 *
 *   php migrations/remove.php /var/www/froxlor           unregister cron jobs, remove autologin plugins and mail SNI
 *   php migrations/remove.php /var/www/froxlor --purge   additionally drop tables and settings
 *
 * Always, also without --purge:
 * - The cron jobs are unregistered. If they stayed, Froxlor's scheduler would
 *   run into classes that no longer exist.
 * - The one-time login plugins are removed from the customers' WordPress
 *   installations. Without Project View nobody creates login links any more,
 *   and foreign code should not be left orphaned in customer sites.
 * - The mail SNI is taken down: without the cron the certificates would no
 *   longer be renewed and would expire after three months. Postfix and
 *   Dovecot then serve the panel's certificate for all names again. The
 *   subdomains of the mail package stay — they belong to the customer now.
 * - The webmail direct login is taken down: Dovecot master user, Roundcube
 *   plugin and its activation block. Without the cron nobody maintains them,
 *   and a master password should not stay behind.
 *
 * Order matters: first the cron jobs and the settings that drive them go (and
 * Froxlor is told to rewrite /etc/cron.d/froxlor), then a run that is still
 * going is awaited, and only then is everything taken down, so no cron run
 * sets the master access up again behind the teardown. A failure in the
 * WordPress part does not stop the mail teardown.
 *
 * Exit codes: 2 = not root although something is still set up, or a teardown
 * step failed, or (with --purge) WordPress login plugins are left; 3 = a cron
 * job was still running. uninstall.sh then keeps the files. Nothing is dropped
 * (--purge) after a failure.
 *
 * Only this repository's own code is loaded (connection.php, MailSni.php);
 * nothing from the Froxlor directory is included.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}

require __DIR__ . '/connection.php';
require __DIR__ . '/../lib/Froxlor/Ext/ProjectView/MailSni.php';
require __DIR__ . '/../lib/Froxlor/Ext/ProjectView/WebmailLogin.php';

use Froxlor\Ext\ProjectView\MailSni;
use Froxlor\Ext\ProjectView\WebmailLogin;

/** File name of the must-use plugin (Froxlor\Ext\ProjectView\WordpressLogin::FILE). */
const PV_LOGIN_PLUGIN = 'froxlor-project-view-login.php';

$froxlor = $argv[1] ?? '';
$purge = in_array('--purge', array_slice($argv, 2), true);
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

[$pdo, $db, $host, $user] = pv_connect($froxlor);
echo "  Database '$db' on '$host' as '$user'\n";

// Roundcube's directory is a setting of the mail package.
$stmt = $pdo->prepare("SELECT `value` FROM `panel_settings` WHERE `settinggroup` = 'ext_projectview' AND `varname` = 'mail_package_roundcube_dir'");
$stmt->execute();
$roundcubeDir = (string)$stmt->fetchColumn();
$options = $roundcubeDir !== '' ? ['roundcube_dir' => $roundcubeDir] : [];

// Without root the mail and webmail parts cannot be taken down; everything that is still live (a master
// password, SNI files) would stay behind. Nothing is changed then, and the exit code stops uninstall.sh.
$sni = MailSni::DEFAULTS;
$webmail = WebmailLogin::DEFAULTS;
$roundcubePlugin = dirname(rtrim($options['roundcube_dir'] ?? $webmail['roundcube_dir'], '/')) . '/plugins/' . WebmailLogin::PLUGIN;
$leftovers = array_filter(
	[$sni['postfix_map'], $sni['postfix_map'] . '.db', $sni['dovecot_conf'], $sni['dovecot_conf_old'], $sni['dir'], $webmail['dovecot_conf'], $webmail['users_file'], $webmail['users_file'] . '.reload', $roundcubePlugin],
	static fn($path) => file_exists($path) || is_link($path)
);
if (!$isRoot && $leftovers) {
	fwrite(STDERR, "  ERROR: not started as root, but these are still set up and would stay live:\n    " . implode("\n    ", $leftovers) . "\n  Run again as root; nothing was changed.\n");
	exit(2);
}

// The features are switched off first: a run that already started has read its settings,
// but every later one finds them off.
$previous = $pdo->query("SELECT `varname`, `value` FROM `panel_settings` WHERE `settinggroup` = 'ext_projectview' AND `varname` IN ('webmail_login', 'mail_sni')")->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE `panel_settings` SET `value` = '0' WHERE `settinggroup` = 'ext_projectview' AND `varname` IN ('webmail_login', 'mail_sni')");
// If the teardown stops before it has taken mail/webmail down (exit 3, or exit 2 from the mail/webmail teardown), the features are
// still set up: put the settings back, or the next install.sh would take them down. (Exit 2 for WordPress plugins at --purge comes
// after the teardown; the features are really off then and the settings stay 0.)
$restore = static function () use ($pdo, $previous): void {
	$stmt = $pdo->prepare("UPDATE `panel_settings` SET `value` = ? WHERE `settinggroup` = 'ext_projectview' AND `varname` = ?");
	foreach ($previous as $varname => $value) {
		$stmt->execute([$value, $varname]);
	}
};
$pdo->exec("DELETE FROM `cronjobs_run` WHERE `module` = 'ext/projectview'");
// Froxlor rewrites /etc/cron.d/froxlor only for task 99; without it the lines of the removed jobs stay.
$pdo->exec("INSERT INTO `panel_tasks` (`type`, `data`) SELECT 99, '' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `panel_tasks` WHERE `type` = 99)");
echo "  Cron jobs unregistered, Froxlor will rewrite its cron file\n";

// A cron run that is still going could set things up again behind the teardown: wait for it,
// and do not start the teardown while it runs. [e] keeps pgrep from matching its own shell.
$running = [];
for ($waited = 0; $waited <= 120; $waited += 2) {
	$running = [];
	exec("pgrep -f 'froxlor:cron [e]xt_projectview_' 2>/dev/null", $running);
	if (!$running) {
		break;
	}
	$waited === 0 && print "  Waiting for a running cron job to finish\n";
	sleep(2);
}
if ($running) {
	fwrite(STDERR, "  ERROR: a cron job of Project View is still running after two minutes; nothing was taken down.\n  The cron jobs are already unregistered: run the uninstall again in a moment.\n");
	$restore();
	exit(3);
}

$exists = static function (string $table, ?string $column = null) use ($pdo): bool {
	if ($column === null) {
		$stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
		$stmt->execute([$table]);
	} else {
		$stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
		$stmt->execute([$table, $column]);
	}
	return (int)$stmt->fetchColumn() > 0;
};

$wpLeft = 0;
try {
	if ($exists('ext_projectview_wp_installs', 'login_installed')) {
		$installs = $pdo->query("
			SELECT `i`.`id`, `i`.`path`, `c`.`guid`
			FROM `ext_projectview_wp_installs` `i`
			JOIN `panel_domains` `d` ON `d`.`id` = `i`.`domainid`
			JOIN `panel_customers` `c` ON `c`.`customerid` = `d`.`customerid`
			WHERE `i`.`login_installed` = 1
		")->fetchAll(PDO::FETCH_ASSOC);
		$setpriv = is_executable('/usr/bin/setpriv') ? '/usr/bin/setpriv' : (is_executable('/bin/setpriv') ? '/bin/setpriv' : null);
		$reset = $pdo->prepare("UPDATE `ext_projectview_wp_installs` SET `login_installed` = 0, `login_secret_key` = NULL WHERE `id` = ?");
		foreach ($installs as $install) {
			$file = rtrim((string)$install['path'], '/') . '/wp-content/mu-plugins/' . PV_LOGIN_PLUGIN;
			$guid = (int)$install['guid'];
			// Delete as the customer, like when creating it: if they redirect the
			// directories with symbolic links, that only hits what they may touch anyway.
			if ($isRoot && $setpriv !== null && $guid >= 1000) {
				$command = sprintf('%s --reuid=%d --regid=%d --clear-groups -- rm -f -- %s 2>&1', $setpriv, $guid, $guid, escapeshellarg($file));
				$output = [];
				exec($command, $output, $code);
				if ($code === 0) {
					echo "  Autologin plugin removed: $file\n";
					// Only now the key is forgotten: a plugin that is still there must remain traceable.
					$reset->execute([(int)$install['id']]);
				} else {
					echo "  NOT removed (login stays marked as installed): $file\n";
					$wpLeft++;
				}
			} else {
				echo "  Please remove by hand (not started as root): $file\n";
				$wpLeft++;
			}
		}
	}
} catch (Throwable $e) {
	echo "  ERROR in the WordPress part (the mail teardown continues): " . $e->getMessage() . "\n";
	$wpLeft++;
}

$failed = false;
if ($isRoot) {
	$result = MailSni::teardown();
	if ($leftovers) {
		foreach ($result as $part => $state) {
			echo "  Mail SNI $part: $state\n";
			$failed = $failed || str_starts_with($state, 'ERROR');
		}
	}
	if (str_starts_with($result['postfix'], 'ERROR')) {
		echo "  Please remove {$sni['postfix_map']} from tls_server_sni_maps in main.cf by hand;\n";
		echo "  the table and the keys stay until then.\n";
	}

	$result = WebmailLogin::teardown($options);
	if ($result !== 'not set up') {
		echo "  Webmail direct login: $result\n";
	}
	$failed = $failed || str_starts_with($result, 'ERROR');
}
if ($failed) {
	$restore();
	fwrite(STDERR, "  ERROR: the mail or webmail teardown did not finish (see above); the files stay in place. Fix it and run the uninstall again.\n");
	exit(2);
}

if (!$purge) {
	$wpLeft > 0 && print "  WARNING: $wpLeft WordPress plugin(s) not removed, list above\n";
	echo "  Tables kept (use --purge to drop them as well)\n";
	exit(0);
}

// The installs table says where the login plugins are; without it nobody can find a leftover.
if ($wpLeft > 0) {
	fwrite(STDERR, "  ERROR: $wpLeft WordPress login plugin(s) could not be removed; the tables are kept. Remove them (see above) and run the uninstall with --purge again.\n");
	exit(2);
}

foreach (['ext_projectview_mail_package', 'ext_projectview_ssl_subdomains', 'ext_projectview_wp_jobs', 'ext_projectview_stats', 'ext_projectview_resources', 'ext_projectview_wp_installs', 'ext_projectview_wp_latest'] as $table) {
	$pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
	echo "  dropped: $table\n";
}
$pdo->exec("DELETE FROM `panel_settings` WHERE `settinggroup` = 'ext_projectview'");
echo "  Settings deleted\n";
