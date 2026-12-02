<?php

namespace Froxlor\Ext\ProjectView;

use Froxlor\Database\Database;
use Froxlor\Settings;

/**
 * Makes cron trouble visible. Until 1.3.1 errors only reached the syslog; in
 * 1.3.0 a broken Dovecot include stopped mail delivery for 2.5 days unnoticed.
 *
 * Three kinds of message:
 * - one of the extension's cron jobs is active but has not run for too long
 *   (Froxlor's cron.d missing, a hanging run holding the lock);
 * - a step of DomainTlsCron ended with an error the last time it ran. The
 *   last error per step is kept in panel_settings (ext_projectview.cron_errors,
 *   JSON) and deleted as soon as the step succeeds.
 *
 * - a notice for a certificate Mail SNI could not use (expired, wrong name,
 *   unreadable key): usually the customer's problem, so not an error of the
 *   system, but it stays visible (ext_projectview.mail_sni_notes).
 *
 * problems() is for the panel: cheap (one SELECT), never throws.
 */
class CronHealth
{
	public const SETTING = 'ext_projectview.cron_errors';

	/** Minute jobs: more than this many seconds without a run is a problem. */
	private const MINUTE_MAX_AGE = 600;

	/** Daily job: 24 hours plus two hours of slack. */
	private const DAY_MAX_AGE = 93600;

	/**
	 * @return string[] translated plain-text messages; empty if all is well
	 */
	public static function problems(): array
	{
		try {
			$stmt = Database::query("SELECT `cronfile`, `interval`, `lastrun` FROM `cronjobs_run` WHERE `module` = 'ext/projectview' AND `isactive` = 1");

			// Froxlor sets lastrun when a cron starts: a WordPress job that legitimately runs for a long time
			// must not look like a dead cron. Same limit after which WordpressJobs calls a running job stuck.
			$busy = (int)Database::query(
				"SELECT COUNT(*) FROM `ext_projectview_wp_jobs` WHERE `status` = 'running' AND `started_at` >= " . (time() - WordpressMaintenance::MAX_RUNTIME - 600)
			)->fetchColumn() > 0;

			return self::evaluate(
				$stmt->fetchAll(\PDO::FETCH_ASSOC),
				self::stored(),
				time(),
				json_decode((string)Settings::Get('ext_projectview.mail_sni_notes'), true) ?: [],
				$busy
			);
		} catch (\Throwable $e) {
			// A broken health check must not break the page that shows it.
			return [];
		}
	}

	/** The decision, without database access (tests). */
	public static function evaluate(array $cronRows, array $errors, int $now, array $notes = [], bool $wpJobRunning = false): array
	{
		$problems = [];
		foreach ($cronRows as $row) {
			$max = match (strtoupper(trim((string)($row['interval'] ?? '')))) {
				'1 MINUTE' => self::MINUTE_MAX_AGE,
				'1 DAY' => self::DAY_MAX_AGE,
				default => null,
			};
			$last = (int)($row['lastrun'] ?? 0);
			// lastrun 0: never ran yet (just installed); nothing to compare.
			if ($max !== null && $last > 0 && $now - $last > $max && !($wpJobRunning && $row['cronfile'] === 'ext_projectview_wpjobs')) {
				$problems[] = Lang::t('Cron job %s has not run since %s.', (string)$row['cronfile'], date('Y-m-d H:i', $last));
			}
		}
		foreach ($errors as $step => $error) {
			if (is_array($error) && isset($error['at'], $error['message'])) {
				$problems[] = Lang::t('%s failed at %s: %s', self::label((string)$step), date('Y-m-d H:i', (int)$error['at']), (string)$error['message']);
			}
		}

		foreach ($notes as $host => $reason) {
			$problems[] = Lang::t('Mail SNI: the certificate of %s is not used: %s', self::clean((string)$host), self::clean((string)$reason));
		}

		return $problems;
	}

	/**
	 * Number of entries with status 'failed' in the bookkeeping table of
	 * SubdomainSsl or MailPackage (only 'failed' is an error; waiting, pending
	 * or "turned off on purpose" are not). Only entries count that the cron
	 * would still look at: a deleted, deactivated or changed domain leaves its
	 * row behind, which would be a false alarm for ever. Never throws.
	 *
	 * The conditions must match MailPackage::domains() (mail package) and
	 * SubdomainSsl::candidates() (subdomains); change them together.
	 */
	public static function failedRows(string $table): int
	{
		$sql = match ($table) {
			'ext_projectview_ssl_subdomains' => "
				SELECT COUNT(*) FROM `ext_projectview_ssl_subdomains` `t`
				JOIN `panel_domains` `s` ON `s`.`id` = `t`.`domainid`
				JOIN `panel_domains` `p` ON `p`.`id` = `s`.`parentdomainid`
				WHERE `t`.`status` = 'failed'
				  AND `s`.`parentdomainid` > 0
				  AND `s`.`letsencrypt` = 0
				  AND `s`.`ssl_enabled` = 1
				  AND `s`.`iswildcarddomain` = 0
				  AND `s`.`deactivated` = 0
				  AND `s`.`email_only` = 0
				  AND `s`.`aliasdomain` IS NULL
				  AND `p`.`letsencrypt` = 1",
			'ext_projectview_mail_package' => "
				SELECT COUNT(*) FROM `ext_projectview_mail_package` `t`
				JOIN `panel_domains` `d` ON `d`.`id` = `t`.`domainid`
				JOIN `panel_customers` `c` ON `c`.`customerid` = `d`.`customerid`
				JOIN `panel_admins` `a` ON `a`.`adminid` = `c`.`adminid`
				WHERE `t`.`status` = 'failed'
				  AND `d`.`parentdomainid` = 0
				  AND `d`.`isemaildomain` = 1
				  AND `d`.`deactivated` = 0
				  AND `d`.`aliasdomain` IS NULL
				  AND `d`.`id` <> `c`.`standardsubdomain`
				  AND `c`.`deactivated` = 0",
			default => null,
		};
		if ($sql === null) {
			return 0;
		}
		try {
			return (int)Database::query($sql)->fetchColumn();
		} catch (\Throwable $e) {
			return 0;
		}
	}

	/** A run ended without finishing its step (die(), fatal error): record it, with the last PHP error if there is one. */
	public static function abandoned(string $step, ?array $lastError): void
	{
		self::fail($step, 'the run ended in the middle of the step' . ($lastError ? ': ' . ($lastError['message'] ?? '') . ' (' . basename((string)($lastError['file'] ?? '')) . ':' . (int)($lastError['line'] ?? 0) . ')' : ''));
	}

	/** The step ended with an error: remember it (only rewritten if the message changes). Never throws. */
	public static function fail(string $step, string $message, ?int $now = null): void
	{
		try {
			$errors = self::stored();
			$message = self::clean($message);
			if (($errors[$step]['message'] ?? null) !== $message) {
				$errors[$step] = ['at' => $now ?? time(), 'message' => $message];
				Settings::Set(self::SETTING, json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT));
			}
		} catch (\Throwable $e) {
			// The cron's own log line stays; recording must not stop the other steps.
		}
	}

	/** The step ended well: forget its error. Never throws. */
	public static function ok(string $step): void
	{
		try {
			$errors = self::stored();
			if (isset($errors[$step])) {
				unset($errors[$step]);
				Settings::Set(self::SETTING, json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT));
			}
		} catch (\Throwable $e) {
		}
	}

	private static function stored(): array
	{
		$data = json_decode((string)Settings::Get(self::SETTING), true);

		return is_array($data) ? $data : [];
	}

	private static function label(string $step): string
	{
		return match ($step) {
			'subdomain_ssl' => Lang::t('Let\'s Encrypt for subdomains'),
			'mail_package' => Lang::t('Mail package'),
			'mail_sni' => Lang::t('Mail SNI'),
			'webmail_login' => Lang::t('Webmail direct login'),
			default => $step,
		};
	}

	/** One short line without HTML; long token-like strings are cut out, in case a command echoes a secret. */
	private static function clean(string $text): string
	{
		$text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');
		// Password hashes ($6$salt$hash) and long hex/base64 strings go; paths (with / and .) stay readable.
		$text = preg_replace('/\$[0-9a-z]+\$\S+/i', '[...]', $text) ?? '';
		$text = preg_replace('/(?<![\w.\/-])[A-Za-z0-9+\/=_-]{32,}(?![\w\/-]|\.\w)/', '[...]', $text) ?? '';

		return mb_substr($text, 0, 200);
	}
}
