<?php
/**
 * Sends a signed status report to the monitoring endpoint: once a day, a
 * minute after updates and on demand
 * (admin-post.php?action=rmd_ss_send_report_now).
 *
 * The module has no switch in the settings. It works only when wp-config.php
 * defines RMD_SS_REPORT_URL and RMD_SS_REPORT_KEY, so neither the address nor
 * the key can be changed from the admin area. It only ever sends: there is no
 * endpoint on this site, and the answer is reduced to a known word.
 *
 * @package RMD\SiteSettings
 */

namespace RMD\SiteSettings\Modules;

use RMD\SiteSettings\Admin\SettingsPage;
use RMD\SiteSettings\Domain\Report;
use RMD\SiteSettings\Plugin;

defined( 'ABSPATH' ) || exit;

final class Reporter {

	public const HOOK   = 'rmd_ss_send_report';
	public const ACTION = 'rmd_ss_send_report_now';
	public const OPTION = 'rmd_ss_report_status';

	public const STATE_OFF     = 'off';
	public const STATE_INVALID = 'invalid';
	public const STATE_READY   = 'ready';

	private const TIMEOUT = 10;

	public static function init(): void {
		add_action( 'init', [ self::class, 'schedule' ] );
		register_deactivation_hook( RMD_SS_FILE, [ self::class, 'unschedule' ] );

		if ( self::STATE_READY !== self::state() ) {
			return;
		}
		add_action( self::HOOK, [ self::class, 'send' ] );
		add_action( 'upgrader_process_complete', [ self::class, 'after_update' ], 20, 0 );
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
		if ( self::STATE_READY !== self::state() ) {
			if ( $scheduled ) {
				self::unschedule();
			}
			return;
		}
		if ( ! $scheduled ) {
			// Not at once and not at the same minute on every site.
			wp_schedule_event( time() + wp_rand( 60, HOUR_IN_SECONDS ), 'daily', self::HOOK, [ Report::TRIGGER_CRON ] );
		}
	}

	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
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
				'https'     => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
				'disk_free' => false === $disk_free ? null : $disk_free,
			],
			'plugins' => $items['plugins'],
			'themes'  => $items['themes'],
			'health'  => Report::health_counts( get_transient( 'health-check-site-status-result' ) ),
			'backup'  => [
				'last_success' => Report::last_backup( get_option( 'rmd_bwp_runs' ) ),
			],
			'agent'   => [
				'version' => RMD_SS_VERSION,
			],
		];
	}
}
