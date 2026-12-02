<?php

namespace Froxlor\Ext\ProjectView;

use Froxlor\Api\Commands\Domains;
use Froxlor\Cron\TaskId;
use Froxlor\Database\Database;
use Froxlor\System\Cronjob;
use PDO;

/**
 * Domains::update for a main domain, behaving like Froxlor's own domain form
 * with "apply special settings to subdomains" and "apply PHP configuration to
 * subdomains" unticked (Froxlor 2.3.18, Api/Commands/Domains.php).
 *
 * Domains::update writes the main domain's values onto every subdomain, also
 * for parameters that were not passed: phpsettingid, specialsettings,
 * ssl_specialsettings, include_specialsettings (depending on the two switches
 * above) and always phpenabled, openbasedir*, mod_fcgid_*, notryfiles, the log
 * flags, the TLS settings and deactivated. Project view actions (document
 * path, redirect, SSL) change none of these on the main domain, so nothing of
 * it may change on a subdomain either. All these columns are therefore read
 * before the update and written back afterwards with one UPDATE on exactly
 * those subdomain IDs, plus a vhost rebuild.
 *
 * Deliberately NOT kept, Froxlor's effect stays: customerid, adminid and
 * parentdomainid (not changeable here anyway), and ssl_redirect/letsencrypt,
 * which Froxlor resets on all subdomains when the main domain has no SSL IP
 * any more (a correct consequence: no SSL IP, no redirect, no certificate).
 *
 * Two runs on the same main domain are serialized with a MySQL lock, else the
 * second one would read the first one's half-written state as "before".
 *
 * Limit: a change of these fields on a subdomain by someone else between the
 * read and the write-back (one click, seconds) is reset. Froxlor's own domain
 * form does not take the lock, so it is not serialized against this class.
 */
class DomainUpdate
{
	/** Seconds a run waits for the lock of another run on the same main domain. */
	private const LOCK_TIMEOUT = 30;

	/** Subdomain columns (panel_domains) that Domains::update overwrites and that belong to the subdomain. */
	public const KEEP = [
		'specialsettings', 'ssl_specialsettings', 'include_specialsettings', 'phpsettingid',
		'phpenabled', 'openbasedir', 'openbasedir_path', 'mod_fcgid_starter', 'mod_fcgid_maxrequests',
		'notryfiles', 'writeaccesslog', 'writeerrorlog', 'override_tls', 'ssl_protocols',
		'ssl_cipher_list', 'tlsv13_cipher_list', 'ssl_honorcipherorder', 'ssl_sessiontickets', 'deactivated',
	];

	/**
	 * Pure: the KEEP fields whose value differs between the rows from before
	 * and after the update. Both are panel_domains rows keyed by column.
	 *
	 * @return array<string, mixed> column => value from before
	 */
	public static function changedFields(array $before, array $after): array
	{
		$changed = [];
		foreach (self::KEEP as $field) {
			if (array_key_exists($field, $before) && (string)($after[$field] ?? '') !== (string)$before[$field]) {
				$changed[$field] = $before[$field];
			}
		}

		return $changed;
	}

	/** Runs Domains::update with $params (including "id") and restores the subdomains afterwards. */
	public static function run(array $userinfo, array $params): void
	{
		$id = (int)$params['id'];
		self::locked('pv_domain_update_' . $id, static function () use ($userinfo, $params, $id): void {
			$before = self::subdomains($id);
			self::guarded(
				$id,
				static fn() => Domains::getLocal($userinfo, array_merge($params, ['phpsettingsforsubdomains' => 0]))->update(),
				static fn() => self::restore($id, $before)
			);
		});
	}

	/**
	 * Runs $fn while holding the MySQL lock $name (connection-bound: it ends with
	 * the request at the latest). Waiting longer than $wait seconds throws and
	 * does not run $fn. The lock is released after errors too; a failing
	 * release is logged and never hides the exception of $fn.
	 */
	public static function locked(string $name, callable $fn, int $wait = self::LOCK_TIMEOUT): void
	{
		$stmt = Database::prepare("SELECT GET_LOCK(:name, :wait)");
		Database::pexecute($stmt, ['name' => $name, 'wait' => $wait]);
		if ((int)$stmt->fetchColumn() !== 1) {
			throw new \Exception(Lang::t('Another change is still running. Please try again in a moment.'));
		}
		try {
			$fn();
		} finally {
			try {
				$release = Database::prepare("SELECT RELEASE_LOCK(:name)");
				Database::pexecute($release, ['name' => $name]);
			} catch (\Throwable $e) {
				error_log('project view: releasing lock ' . $name . ' failed: ' . $e->getMessage());
			}
		}
	}

	/**
	 * Runs $update, then $restore exactly once: in finally or, after a fatal
	 * error, at shutdown. A failing $restore is logged and never hides the
	 * exception of $update. (Separate from run() so it can be tested without Froxlor.)
	 */
	public static function guarded(int $id, callable $update, callable $restore): void
	{
		$done = false;
		$once = static function () use (&$done, $id, $restore): void {
			if ($done) {
				return;
			}
			$done = true;
			try {
				$restore();
			} catch (\Throwable $e) {
				error_log('project view: restoring subdomains of domain ' . $id . ' failed: ' . $e->getMessage());
			}
		};
		register_shutdown_function($once);
		try {
			$update();
		} finally {
			$once();
		}
	}

	/** @return array<int, array> subdomain rows by ID */
	private static function subdomains(int $parentid): array
	{
		$stmt = Database::prepare("SELECT * FROM `" . TABLE_PANEL_DOMAINS . "` WHERE `parentdomainid` = :id");
		Database::pexecute($stmt, ['id' => $parentid]);
		$rows = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$rows[(int)$row['id']] = $row;
		}

		return $rows;
	}

	private static function restore(int $parentid, array $before): void
	{
		$restored = false;
		foreach (self::subdomains($parentid) as $subid => $after) {
			if (!isset($before[$subid])) {
				continue;
			}
			$changed = self::changedFields($before[$subid], $after);
			if ($changed === []) {
				continue;
			}
			$set = [];
			foreach (array_keys($changed) as $field) {
				$set[] = "`" . $field . "` = :" . $field;
			}
			// Field names come from KEEP, never from input.
			$stmt = Database::prepare("UPDATE `" . TABLE_PANEL_DOMAINS . "` SET " . implode(', ', $set) . " WHERE `id` = :pv_id AND `parentdomainid` = :pv_parent");
			Database::pexecute($stmt, $changed + ['pv_id' => $subid, 'pv_parent' => $parentid]);
			$restored = true;
		}
		if ($restored) {
			Cronjob::inserttask(TaskId::REBUILD_VHOST);
		}
	}
}
