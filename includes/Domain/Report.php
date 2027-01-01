<?php
/**
 * The status report sent to the monitoring endpoint: key and address from
 * wp-config.php, the signature of a request and the shape of the payload
 * (version 1). The receiving side is the separate project rmd-site-monitor;
 * both must agree on sign() and payload().
 *
 * @package RMD\SiteSettings
 */

declare(strict_types=1);

namespace RMD\SiteSettings\Domain;

final class Report {

	public const VERSION = 1;

	public const TRIGGER_CRON   = 'cron';
	public const TRIGGER_UPDATE = 'update';
	public const TRIGGER_MANUAL = 'manual';
	public const TRIGGERS       = [ self::TRIGGER_CRON, self::TRIGGER_UPDATE, self::TRIGGER_MANUAL ];

	/** Values of RMD Backup WordPress this report understands. */
	private const BACKUP_SCHEDULES    = [ 'manual', 'hourly', 'daily', 'weekly', 'monthly' ];
	private const BACKUP_PARTS        = [ 'database', 'core', 'config', 'plugins', 'themes', 'uploads', 'content' ];
	private const BACKUP_STATUSES     = [ 'success', 'warning', 'error', 'cancelled', 'skipped' ];
	private const MAX_BACKUP_PROFILES = 20;

	/** Switches of WP Fastest Cache (keys of its option "WpFastestCache") by the name they have in the report. */
	private const CACHE_SWITCHES = [
		'enabled'         => 'wpFastestCacheStatus',
		'preload'         => 'wpFastestCachePreload',
		'logged_in'       => 'wpFastestCacheLoggedInUser',
		'mobile'          => 'wpFastestCacheMobile',
		'gzip'            => 'wpFastestCacheGzip',
		'browser_caching' => 'wpFastestCacheLBC',
		'disable_emojis'  => 'wpFastestCacheDisableEmojis',
		'minify_html'     => 'wpFastestCacheMinifyHtml',
		'minify_css'      => 'wpFastestCacheMinifyCss',
		'combine_css'     => 'wpFastestCacheCombineCss',
		'combine_js'      => 'wpFastestCacheCombineJs',
	];

	/** What is cleared on a new and on an updated post: report name => option key, known values (first = default of WP Fastest Cache). */
	private const CACHE_CLEAR = [
		'new_post'    => [ 'wpFastestCacheNewPost', [ 'all', 'homepage' ] ],
		'update_post' => [ 'wpFastestCacheUpdatePost', [ 'post', 'all' ] ],
	];

	/** Accepted by the endpoint. */
	public const RESULT_OK = 'ok';

	/** The endpoint could not be reached at all. */
	public const RESULT_ERROR = 'error';

	/** Answered, but with nothing this plugin knows. */
	public const RESULT_REJECTED = 'rejected';

	/** Answers of the endpoint that are stored as they are. */
	private const KNOWN_ANSWERS = [ self::RESULT_OK, 'bad_request', 'forbidden', 'clock_skew', 'too_large', 'invalid_payload', 'throttled' ];

	private const MESSAGE_MAX = 200;

	/** Seconds a request for a report may be old (or ahead, for clocks that differ). */
	public const REQUEST_TOLERANCE = 300;

	/** Site Health results worth reporting; "good" ones are left out. */
	private const HEALTH_STATUSES = [ 'critical', 'recommended' ];

	private const HEALTH_ISSUES_MAX = 100;

	/**
	 * Security recommendations of Domain\Advice that go into the report. Left
	 * out: what the report already says elsewhere (updates, HTTPS, PHP, debug
	 * mode) and the report itself.
	 */
	private const ADVICE_IDS    = [ 'xmlrpc', 'app_passwords', 'file_edit', 'inactive_plugins', 'generator', 'comments' ];
	private const ADVICE_LEVELS = [ Advice::ACTION, Advice::HINT, Advice::OK ];

	/**
	 * Splits the value of RMD_SS_REPORT_KEY ("<site id>.<secret>").
	 *
	 * @param mixed $raw Value of the constant.
	 * @return array{site: string, secret: string}|null Null when it is not a key.
	 */
	public static function parse_key( $raw ): ?array {
		if ( ! is_string( $raw ) || 1 !== preg_match( '/^([a-f0-9]{16})\.([A-Za-z0-9_-]{43})$/D', $raw, $match ) ) {
			return null;
		}
		return [
			'site'   => $match[1],
			'secret' => $match[2],
		];
	}

	/**
	 * Checks the value of RMD_SS_REPORT_URL. Reports only travel over HTTPS;
	 * plain HTTP is accepted for a local test endpoint alone.
	 *
	 * @param mixed $raw Value of the constant.
	 */
	public static function parse_endpoint( $raw ): ?string {
		if ( ! is_string( $raw ) || strlen( $raw ) > 300 || 1 === preg_match( '/[\x00-\x20\x7F]/', $raw ) ) {
			return null;
		}
		$parts  = parse_url( $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The domain layer is free of WordPress.
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		if ( 'https' === $scheme || ( 'http' === $scheme && in_array( $host, [ 'localhost', '127.0.0.1' ], true ) ) ) {
			return $raw;
		}
		return null;
	}

	public static function sign( string $secret, string $site, string $timestamp, string $nonce, string $body ): string {
		return hash_hmac( 'sha256', implode( "\n", [ 'rmd-report-v1', $site, $timestamp, $nonce, hash( 'sha256', $body ) ] ), $secret );
	}

	/**
	 * Signature of a request of the dashboard to send a report now. Another
	 * prefix than sign(), so the signature of a report is never one of a request.
	 */
	public static function sign_request( string $secret, string $site, string $timestamp, string $nonce ): string {
		return hash_hmac( 'sha256', implode( "\n", [ 'rmd-trigger-v1', $site, $timestamp, $nonce ] ), $secret );
	}

	/**
	 * Whether a request to send a report now comes from the dashboard: signed
	 * with the key of this site, recent, and newer than the last accepted one
	 * (so a recorded request cannot be sent again).
	 *
	 * @param array{site: string, secret: string} $key     As returned by parse_key().
	 * @param array<string, mixed>                $headers Keys site, timestamp, nonce, signature.
	 * @param int                                 $last    Timestamp of the last accepted request.
	 */
	public static function request_valid( array $key, array $headers, int $now, int $last ): bool {
		$site      = $headers['site'] ?? null;
		$timestamp = $headers['timestamp'] ?? null;
		$nonce     = $headers['nonce'] ?? null;
		$signature = $headers['signature'] ?? null;
		if ( ! is_string( $site ) || ! is_string( $timestamp ) || ! is_string( $nonce ) || ! is_string( $signature ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[1-9][0-9]{9,10}$/D', $timestamp ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $nonce ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $signature ) ) {
			return false;
		}
		// Compared for every request, so the answer does not tell which part was wrong.
		$valid = hash_equals( self::sign_request( $key['secret'], $key['site'], $timestamp, $nonce ), $signature );
		if ( ! $valid || ! hash_equals( $key['site'], $site ) ) {
			return false;
		}
		return abs( $now - (int) $timestamp ) <= self::REQUEST_TOLERANCE && (int) $timestamp > $last;
	}

	/**
	 * @param array{site: string, secret: string} $key   As returned by parse_key().
	 * @param string                              $nonce 32 hex characters, new for every request.
	 * @return array<string, string>
	 */
	public static function headers( array $key, string $body, int $timestamp, string $nonce ): array {
		return [
			'Content-Type'    => 'application/json',
			'X-RMD-Site'      => $key['site'],
			'X-RMD-Timestamp' => (string) $timestamp,
			'X-RMD-Nonce'     => $nonce,
			'X-RMD-Signature' => self::sign( $key['secret'], $key['site'], (string) $timestamp, $nonce, $body ),
		];
	}

	/**
	 * Builds the payload from what Modules\Reporter collected. Only the keys
	 * named here leave the site.
	 *
	 * @param array<string, mixed> $facts Sections site, wp, php, db, server, health, backup, cache, advice, agent and the rows of Modules\Updates::items() as plugins and themes.
	 * @return array<string, mixed>
	 */
	public static function payload( array $facts, int $now, string $trigger ): array {
		$section = static fn( string $key ): array => isset( $facts[ $key ] ) && is_array( $facts[ $key ] ) ? $facts[ $key ] : [];
		$site    = $section( 'site' );
		$wp      = $section( 'wp' );
		$php     = $section( 'php' );
		$db      = $section( 'db' );
		$server  = $section( 'server' );
		$health  = $section( 'health' );
		$backup  = $section( 'backup' );
		$agent   = $section( 'agent' );

		return [
			'v'            => self::VERSION,
			'generated_at' => $now,
			'trigger'      => in_array( $trigger, self::TRIGGERS, true ) ? $trigger : self::TRIGGER_CRON,
			'site'         => [
				'url'       => self::text( $site['url'] ?? null ),
				'name'      => self::text( $site['name'] ?? null ),
				'multisite' => ! empty( $site['multisite'] ),
				'language'  => self::text( $site['language'] ?? null ),
			],
			'wp'           => [
				'version' => self::text( $wp['version'] ?? null ),
				'update'  => self::text( $wp['update'] ?? null ),
				'debug'   => ! empty( $wp['debug'] ),
			],
			'php'          => [
				'version'      => self::text( $php['version'] ?? null ),
				'memory_limit' => self::text( $php['memory_limit'] ?? null ),
				'extensions'   => array_values( array_filter( (array) ( $php['extensions'] ?? [] ), 'is_string' ) ),
			],
			'db'           => [
				'type'    => self::text( $db['type'] ?? null ),
				'version' => self::text( $db['version'] ?? null ),
			],
			'server'       => [
				'https'       => ! empty( $server['https'] ),
				'disk_free'   => self::count( $server['disk_free'] ?? null ),
				'certificate' => self::certificate( $server['certificate'] ?? null ),
			],
			'plugins'      => self::items( $section( 'plugins' ), 'file' ),
			'themes'       => self::items( $section( 'themes' ), 'slug' ),
			'health'       => [
				'critical'    => self::count( $health['critical'] ?? null ),
				'recommended' => self::count( $health['recommended'] ?? null ),
				'checked_at'  => self::count( $health['checked_at'] ?? null ),
				'issues'      => self::parse_health( [ 'issues' => $health['issues'] ?? null ] )['issues'],
			],
			'backup'       => [
				'last_success' => self::count( $backup['last_success'] ?? null ),
				'timezone'     => self::text( $backup['timezone'] ?? null ),
				'profiles'     => isset( $backup['profiles'] ) && is_array( $backup['profiles'] ) ? array_values( $backup['profiles'] ) : [],
			],
			'cache'        => self::cache( $facts['cache'] ?? null ),
			'advice'       => self::advice( $facts['advice'] ?? null ),
			'agent'        => [
				'version' => self::text( $agent['version'] ?? null ),
			],
		];
	}

	/**
	 * The settings of WP Fastest Cache the dashboard compares with the
	 * recommended configuration: which switches are on and what is cleared for
	 * a new and an updated post. Reads that plugin's option defensively (a JSON
	 * object in which a switch that is on has a key) and takes nothing else:
	 * no exclude rules, no CDN settings, no paths.
	 *
	 * @param mixed $raw Option "WpFastestCache".
	 * @return array<string, bool|string|null>|null Null without stored settings.
	 */
	public static function cache_settings( $raw ): ?array {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$cache = [ 'plugin' => 'wp-fastest-cache' ];
		foreach ( self::CACHE_SWITCHES as $name => $key ) {
			$cache[ $name ] = isset( $data[ $key ] );
		}
		foreach ( self::CACHE_CLEAR as $name => [ $key, $types ] ) {
			$type           = $data[ $key . '_type' ] ?? null;
			$cache[ $name ] = isset( $data[ $key ] ) ? ( in_array( $type, $types, true ) ? $type : $types[0] ) : null;
		}
		return $cache;
	}

	/**
	 * @param mixed $raw Result of cache_settings().
	 * @return array<string, bool|string|null>|null
	 */
	private static function cache( $raw ): ?array {
		if ( ! is_array( $raw ) || 'wp-fastest-cache' !== ( $raw['plugin'] ?? null ) ) {
			return null;
		}
		$cache = [ 'plugin' => 'wp-fastest-cache' ];
		foreach ( array_keys( self::CACHE_SWITCHES ) as $name ) {
			$cache[ $name ] = ! empty( $raw[ $name ] );
		}
		foreach ( self::CACHE_CLEAR as $name => [ , $types ] ) {
			$cache[ $name ] = in_array( $raw[ $name ] ?? null, $types, true ) ? $raw[ $name ] : null;
		}
		return $cache;
	}

	/**
	 * How the security recommendations of the overview tab are met: which
	 * recommendation, its level and the number it is about (inactive plugins,
	 * existing application passwords). No names, no texts.
	 *
	 * @param mixed $items Result of Advice::items().
	 * @return list<array{id: string, level: string, count: int}>
	 */
	public static function advice( $items ): array {
		$list = [];
		foreach ( is_array( $items ) ? $items : [] as $item ) {
			$id = is_array( $item ) ? ( $item['id'] ?? null ) : null;
			if ( ! in_array( $id, self::ADVICE_IDS, true ) || isset( $list[ $id ] ) || ! in_array( $item['level'] ?? null, self::ADVICE_LEVELS, true ) ) {
				continue;
			}
			$list[ $id ] = [
				'id'    => $id,
				'level' => $item['level'],
				'count' => self::count( $item['count'] ?? null ) ?? 0,
			];
		}
		return array_values( $list );
	}

	/**
	 * Validity and issuer of the site's certificate, from what
	 * openssl_x509_parse() tells about it. Every value is null when the
	 * certificate could not be read. Nothing else of the certificate is taken.
	 *
	 * @param mixed $parsed Result of openssl_x509_parse(), or anything else when there is none.
	 * @return array{valid_from: ?int, valid_to: ?int, issuer: ?string}
	 */
	public static function certificate_facts( $parsed ): array {
		$parsed = is_array( $parsed ) ? $parsed : [];
		$issuer = is_array( $parsed['issuer'] ?? null ) ? $parsed['issuer'] : [];
		$name   = $issuer['O'] ?? $issuer['CN'] ?? null;
		$name   = is_array( $name ) ? reset( $name ) : $name;
		$name   = is_string( $name ) ? self::line( $name, 100 ) : '';
		return [
			'valid_from' => self::count( $parsed['validFrom_time_t'] ?? null ),
			'valid_to'   => self::count( $parsed['validTo_time_t'] ?? null ),
			'issuer'     => '' !== $name ? $name : null,
		];
	}

	/**
	 * @param mixed $raw Result of certificate_facts(); null when the site does not use HTTPS.
	 * @return array{valid_from: ?int, valid_to: ?int, issuer: ?string}|null
	 */
	private static function certificate( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$issuer = isset( $raw['issuer'] ) && is_string( $raw['issuer'] ) ? self::line( $raw['issuer'], 100 ) : '';
		return [
			'valid_from' => self::count( $raw['valid_from'] ?? null ),
			'valid_to'   => self::count( $raw['valid_to'] ?? null ),
			'issuer'     => '' !== $issuer ? $issuer : null,
		];
	}

	/**
	 * Counters of the stored Site Health result (transient
	 * "health-check-site-status-result", a JSON object).
	 *
	 * @param mixed $raw Value of the transient.
	 * @return array{critical: ?int, recommended: ?int}
	 */
	public static function health_counts( $raw ): array {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = is_array( $data ) ? $data : [];
		return [
			'critical'    => self::count( $data['critical'] ?? null ),
			'recommended' => self::count( $data['recommended'] ?? null ),
		];
	}

	/**
	 * One result of a Site Health test (as passed through the filter
	 * "site_status_test_result") reduced to what the report carries: which
	 * test, its headline and how serious it is. Null for passed tests.
	 *
	 * @param mixed $result Result of a test.
	 * @return array{test: string, label: string, status: string}|null
	 */
	public static function health_issue( $result ): ?array {
		if ( ! is_array( $result ) || ! in_array( $result['status'] ?? null, self::HEALTH_STATUSES, true ) ) {
			return null;
		}
		$label = isset( $result['label'] ) && is_string( $result['label'] ) ? self::line( $result['label'], 200 ) : '';
		$test  = isset( $result['test'] ) && is_string( $result['test'] ) ? self::line( $result['test'], 80 ) : '';
		if ( '' === $label && '' === $test ) {
			return null;
		}
		return [
			'test'   => $test,
			'label'  => '' !== $label ? $label : $test,
			'status' => $result['status'],
		];
	}

	/**
	 * Reads the stored findings of the last Site Health check (option
	 * "rmd_ss_health_issues").
	 *
	 * @param mixed $raw Raw option value.
	 * @return array{time: int, issues: list<array{test: string, label: string, status: string}>}
	 */
	public static function parse_health( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : [];
		$issues = [];
		foreach ( is_array( $raw['issues'] ?? null ) ? $raw['issues'] : [] as $entry ) {
			$issue = self::health_issue( $entry );
			if ( null !== $issue && count( $issues ) < self::HEALTH_ISSUES_MAX ) {
				$issues[] = $issue;
			}
		}
		return [
			'time'   => isset( $raw['time'] ) && is_int( $raw['time'] ) && $raw['time'] > 0 ? $raw['time'] : 0,
			'issues' => $issues,
		];
	}

	/**
	 * End of the latest successful run in the history of RMD Backup WordPress
	 * (option "rmd_bwp_runs", newest first); null without that plugin.
	 *
	 * @param mixed $runs Value of the option.
	 */
	public static function last_backup( $runs ): ?int {
		foreach ( is_array( $runs ) ? $runs : [] as $run ) {
			if ( is_array( $run ) && 'success' === ( $run['status'] ?? null ) && isset( $run['finished'] ) && is_numeric( $run['finished'] ) && (int) $run['finished'] > 0 ) {
				return (int) $run['finished'];
			}
		}
		return null;
	}

	/**
	 * The backup profiles of RMD Backup WordPress with their schedule and last
	 * run. Reads that plugin's options defensively and takes only what the
	 * overview of start times needs: no recipients, no exclude patterns, no
	 * archive names, no messages.
	 *
	 * @param mixed           $profiles Option "rmd_bwp_profiles".
	 * @param mixed           $runs     Option "rmd_bwp_runs", newest first.
	 * @param array<int|string, mixed> $next Time of the next planned run by profile id.
	 * @return list<array<string, mixed>>
	 */
	public static function backup_profiles( $profiles, $runs, array $next = [] ): array {
		$list = [];
		foreach ( is_array( $profiles ) ? $profiles : [] as $profile ) {
			if ( count( $list ) >= self::MAX_BACKUP_PROFILES ) {
				break;
			}
			$id = is_array( $profile ) && isset( $profile['id'] ) && is_string( $profile['id'] ) ? $profile['id'] : '';
			if ( ! preg_match( '/^[a-z0-9-]{1,40}$/', $id ) ) {
				continue;
			}
			$schedule = $profile['schedule'] ?? null;
			$time     = $profile['time'] ?? null;
			$name     = isset( $profile['name'] ) && is_string( $profile['name'] ) ? self::line( $profile['name'], 100 ) : '';
			$list[]   = [
				'id'       => $id,
				'name'     => '' !== $name ? $name : $id,
				'schedule' => in_array( $schedule, self::BACKUP_SCHEDULES, true ) ? $schedule : 'manual',
				'time'     => is_string( $time ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ? $time : null,
				'weekday'  => self::range( $profile['weekday'] ?? null, 1, 7 ),
				'monthday' => self::range( $profile['monthday'] ?? null, 1, 28 ),
				'parts'    => array_values( array_intersect( self::BACKUP_PARTS, is_array( $profile['parts'] ?? null ) ? $profile['parts'] : [] ) ),
				'remote'   => ! empty( $profile['remote'] ),
				'next'     => self::count( $next[ $id ] ?? null ),
				'last'     => self::last_run( $runs, $id ),
			];
		}
		return $list;
	}

	/**
	 * @param mixed $runs Option "rmd_bwp_runs", newest first.
	 * @return array{status: string, started: int|null, finished: int|null, size: int|null}|null
	 */
	private static function last_run( $runs, string $profile_id ): ?array {
		foreach ( is_array( $runs ) ? $runs : [] as $run ) {
			if ( ! is_array( $run ) || ( $run['profile'] ?? null ) !== $profile_id || ! in_array( $run['status'] ?? null, self::BACKUP_STATUSES, true ) ) {
				continue;
			}
			$number = static fn( $value ): ?int => is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;
			return [
				'status'   => $run['status'],
				'started'  => $number( $run['started'] ?? null ),
				'finished' => $number( $run['finished'] ?? null ),
				'size'     => $number( $run['size'] ?? null ),
			];
		}
		return null;
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private static function range( $value, int $min, int $max ): ?int {
		return is_numeric( $value ) && (int) $value >= $min && (int) $value <= $max ? (int) $value : null;
	}

	/**
	 * What to remember about an answer of the endpoint. Its body is never
	 * stored, only one of the known words.
	 */
	public static function result( int $http, string $body ): string {
		$word = trim( substr( $body, 0, 40 ) );
		if ( 200 === $http ) {
			return self::RESULT_OK === $word ? self::RESULT_OK : self::RESULT_REJECTED;
		}
		return self::RESULT_OK !== $word && in_array( $word, self::KNOWN_ANSWERS, true ) ? $word : self::RESULT_REJECTED;
	}

	/**
	 * @return array{time: int, result: string, http: int, message: string}
	 */
	public static function status( int $time, string $result, int $http = 0, string $message = '' ): array {
		$message = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $message ) );
		return [
			'time'    => max( 0, $time ),
			'result'  => $result,
			'http'    => max( 0, $http ),
			'message' => substr( $message, 0, self::MESSAGE_MAX ),
		];
	}

	/**
	 * Reads the stored result of the last attempt (option "rmd_ss_report_status").
	 *
	 * @param mixed $raw Raw option value.
	 * @return array{time: int, result: string, http: int, message: string}|null Null when nothing was sent yet.
	 */
	public static function parse_status( $raw ): ?array {
		if ( ! is_array( $raw ) || ! isset( $raw['time'], $raw['result'] ) || ! is_int( $raw['time'] ) || $raw['time'] <= 0 ) {
			return null;
		}
		$results = array_merge( self::KNOWN_ANSWERS, [ self::RESULT_ERROR, self::RESULT_REJECTED ] );
		if ( ! in_array( $raw['result'], $results, true ) ) {
			return null;
		}
		return self::status(
			$raw['time'],
			$raw['result'],
			isset( $raw['http'] ) && is_int( $raw['http'] ) ? $raw['http'] : 0,
			isset( $raw['message'] ) && is_string( $raw['message'] ) ? $raw['message'] : ''
		);
	}

	/**
	 * @param array<mixed> $rows   Rows of Modules\Updates::items().
	 * @param string       $id_key "file" for plugins, "slug" for themes.
	 * @return list<array<string, mixed>>
	 */
	private static function items( array $rows, string $id_key ): array {
		$items = [];
		foreach ( $rows as $row ) {
			$id = is_array( $row ) ? self::text( $row['id'] ?? null ) : null;
			if ( null === $id ) {
				continue;
			}
			$item = [
				$id_key       => $id,
				'name'        => self::text( $row['name'] ?? null ) ?? $id,
				'version'     => self::text( $row['version'] ?? null ),
				'active'      => ! empty( $row['active'] ),
				'update'      => self::text( $row['new_version'] ?? null ),
				'auto_update' => ! empty( $row['auto_update'] ),
			];
			if ( 'slug' === $id_key ) {
				$item['parent'] = self::text( $row['parent'] ?? null );
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Plain single-line text without markup, cut to $max bytes.
	 */
	private static function line( string $value, int $max ): string {
		$value = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $value ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- The domain layer is free of WordPress.
		return function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): ?string {
		return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : null;
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private static function count( $value ): ?int {
		if ( is_float( $value ) && $value >= 0 && $value < PHP_INT_MAX ) {
			return (int) $value;
		}
		return is_int( $value ) && $value >= 0 ? $value : null;
	}
}
