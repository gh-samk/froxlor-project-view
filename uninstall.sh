#!/usr/bin/env bash
#
# Removes Project View from a Froxlor installation.
#
#   ./uninstall.sh /var/www/froxlor            remove the files only
#   ./uninstall.sh /var/www/froxlor --purge    additionally drop the extension's tables
#   ./uninstall.sh /var/www/froxlor --force    delete the files even if the teardown script
#                                              (migrations/remove.php) could not run; only the
#                                              default mail/webmail paths are still checked
#
# The webmail direct login (Dovecot master user, Roundcube plugin) is taken
# down by migrations/remove.php, which runs from here.
#
# Without --purge the assignments are kept: whoever removes the extension
# only temporarily does not lose any work.
#
# Run as root, files are deleted as the owner of the Froxlor directory (see
# install.sh and scripts/privileges.sh).

set -euo pipefail
umask 022

TARGET="${1:-}"
PURGE=0
FORCE=0
for opt in "${@:2}"; do
	case "$opt" in
		--purge) PURGE=1 ;;
		--force) FORCE=1 ;;
		*) echo "Unknown option: $opt" >&2; exit 1 ;;
	esac
done

if [[ -z "$TARGET" ]] || [[ ! -f "$TARGET/lib/init.php" ]]; then
	echo "Usage: ./uninstall.sh <froxlor-directory> [--purge] [--force]" >&2
	exit 1
fi
TARGET="$(cd "${TARGET%/}" && pwd -P)"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"

FILES=(
	"admin_projects.php"
	"admin_projects_return.php"
	"actions/admin/settings/190.ext.projectview.php"
	"lib/navigation/00.ext.projectview.php"
	"lib/navigation/50.ext.projectview.php"
	"lib/tablelisting/admin/tablelisting.ext.projectview.php"
	"lib/Froxlor/Ext/ProjectView"
	"templates/ProjectView"
)

# shellcheck source=scripts/privileges.sh
. "$HERE/scripts/privileges.sh"

as_owner() { "$@"; }
if [[ $EUID -eq 0 ]]; then
	bad="$(untrusted_component "$HERE/uninstall.sh" "${SUDO_UID:-}")"
	if [[ -n "$bad" ]]; then
		echo "ERROR: the package is not safe to run as root: $bad is a link or" >&2
		echo "owned/writable by another user. Clone it outside any web root (e.g. /opt)." >&2
		exit 1
	fi
	OWNER_UID="$(file_uid "$TARGET")"
	OWNER_GID="$(file_gid "$TARGET")"
	if [[ "$OWNER_UID" != "0" ]]; then
		as_owner() { drop_to "$OWNER_UID" "$OWNER_GID" "$@"; }
	else
		# Root deletes itself only where nobody else can plant links.
		for path in "${FILES[@]}"; do
			unsafe="$(untrusted_component "$(dirname "$TARGET/$path")")"
			if [[ -n "$unsafe" && -e "$TARGET/$path" ]]; then
				echo "ERROR: $TARGET belongs to root, but $unsafe is a link or owned/writable" >&2
				echo "by another user or group. Remove the files by hand." >&2
				exit 1
			fi
		done
	fi
fi

# A symbolic link among the parent directories would redirect rm -rf
# elsewhere. The last component itself may be a link: rm removes the link,
# not its target.
parents_safe() {
	local rel="$1" current="$TARGET" part
	IFS='/' read -r -a parts <<< "$(dirname "$rel")"
	for part in "${parts[@]}"; do
		[[ "$part" == "." ]] && continue
		current="$current/$part"
		[[ -L "$current" ]] && return 1
	done
	return 0
}

# Mail SNI and the webmail master access can only be taken down by remove.php, as root. If that did not
# happen, deleting the files would leave them live (master password included): stop instead. Checked for the
# default paths; remove.php itself checks the configured Roundcube path.
abort_if_live() {
	local leftover
	for leftover in /etc/postfix/froxlor-project-view-sni /etc/dovecot/conf.d/99-zz-froxlor-project-view-sni.conf \
		/etc/dovecot/conf.d/98-froxlor-project-view-sni.conf /etc/dovecot/conf.d/98-froxlor-project-view-master.conf \
		/etc/dovecot/froxlor-project-view-master-users /var/lib/roundcube/plugins/froxlor_project_view_login; do
		if [[ -e "$leftover" || -L "$leftover" ]]; then
			echo "ERROR: $leftover is still set up and was not taken down ($1). Fix that and run this script again; the files stay in place." >&2
			exit 1
		fi
	done
}
[[ $EUID -ne 0 ]] && abort_if_live "not started as root"
REMOVE_OK=0

echo "Database, customer sites and mail configuration (first: cron jobs off, then taken down, then the files)"
if [[ -L "$TARGET/lib/userdata.inc.php" ]]; then
	echo "  ERROR: lib/userdata.inc.php is a symbolic link; it is not read." >&2
	echo "  Run by hand: DELETE FROM cronjobs_run WHERE module = 'ext/projectview';" >&2
elif command -v php >/dev/null 2>&1 && [[ -r "$TARGET/lib/userdata.inc.php" ]]; then
	# The output contains paths from customer data: strip control characters.
	REMOVE_OPTS=()
	[[ $PURGE -eq 1 ]] && REMOVE_OPTS+=(--purge)
	# On a failure the files stay: the cron jobs may still be registered and would find no classes.
	if ! php "$HERE/migrations/remove.php" "$TARGET" "${REMOVE_OPTS[@]+"${REMOVE_OPTS[@]}"}" </dev/null 2>&1 | sanitize_output; then
		echo "  ERROR: the teardown did not finish (see above); the files stay in place. Fix the error and run this script again." >&2
		exit 1
	fi
	REMOVE_OK=1
else
	echo "  Credentials not readable or php missing — please run by hand:" >&2
	echo "    DELETE FROM cronjobs_run WHERE module = 'ext/projectview';" >&2
fi

if [[ $REMOVE_OK -eq 0 ]]; then
	if [[ $FORCE -eq 0 ]]; then
		echo "ERROR: the teardown script (migrations/remove.php) did not run, so cron jobs, mail SNI and the webmail master access are not taken down. The files stay in place." >&2
		echo "Fix the cause (php, readable lib/userdata.inc.php) and run again, or use --force to delete the files anyway." >&2
		exit 1
	fi
	abort_if_live "the teardown script did not run"
fi

echo
echo "Removing files"
for path in "${FILES[@]}"; do
	if [[ -e "$TARGET/$path" || -L "$TARGET/$path" ]]; then
		if ! parents_safe "$path"; then
			echo "  SKIPPED (symbolic link in the path): $path" >&2
			continue
		fi
		as_owner rm -rf -- "${TARGET:?}/$path" </dev/null
		echo "  removed: $path"
	fi
done
# lib/Froxlor/Ext/ is shared with other extensions: only remove it when empty.
if [[ -d "$TARGET/lib/Froxlor/Ext" && ! -L "$TARGET/lib/Froxlor/Ext" ]] \
	&& [[ -z "$(ls -A "$TARGET/lib/Froxlor/Ext" 2>/dev/null)" ]]; then
	as_owner rmdir "$TARGET/lib/Froxlor/Ext" </dev/null >/dev/null 2>&1 || true
fi

if [[ -d "$TARGET/cache" && ! -L "$TARGET/cache" ]]; then
	as_owner find "$TARGET/cache" -mindepth 1 -maxdepth 1 -type d -exec rm -rf {} + </dev/null 2>/dev/null || true
fi

echo
echo "Done. WordPress backups below the configured backup directory"
echo "(default /var/backups/froxlor-project-view/) are kept; nobody deletes them automatically."
