<?php

/**
 * Roundcube plugin of the Froxlor Project View: opens a mailbox from a signed
 * one-time link, without the mailbox password.
 *
 * Installed, configured and activated by the Project View cron (see
 * Froxlor\Ext\ProjectView\WebmailLogin) — do not edit by hand.
 *
 * The link carries the mailbox address, an expiry (60 seconds) and a nonce,
 * signed with Ed25519; this plugin only holds the public key. A valid link
 * logs in with a random dummy password, and for this session IMAP, SMTP and
 * ManageSieve authenticate as the Dovecot master user with the mailbox as SASL
 * authorization identity. All other sessions are left alone.
 */
class froxlor_project_view_login extends rcube_plugin
{
	private const PARAMETER = 'froxlor_project_view_login';
	private const NONCE_PREFIX = 'froxlor_project_view_login_';
	private const MAX_VALIDITY = 120;

	/** Mailbox of a verified link in this request. */
	private ?string $pending = null;

	public function init()
	{
		$this->load_config();

		// Sessions opened by a link keep the master credentials for every request.
		if (!empty($_SESSION[self::PARAMETER])) {
			$this->useMaster();
		}

		$this->add_hook('startup', [$this, 'startup']);
		$this->add_hook('authenticate', [$this, 'authenticate']);
		$this->add_hook('login_after', [$this, 'login_after']);
	}

	public function startup($args)
	{
		$param = $_GET[self::PARAMETER] ?? null;
		if (!is_string($param) || $param === '') {
			return $args;
		}

		$rcmail = rcmail::get_instance();
		$data = self::verify($param, (string)$rcmail->config->get(self::PARAMETER . '_public_key'), time());
		// Any problem: the normal login page, no details.
		if ($data === null) {
			return $args;
		}

		// The link is for this mailbox, not for whoever is logged in: end that
		// session and start again, because its storage connection is already
		// set up for the old login. The nonce is only used on the second round.
		if (!empty($_SESSION['user_id'])) {
			$rcmail->kill_session();
			$uri = (string)($_SERVER['REQUEST_URI'] ?? '');
			if (preg_match('#^/(?![/\\\\])\S*$#D', $uri)) {
				header('Location: ' . $uri);
				exit;
			}
			return $args;
		}

		if (!self::consume((string)$rcmail->config->get('temp_dir'), $data['n'], time())) {
			return $args;
		}

		$this->pending = $data['u'];
		$args['task'] = 'login';
		$args['action'] = 'login';

		return $args;
	}

	public function authenticate($args)
	{
		if ($this->pending === null) {
			return $args;
		}

		$this->useMaster();
		$args['user'] = $this->pending;
		// Never the master password: Roundcube keeps this in the session.
		$args['pass'] = bin2hex(random_bytes(16));
		$args['valid'] = true;
		$args['cookiecheck'] = false;

		return $args;
	}

	public function login_after($args)
	{
		if ($this->pending !== null) {
			$_SESSION[self::PARAMETER] = true;
			$this->pending = null;
		}

		return $args;
	}

	private function useMaster(): void
	{
		$config = rcube::get_instance()->config;
		$user = (string)$config->get(self::PARAMETER . '_master_user');
		$password = (string)$config->get(self::PARAMETER . '_master_password');
		foreach (['imap', 'smtp', 'managesieve'] as $service) {
			$config->set($service . '_auth_cid', $user);
			$config->set($service . '_auth_pw', $password);
			// LOGIN cannot carry an authorization identity.
			$config->set($service . '_auth_type', 'PLAIN');
		}
	}

	/**
	 * Checks signature, structure and expiry of a link parameter.
	 *
	 * @return array{u:string, e:int, n:string}|null null for anything wrong
	 */
	public static function verify(string $param, string $publicB64, int $now): ?array
	{
		$parts = explode('.', $param, 2);
		$public = base64_decode($publicB64, true);
		if (count($parts) !== 2 || $public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			return null;
		}
		$signature = self::decode($parts[1]);
		if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
			|| !sodium_crypto_sign_verify_detached($signature, $parts[0], $public)) {
			return null;
		}

		$data = json_decode((string)self::decode($parts[0]), true);
		if (!is_array($data) || !is_string($data['u'] ?? null) || !is_int($data['e'] ?? null)
			|| !is_string($data['n'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $data['n'])
			|| $data['e'] < $now || $data['e'] > $now + self::MAX_VALIDITY
			|| strlen($data['u']) > 254 || !filter_var($data['u'], FILTER_VALIDATE_EMAIL)) {
			return null;
		}

		return ['u' => $data['u'], 'e' => $data['e'], 'n' => $data['n']];
	}

	/**
	 * Uses a nonce exactly once. Creating the file exclusively is atomic, so
	 * two parallel requests with the same link cannot both pass. Old markers
	 * (long past the link's validity) are removed along the way.
	 */
	public static function consume(string $dir, string $nonce, int $now): bool
	{
		$dir = rtrim($dir, '/');
		if ($dir === '' || !is_dir($dir) || !preg_match('/^[0-9a-f]{32}$/D', $nonce)) {
			return false;
		}
		foreach (glob($dir . '/' . self::NONCE_PREFIX . '*') ?: [] as $file) {
			if (is_file($file) && $now - (int)@filemtime($file) > 3600) {
				@unlink($file);
			}
		}
		$handle = @fopen($dir . '/' . self::NONCE_PREFIX . $nonce, 'x');
		if ($handle === false) {
			return false;
		}
		fclose($handle);

		return true;
	}

	private static function decode(string $text)
	{
		return base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
	}
}
