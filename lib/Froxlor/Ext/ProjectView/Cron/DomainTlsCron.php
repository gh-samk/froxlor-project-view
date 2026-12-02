<?php

namespace Froxlor\Ext\ProjectView\Cron;

use Froxlor\Cron\FroxlorCron;
use Froxlor\Ext\ProjectView\CronHealth;
use Froxlor\Ext\ProjectView\Lang;
use Froxlor\Ext\ProjectView\MailPackage;
use Froxlor\Ext\ProjectView\MailSni;
use Froxlor\Ext\ProjectView\SubdomainSsl;
use Froxlor\Ext\ProjectView\WebmailLogin;
use Froxlor\FroxlorLogger;
use Froxlor\Settings;

/**
 * Certificates for subdomains and the mail package.
 *
 * Registered in cronjobs_run with interval "1 MINUTE" (see migrations).
 * Four independent steps; if one fails, the others still run:
 * 1. Turn on Let's Encrypt for new subdomains (SubdomainSsl)
 * 2. Create and maintain the mail package (MailPackage)
 * 3. Hand the certificates of the e-mail domains and their mail./imap./smtp. subdomains to Postfix and Dovecot (MailSni)
 * 4. Set up or take down the webmail direct login: Dovecot master user, Roundcube plugin (WebmailLogin)
 *
 * The certificates themselves are issued by Froxlor's Let's Encrypt cron.
 * Whatever is turned on here therefore gets its certificate in that cron's
 * next run, and SNI picks it up one run later.
 *
 * Every step records its outcome in CronHealth (shown in the panel): the last
 * error stays until the step succeeds. For the two steps that keep a status per
 * entry (subdomains, mail package) the error follows the entries with status
 * 'failed', so it does not vanish after the run that hit it.
 *
 * Messages to Froxlor's logger are plain ASCII, see WordpressJobCron.
 */
class DomainTlsCron extends FroxlorCron
{
	public static function run()
	{
		$logger = FroxlorLogger::getInstanceOf();
		$log = static function (int $level, string $text) use ($logger) {
			// Froxlor's logger mangles umlauts; messages from the API (and
			// translated texts) may contain them.
			$text = strtr($text, [
				"\u{e4}" => 'ae', "\u{f6}" => 'oe', "\u{fc}" => 'ue', "\u{c4}" => 'Ae', "\u{d6}" => 'Oe', "\u{dc}" => 'Ue', "\u{df}" => 'ss',
				"\r" => ' ', "\n" => ' ',
			]);
			$logger->logAction(FroxlorLogger::CRON_ACTION, $level, 'Project View: ' . $text);
		};

		// Records a step's outcome: no errors clears the earlier one.
		$record = static function (string $step, array $errors) use ($log): void {
			// Settings::Set only writes settings that exist; without migration 010 the error would be lost silently.
			$errors && Settings::Get(CronHealth::SETTING) === null && $log(LOG_WARNING, 'Setting ext_projectview.cron_errors is missing (migration 010 not applied), errors of the cron steps cannot be kept: ' . implode('; ', $errors));
			$errors ? CronHealth::fail($step, implode('; ', $errors)) : CronHealth::ok($step);
		};

		// A run that dies inside a step (die() in the API layer, a fatal error) never reaches $record and Froxlor
		// has already set lastrun: the shutdown function files the unfinished step as an error.
		$step = null;
		register_shutdown_function(static function () use (&$step): void {
			$step !== null && CronHealth::abandoned($step, error_get_last());
		});

		$step = 'subdomain_ssl';
		$errors = [];
		if ((string)Settings::Get('ext_projectview.ssl_subdomains_auto') === '1' && (string)Settings::Get('system.leenabled') === '1') {
			try {
				$c = SubdomainSsl::run();
				if ($c['enabled'] + $c['failed'] + $c['given_up'] > 0) {
					$log(LOG_NOTICE, sprintf(
						'Lets Encrypt for subdomains - %d turned on, %d waiting for DNS, %d given up, %d errors',
						$c['enabled'], $c['waiting'], $c['given_up'], $c['failed']
					));
				}
			} catch (\Throwable $e) {
				$log(LOG_WARNING, 'Lets Encrypt for subdomains failed: ' . $e->getMessage());
				$errors[] = $e->getMessage();
			}
			// The error stays while an entry has the status 'failed', not only for the run that hit it.
			$n = CronHealth::failedRows('ext_projectview_ssl_subdomains');
			$n > 0 && $errors[] = Lang::t('%d subdomains could not be switched to Let\'s Encrypt', $n);
		}
		$record('subdomain_ssl', $errors);

		$step = 'mail_package';
		$errors = [];
		try {
			$c = MailPackage::run();
			if ($c['created'] + $c['maintained'] + $c['failed'] > 0) {
				$log(LOG_NOTICE, sprintf(
					'Mail package - %d domains created, %d vhost settings renewed, %d errors',
					$c['created'], $c['maintained'], $c['failed']
				));
			}
		} catch (\Throwable $e) {
			$log(LOG_WARNING, 'Mail package failed: ' . $e->getMessage());
			$errors[] = $e->getMessage();
		}
		$n = CronHealth::failedRows('ext_projectview_mail_package');
		$n > 0 && $errors[] = Lang::t('%d mail package entries with an error', $n);
		$record('mail_package', $errors);

		// Postfix and Dovecot read their configuration as root; without root
		// (e.g. a test invocation) there is nothing to do here.
		if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
			$step = null;
			return;
		}
		$step = 'mail_sni';
		$errors = [];
		try {
			$c = MailSni::run();
			$errors = $c['errors'];
			$notes = json_encode($c['skipped'], JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
			// Settings::Set only writes settings that exist; the notes would silently never reach the panel.
			$c['skipped'] && Settings::Get('ext_projectview.mail_sni_notes') === null && $log(LOG_WARNING, 'Setting ext_projectview.mail_sni_notes is missing (migration 010 not applied), unusable certificates are not shown in the panel');
			if ($notes !== (string)Settings::Get('ext_projectview.mail_sni_notes')) {
				Settings::Set('ext_projectview.mail_sni_notes', $notes);
				foreach ($c['skipped'] as $host => $reason) {
					$log(LOG_WARNING, 'Mail SNI without ' . $host . ': ' . $reason);
				}
			}
			foreach (['postfix', 'dovecot'] as $service) {
				if (!in_array($c[$service], ['unchanged', 'not set up'], true)) {
					$log(
						str_starts_with($c[$service], 'ERROR') ? LOG_ERR : LOG_NOTICE,
						$c['native']
							? sprintf('Mail SNI %s: Froxlor\'s own mail SNI (mail.sni_enabled) is on, standing down: %s', $service, $c[$service])
							: ($c['disabled']
							? sprintf('Mail SNI %s: switched off in the settings, taking it down: %s', $service, $c[$service])
							: sprintf('Mail SNI %s (%d names): %s', $service, $c['hosts'], $c[$service]))
					);
				}
			}
		} catch (\Throwable $e) {
			$log(LOG_WARNING, 'Mail SNI failed: ' . $e->getMessage());
			$errors[] = $e->getMessage();
		}
		$record('mail_sni', $errors);

		$step = 'webmail_login';
		$errors = [];
		try {
			$result = WebmailLogin::run();
			if (!in_array($result, ['unchanged', 'not set up'], true)) {
				$log(str_starts_with($result, 'ERROR') ? LOG_ERR : LOG_NOTICE, 'Webmail direct login: ' . $result);
			}
			str_starts_with($result, 'ERROR') && $errors[] = substr($result, 7);
		} catch (\Throwable $e) {
			$log(LOG_WARNING, 'Webmail direct login failed: ' . $e->getMessage());
			$errors[] = $e->getMessage();
		}
		// "unchanged" while the retry pause after an error runs is not a success.
		if ($errors || (int)Settings::Get('ext_projectview.webmail_login_failed_at') === 0) {
			$record('webmail_login', $errors);
		}
		$step = null;
	}
}
