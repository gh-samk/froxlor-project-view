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
 * for parameters that were not passed. Most of that is wanted inheritance and
 * stays as in Froxlor (phpenabled, openbasedir*, mod_fcgid_*, notryfiles, log
 * flags, TLS settings: Froxlor always copies them, there is no switch).
 * Only these are different:
 * - specialsettings, ssl_specialsettings, include_specialsettings: Froxlor
 *   copies them from the main domain, or empties them when
 *   specialsettingsforsubdomains is 0 (default: system.apply_specialsettings_default).
 * - phpsettingid: copied unless phpsettingsforsubdomains is 0; we pass 0, so
 *   KEEP is only a safeguard.
 * Project view actions never mean to change subdomains, so these columns are
 * read before the update and written back afterwards with one UPDATE on
 * exactly those subdomain IDs, plus a vhost rebuild.
 *
 * Limit: a change of these fields on a subdomain by someone else between the
 * read and the write-back (one click, seconds) is reset.
 */
class DomainUpdate
{
	/** Subdomain columns that Domains::update overwrites and that belong to the subdomain. */
	public const KEEP = ['specialsettings', 'ssl_specialsettings', 'include_specialsettings', 'phpsettingid'];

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
		$before = self::subdomains($id);
		self::guarded(
			$id,
			static fn() => Domains::getLocal($userinfo, array_merge($params, ['phpsettingsforsubdomains' => 0]))->update(),
			static fn() => self::restore($id, $before)
		);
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
