<?php
/**
 * Sends a signed status report to the monitoring endpoint: once a day, a
 * minute after updates and on demand
 * (admin-post.php?action=rmd_ss_send_report_now).
 *
 * The Site Health findings in the report come from an own daily event that
 * lets WordPress run its scheduled check a few minutes before the report and
 * remembers which tests did not pass. It is a separate event because the
 * check can take a while: if it fails, the report still goes out.
 *
 * The module has no switch in the settings. It works only when wp-config.php
 * defines RMD_SS_REPORT_URL and RMD_SS_REPORT_KEY, so neither the address nor
 * the key can be changed from the admin area. It only ever sends, and the
 * answer is reduced to a known word.
 *
 * The one thing the site accepts from outside is the request of the dashboard
 * to send the report now (handle_request()): a POST to the front page, signed
 * with the key of this site. It carries no data and changes nothing; requests
 * without a valid signature are not answered at all.
 *
 * @package RMD\SiteSettings
 */

namespace RMD\SiteSettings\Modules;

use RMD\SiteSettings\Admin\Overview;
use RMD\SiteSettings\Admin\SettingsPage;
use RMD\SiteSettings\Domain\Advice;
use RMD\SiteSettings\Domain\Report;
use RMD\SiteSettings\Plugin;
use RMD\SiteSettings\Settings;

defined( 'ABSPATH' ) || exit;

final class Reporter {

	public const HOOK   = 'rmd_ss_send_report';
	public const ACTION = 'rmd_ss_send_report_now';
	public const OPTION = 'rmd_ss_report_status';

	/** Query argument of a request of the dashboard to send the report now. */
	public const REQUEST_ARG = 'rmd-ss-report';

	/** Timestamp of the last accepted request. */
	public const REQUEST_OPTION = 'rmd_ss_report_request';

	public const HEALTH_HOOK   = 'rmd_ss_check_health';
	public const HEALTH_OPTION = 'rmd_ss_health_issues';

	/** Seconds between the Site Health check and the daily report. */
	private const HEALTH_LEAD = 600;

	public const STATE_OFF     = 'off';
	public const STATE_INVALID = 'invalid';
	public const STATE_READY   = 'ready';

	private const TIMEOUT = 10;

	/** Seconds to wait for this site's own TLS answer when reading the certificate. */
	private const CERTIFICATE_TIMEOUT = 5;

	public static function init(): void {
		add_action( 'init', [ self::class, 'schedule' ] );
		register_deactivation_hook( RMD_SS_FILE, [ self::class, 'unschedule' ] );

		if ( self::STATE_READY !== self::state() ) {
			return;
		}
		add_action( self::HOOK, [ self::class, 'send' ] );
		add_action( 'init', [ self::class, 'handle_request' ] );
		add_action( self::HEALTH_HOOK, [ self::class, 'check_health' ] );
		add_action( 'upgrader_process_complete', [ self::class, 'after_update' ], 20, 0 );
		// A changed backup schedule should reach the overview without waiting a day.
		add_action( 'update_option_rmd_bwp_profiles', [ self::class, 'after_update' ], 20, 0 );
		// The same for the settings of WP Fastest Cache, which the overview compares with the recommended ones.
		add_action( 'add_option_WpFastestCache', [ self::class, 'after_update' ], 20, 0 );
		add_action( 'update_option_WpFastestCache', [ self::class, 'after_update' ], 20, 0 );
		// And for the own settings, which decide most of the security recommendations in the report.
		add_action( 'add_option_' . Settings::OPTION, [ self::class, 'after_update' ], 20, 0 );
		add_action( 'update_option_' . Settings::OPTION, [ self::class, 'after_update' ], 20, 0 );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
	}

	/**
	 * Off without the constants (and on the sub-sites of a network: the main
	 * site reports), invalid when they are defined but unusable.
	 */
	public static function state(): string {
		if ( ! defined( 'RMD_SS_REPORT_URL' ) && ! defined( 'RMD_SS_REPORT_KEY' ) ) {
			return self::STATE_OFF;
		}
		if ( null === self::endpoint() || null === self::key() ) {
			return self::STATE_INVALID;
		}
		return is_main_site() ? self::STATE_READY : self::STATE_OFF;
	}

	public static function endpoint(): ?string {
		return defined( 'RMD_SS_REPORT_URL' ) ? Report::parse_endpoint( constant( 'RMD_SS_REPORT_URL' ) ) : null;
	}

	/**
	 * @return array{time: int, result: string, http: int, message: string}|null
	 */
	public static function status(): ?array {
		return Report::parse_status( get_option( self::OPTION ) );
	}

	/**
	 * Time of the next daily report; 0 if none is planned.
	 */
	public static function next_run(): int {
		return (int) wp_next_scheduled( self::HOOK, [ Report::TRIGGER_CRON ] );
	}

	public static function schedule(): void {
		$scheduled = self::next_run() > 0;
		$health    = (int) wp_next_scheduled( self::HEALTH_HOOK );
		if ( self::STATE_READY !== self::state() ) {
			if ( $scheduled || $health > 0 ) {
				self::unschedule();
			}
			return;
		}
		if ( ! $scheduled ) {
			// Not at once and not at the same minute on every site.
			wp_schedule_event( time() + self::HEALTH_LEAD + wp_rand( 60, HOUR_IN_SECONDS ), 'daily', self::HOOK, [ Report::TRIGGER_CRON ] );
		}
		if ( 0 === $health ) {
			wp_schedule_event( max( time() + 30, self::next_run() - self::HEALTH_LEAD ), 'daily', self::HEALTH_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
		wp_unschedule_hook( self::HEALTH_HOOK );
	}

	/**
	 * Lets WordPress run its scheduled Site Health check (which also refreshes
	 * the counters) and stores the tests that did not pass. Only the headline
	 * of a test is kept, not its description.
	 */
	public static function check_health(): void {
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			return;
		}
		$issues  = [];
		$collect = static function ( $result ) use ( &$issues ) {
			$issue = Report::health_issue( $result );
			if ( null !== $issue ) {
				$issues[] = $issue;
			}
			return $result;
		};

		add_filter( 'site_status_test_result', $collect, PHP_INT_MAX );
		try {
			\WP_Site_Health::get_instance()->wp_cron_scheduled_check();
		} catch ( \Throwable $e ) {
			// A broken test of another plugin must not hide the others: report it as a finding.
			$issues[] = [
				'test'   => 'rmd_ss_check_failed',
				'label'  => 'Site Health check stopped: ' . $e->getMessage(),
				'status' => 'recommended',
			];
		} finally {
			remove_filter( 'site_status_test_result', $collect, PHP_INT_MAX );
		}

		update_option(
			self::HEALTH_OPTION,
			[
				'time'   => time(),
				'issues' => $issues,
			],
			false
		);
	}

	/**
	 * The dashboard asks for the report now (for sites whose WP-Cron rarely
	 * runs, or to see a change at once): POST /?rmd-ss-report=1 with the headers
	 * X-RMD-Site, X-RMD-Timestamp, X-RMD-Nonce and X-RMD-Signature.
	 *
	 * Nothing of the request is used but these headers, and nothing happens
	 * but the usual report to the address from wp-config.php. Without a valid
	 * signature the request is ignored and WordPress goes on as for any other
	 * request, so the site does not even tell that it would listen.
	 */
	public static function handle_request(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Not a form: the request is authenticated by its signature.
		if ( ! isset( $_GET[ self::REQUEST_ARG ] ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		// phpcs:enable
		$key = self::key();
		if ( null === $key ) {
			return;
		}
		$headers = [];
		foreach ( [ 'site', 'timestamp', 'nonce', 'signature' ] as $name ) {
			$value            = $_SERVER[ 'HTTP_X_RMD_' . strtoupper( $name ) ] ?? null;
			$headers[ $name ] = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : null;
		}
		$now = time();
		if ( ! Report::request_valid( $key, $headers, $now, (int) get_option( self::REQUEST_OPTION, 0 ) ) ) {
			return;
		}
		// Stored before sending: the same request cannot start a second report.
		update_option( self::REQUEST_OPTION, (int) $headers['timestamp'], false );

		$status = self::send( Report::TRIGGER_MANUAL );
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo Report::RESULT_OK === $status['result'] ? 'ok' : 'error';
		exit;
	}

	/**
	 * Updates finish with a cleared update cache; the report follows a minute
	 * later so it does not slow the update down.
	 */
	public static function after_update(): void {
		if ( ! wp_next_scheduled( self::HOOK, [ Report::TRIGGER_UPDATE ] ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK, [ Report::TRIGGER_UPDATE ] );
		}
	}

	/**
	 * Schedule and last runs of RMD Backup WordPress, read from its options
	 * and its planned events; empty without that plugin.
	 *
	 * @return array<string, mixed>
	 */
	private static function backup(): array {
		$stored = get_option( 'rmd_bwp_profiles' );
		$runs   = get_option( 'rmd_bwp_runs' );
		$next   = [];
		foreach ( is_array( $stored ) ? $stored : [] as $profile ) {
			if ( is_array( $profile ) && isset( $profile['id'] ) && is_string( $profile['id'] ) ) {
				$planned = wp_next_scheduled( 'rmd_bwp_scheduled', [ $profile['id'] ] );
				if ( false !== $planned ) {
					$next[ $profile['id'] ] = (int) $planned;
				}
			}
		}
		return [
			'last_success' => Report::last_backup( $runs ),
			'timezone'     => wp_timezone_string(),
			'profiles'     => Report::backup_profiles( $stored, $runs, $next ),
		];
	}

	/**
	 * Validity and issuer of the certificate this site presents at its own
	 * address: a TLS handshake with the site itself, nothing is requested. The
	 * certificate is not verified, so an expired one can still be read and
	 * reported. Null without HTTPS; empty values when the host does not let the
	 * site reach itself.
	 *
	 * @return array{valid_from: ?int, valid_to: ?int, issuer: ?string}|null
	 */
	private static function certificate(): ?array {
		$home = wp_parse_url( home_url() );
		if ( ! is_array( $home ) || 'https' !== ( $home['scheme'] ?? '' ) || empty( $home['host'] ) ) {
			return null;
		}
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			return Report::certificate_facts( null );
		}
		$context = stream_context_create(
			[
				'ssl' => [
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'peer_name'         => $home['host'],
				],
			]
		);
		$socket  = @stream_socket_client( 'ssl://' . $home['host'] . ':' . (int) ( $home['port'] ?? 443 ), $code, $message, self::CERTIFICATE_TIMEOUT, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may block the loopback connection; the value is optional.
		if ( false === $socket ) {
			return Report::certificate_facts( null );
		}
		$certificate = stream_context_get_params( $socket )['options']['ssl']['peer_certificate'] ?? null;
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A network socket, not a file.
		return Report::certificate_facts( null === $certificate ? null : openssl_x509_parse( $certificate ) );
	}

	/**
	 * Collects, signs and sends the report and stores how it went.
	 *
	 * @param string $trigger One of Report::TRIGGERS.
	 * @return array{time: int, result: string, http: int, message: string}
	 */
	public static function send( $trigger = Report::TRIGGER_CRON ): array {
		$now      = time();
		$endpoint = self::endpoint();
		$key      = self::key();
		if ( null === $endpoint || null === $key || ! is_main_site() ) {
			return Report::status( $now, Report::RESULT_ERROR, 0, 'Not configured.' );
		}

		$body = wp_json_encode( Report::payload( self::collect(), $now, is_string( $trigger ) ? $trigger : Report::TRIGGER_CRON ) );
		if ( false === $body ) {
			$status = Report::status( $now, Report::RESULT_ERROR, 0, 'The report could not be encoded.' );
		} else {
			$response = wp_remote_post(
				$endpoint,
				[
					'timeout'     => self::TIMEOUT,
					'redirection' => 0,
					'headers'     => Report::headers( $key, $body, $now, bin2hex( random_bytes( 16 ) ) ),
					'body'        => $body,
				]
			);
			if ( is_wp_error( $response ) ) {
				$status = Report::status( $now, Report::RESULT_ERROR, 0, $response->get_error_message() );
			} else {
				$http   = (int) wp_remote_retrieve_response_code( $response );
				$status = Report::status( $now, Report::result( $http, (string) wp_remote_retrieve_body( $response ) ), $http );
			}
		}

		update_option( self::OPTION, $status, false );
		return $status;
	}

	public static function handle(): void {
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'rmd-site-settings' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ACTION );

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- The Site Health check makes loopback requests and can take longer than the default limit.
		}
		self::check_health();
		$status = self::send( Report::TRIGGER_MANUAL );
		wp_safe_redirect(
			SettingsPage::url(
				[
					'tab'           => 'security',
					'rmd_ss_notice' => Report::RESULT_OK === $status['result'] ? 'report_sent' : 'report_failed',
				]
			)
		);
		exit;
	}

	/**
	 * @return array{site: string, secret: string}|null
	 */
	private static function key(): ?array {
		return defined( 'RMD_SS_REPORT_KEY' ) ? Report::parse_key( constant( 'RMD_SS_REPORT_KEY' ) ) : null;
	}

	/**
	 * Counters of WordPress and the findings of the last own check.
	 *
	 * @return array{critical: ?int, recommended: ?int, checked_at: ?int, issues: list<array{test: string, label: string, status: string}>}
	 */
	private static function health(): array {
		$stored = Report::parse_health( get_option( self::HEALTH_OPTION ) );
		$counts = Report::health_counts( get_transient( 'health-check-site-status-result' ) );
		return [
			'critical'    => $counts['critical'],
			'recommended' => $counts['recommended'],
			'checked_at'  => $stored['time'] > 0 ? $stored['time'] : null,
			'issues'      => $stored['issues'],
		];
	}

	/**
	 * Everything the report is built from. Technical data only: no users,
	 * e-mail addresses, content, paths or keys.
	 *
	 * @return array<string, mixed>
	 */
	private static function collect(): array {
		global $wpdb;

		// Right after an update WordPress has no update information; ask again so the report is complete.
		if ( false === get_site_transient( 'update_plugins' ) ) {
			wp_update_plugins();
		}
		if ( false === get_site_transient( 'update_themes' ) ) {
			wp_update_themes();
		}

		$items = Updates::items();
		foreach ( $items['themes'] as $index => $row ) {
			$parent                              = wp_get_theme( $row['id'] )->parent();
			$items['themes'][ $index ]['parent'] = $parent ? $parent->get_stylesheet() : null;
		}

		$core        = get_site_transient( 'update_core' );
		$offer       = is_object( $core ) && isset( $core->updates[0] ) && is_object( $core->updates[0] ) ? $core->updates[0] : null;
		$core_update = null !== $offer && 'upgrade' === ( $offer->response ?? '' ) && isset( $offer->current ) && version_compare( (string) $offer->current, wp_get_wp_version(), '>' ) ? (string) $offer->current : null;

		$disk_free = function_exists( 'disk_free_space' ) ? @disk_free_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may forbid it; the value is optional.

		return [
			'site'    => [
				'url'       => home_url(),
				'name'      => get_bloginfo( 'name' ),
				'multisite' => is_multisite(),
				'language'  => get_locale(),
			],
			'wp'      => [
				'version' => wp_get_wp_version(),
				'update'  => $core_update,
				'debug'   => defined( 'WP_DEBUG' ) && WP_DEBUG,
			],
			'php'     => [
				'version'      => PHP_VERSION,
				'memory_limit' => (string) ini_get( 'memory_limit' ),
				'extensions'   => get_loaded_extensions(),
			],
			'db'      => [
				'type'    => false !== stripos( (string) $wpdb->db_server_info(), 'mariadb' ) ? 'MariaDB' : 'MySQL',
				'version' => (string) $wpdb->db_version(),
			],
			'server'  => [
				'https'       => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
				'disk_free'   => false === $disk_free ? null : $disk_free,
				'certificate' => self::certificate(),
			],
			'plugins' => $items['plugins'],
			'themes'  => $items['themes'],
			'health'  => self::health(),
			'backup'  => self::backup(),
			'cache'   => Report::cache_settings( get_option( 'WpFastestCache' ) ),
			'advice'  => Advice::items( Overview::facts() ),
			'agent'   => [
				'version' => RMD_SS_VERSION,
			],
		];
	}
}
