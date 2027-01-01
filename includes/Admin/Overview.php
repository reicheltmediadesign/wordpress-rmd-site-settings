<?php
/**
 * Overview tab of Settings → Site settings: security recommendations and the
 * settings of all tabs at a glance. Read-only; every row links to the place
 * where the setting is changed.
 *
 * @package RMD\SiteSettings
 */

namespace RMD\SiteSettings\Admin;

use RMD\SiteSettings\Domain\Advice;
use RMD\SiteSettings\Domain\MenuAccess;
use RMD\SiteSettings\Domain\Settings as SettingsData;
use RMD\SiteSettings\Modules\AppPasswords;
use RMD\SiteSettings\Modules\Reporter;
use RMD\SiteSettings\Modules\Updates;
use RMD\SiteSettings\Modules\Xmlrpc;
use RMD\SiteSettings\Settings;

defined( 'ABSPATH' ) || exit;

final class Overview {

	public static function render(): void {
		$facts = self::facts();
		$items = Advice::items( $facts );

		self::render_summary( Advice::summary( $items ) );
		self::render_advice( $items, $facts );
		self::render_settings( $facts );
	}

	/**
	 * What Domain\Advice needs to know about the site. Reads stored values
	 * only, no network access. Also the source of the recommendations in the
	 * status report (Modules\Reporter).
	 *
	 * @return array<string, mixed>
	 */
	public static function facts(): array {
		$updates  = Updates::items();
		$pending  = 0;
		$inactive = 0;
		foreach ( $updates['plugins'] as $plugin ) {
			$pending  += '' !== $plugin['new_version'] ? 1 : 0;
			$inactive += $plugin['active'] ? 0 : 1;
		}
		foreach ( $updates['themes'] as $theme ) {
			$pending += '' !== $theme['new_version'] ? 1 : 0;
		}

		$core = get_site_transient( 'update_core' );
		$core = is_object( $core ) && isset( $core->updates[0] ) && is_object( $core->updates[0] ) && 'upgrade' === ( $core->updates[0]->response ?? '' );

		$blocked    = Settings::section( 'app_passwords' )['disabled_roles'];
		$open_roles = count( array_diff( array_map( 'strval', array_keys( wp_roles()->get_names() ) ), $blocked ) );

		return [
			'pending_updates'          => $pending,
			'core_update'              => $core,
			'xmlrpc_off'               => (bool) Settings::section( 'xmlrpc' )['disable'] || Xmlrpc::enforced_elsewhere(),
			'xmlrpc_elsewhere'         => Xmlrpc::enforced_elsewhere(),
			'app_passwords_available'  => wp_is_application_passwords_available(),
			'app_passwords_open_roles' => $open_roles,
			'app_passwords_existing'   => count( AppPasswords::entries() ),
			'file_edit'                => ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ),
			'debug'                    => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'debug_display'            => defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ),
			'https'                    => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
			'php_version'              => PHP_VERSION,
			'inactive_plugins'         => $inactive,
			'generator_hidden'         => (bool) Settings::section( 'head' )['generator'],
			'comments_mode'            => Settings::section( 'comments' )['mode'],
			'report_state'             => Reporter::state(),
		];
	}

	/**
	 * @param array{action: int, hint: int, ok: int} $summary
	 */
	private static function render_summary( array $summary ): void {
		if ( 0 === $summary[ Advice::ACTION ] && 0 === $summary[ Advice::HINT ] ) {
			$class = 'rmd-ss-overview-summary-ok';
			$text  = __( 'Nothing to do: all checks of this overview are fine.', 'rmd-site-settings' );
		} else {
			$class = $summary[ Advice::ACTION ] > 0 ? 'rmd-ss-overview-summary-action' : 'rmd-ss-overview-summary-hint';
			$text  = sprintf(
				/* translators: 1: number of recommendations, 2: number of hints, 3: number of checks that are fine */
				__( '%1$d to change, %2$d to check, %3$d fine.', 'rmd-site-settings' ),
				$summary[ Advice::ACTION ],
				$summary[ Advice::HINT ],
				$summary[ Advice::OK ]
			);
		}
		printf( '<p class="rmd-ss-overview-summary %s">%s</p>', esc_attr( $class ), esc_html( $text ) );
	}

	/**
	 * @param list<array{id: string, level: string, count: int}> $items
	 * @param array<string, mixed>                               $facts
	 */
	private static function render_advice( array $items, array $facts ): void {
		$levels = [
			Advice::ACTION => __( 'Change', 'rmd-site-settings' ),
			Advice::HINT   => __( 'Check', 'rmd-site-settings' ),
			Advice::OK     => __( 'Fine', 'rmd-site-settings' ),
		];

		echo '<h2>' . esc_html__( 'Security recommendations', 'rmd-site-settings' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'What should still be switched off or changed on this site. The overview only reads; follow the link in a row to change something.', 'rmd-site-settings' ) . '</p>';
		echo '<table class="widefat striped rmd-ss-overview"><thead><tr>';
		foreach ( [ __( 'Status', 'rmd-site-settings' ), __( 'Topic', 'rmd-site-settings' ), __( 'Current state', 'rmd-site-settings' ), __( 'Recommendation', 'rmd-site-settings' ) ] as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$text = self::advice_text( $item, $facts );
			echo '<tr>';
			printf( '<td><span class="rmd-ss-level rmd-ss-level-%s">%s</span></td>', esc_attr( $item['level'] ), esc_html( $levels[ $item['level'] ] ) );
			echo '<th scope="row">' . esc_html( $text['topic'] ) . '</th>';
			echo '<td>' . esc_html( $text['state'] ) . '</td>';
			echo '<td>' . esc_html( $text['advice'] );
			if ( '' !== $text['url'] && Advice::OK !== $item['level'] ) {
				printf( ' <a href="%s">%s</a>', esc_url( $text['url'] ), esc_html( $text['link'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * @param array{id: string, level: string, count: int} $item
	 * @param array<string, mixed>                         $facts
	 * @return array{topic: string, state: string, advice: string, url: string, link: string}
	 */
	private static function advice_text( array $item, array $facts ): array {
		$ok     = Advice::OK === $item['level'];
		$count  = $item['count'];
		$tab    = static fn( string $key ): string => SettingsPage::url( [ 'tab' => $key ] );
		$open   = __( 'Open the tab', 'rmd-site-settings' );
		$config = __( 'This is set in wp-config.php.', 'rmd-site-settings' );
		$none   = __( 'Nothing to do.', 'rmd-site-settings' );

		switch ( $item['id'] ) {
			case 'updates':
				return [
					'topic'  => __( 'Updates', 'rmd-site-settings' ),
					/* translators: %d: number of pending updates */
					'state'  => $ok ? __( 'Everything is up to date.', 'rmd-site-settings' ) : sprintf( _n( '%d update is pending.', '%d updates are pending.', $count, 'rmd-site-settings' ), $count ),
					'advice' => $ok ? $none : __( 'Install the updates; outdated plugins are the most common way into a site.', 'rmd-site-settings' ),
					'url'    => self_admin_url( 'update-core.php' ),
					'link'   => __( 'Open updates', 'rmd-site-settings' ),
				];
			case 'xmlrpc':
				return [
					'topic'  => __( 'XML-RPC', 'rmd-site-settings' ),
					'state'  => $ok ? ( ! empty( $facts['xmlrpc_elsewhere'] ) ? __( 'Switched off by a must-use plugin or another plugin.', 'rmd-site-settings' ) : __( 'Switched off.', 'rmd-site-settings' ) ) : __( 'xmlrpc.php answers requests.', 'rmd-site-settings' ),
					'advice' => $ok ? $none : __( 'Switch it off unless Jetpack or an app publishes via XML-RPC; it is a common target for password guessing.', 'rmd-site-settings' ),
					'url'    => $tab( 'xmlrpc' ),
					'link'   => $open,
				];
			case 'app_passwords':
				if ( empty( $facts['app_passwords_available'] ) ) {
					$state = __( 'Switched off for the whole site.', 'rmd-site-settings' );
				} elseif ( 0 === (int) $facts['app_passwords_open_roles'] ) {
					$state = __( 'Switched off for all roles.', 'rmd-site-settings' );
				} else {
					$state = sprintf(
						/* translators: 1: number of roles, 2: number of existing application passwords */
						__( 'Allowed for %1$d roles, %2$d exist.', 'rmd-site-settings' ),
						(int) $facts['app_passwords_open_roles'],
						$count
					);
				}
				return [
					'topic'  => __( 'Application passwords', 'rmd-site-settings' ),
					'state'  => $state,
					'advice' => $ok ? $none : ( Advice::ACTION === $item['level'] ? __( 'Nobody uses them: switch them off for all roles.', 'rmd-site-settings' ) : __( 'Check whether the existing ones are still needed, delete the rest and switch off the roles that need none.', 'rmd-site-settings' ) ),
					'url'    => $tab( 'security' ),
					'link'   => $open,
				];
			case 'file_edit':
				return [
					'topic'  => __( 'File editor', 'rmd-site-settings' ),
					'state'  => $ok ? __( 'Plugin and theme files cannot be edited in the admin area.', 'rmd-site-settings' ) : __( 'Administrators can edit plugin and theme files in the admin area.', 'rmd-site-settings' ),
					'advice' => $ok ? $none : __( 'Define DISALLOW_FILE_EDIT as true, so a stolen login cannot change code.', 'rmd-site-settings' ) . ' ' . $config,
					'url'    => '',
					'link'   => '',
				];
			case 'debug':
				return [
					'topic'  => __( 'Debug mode', 'rmd-site-settings' ),
					'state'  => $ok ? __( 'WP_DEBUG is off.', 'rmd-site-settings' ) : ( Advice::ACTION === $item['level'] ? __( 'WP_DEBUG is on and errors are shown to visitors.', 'rmd-site-settings' ) : __( 'WP_DEBUG is on, errors are not shown.', 'rmd-site-settings' ) ),
					'advice' => $ok ? $none : __( 'Switch WP_DEBUG off on a live site; error messages reveal paths and plugin details.', 'rmd-site-settings' ) . ' ' . $config,
					'url'    => '',
					'link'   => '',
				];
			case 'https':
				return [
					'topic'  => __( 'HTTPS', 'rmd-site-settings' ),
					'state'  => $ok ? __( 'The site address uses HTTPS.', 'rmd-site-settings' ) : __( 'The site address does not use HTTPS.', 'rmd-site-settings' ),
					'advice' => $ok ? $none : __( 'Set up a certificate and change the site address to https://; logins are sent unencrypted otherwise.', 'rmd-site-settings' ),
					'url'    => self_admin_url( 'options-general.php' ),
					'link'   => __( 'Open general settings', 'rmd-site-settings' ),
				];
			case 'php':
				return [
					'topic'  => __( 'PHP version', 'rmd-site-settings' ),
					'state'  => PHP_VERSION,
					/* translators: %s: PHP version */
					'advice' => $ok ? $none : sprintf( __( 'Switch the hosting to PHP %s or newer; this version no longer gets security fixes.', 'rmd-site-settings' ), Advice::MIN_PHP ),
					'url'    => '',
					'link'   => '',
				];
			case 'inactive_plugins':
				return [
					'topic'  => __( 'Inactive plugins', 'rmd-site-settings' ),
					/* translators: %d: number of inactive plugins */
					'state'  => $ok ? __( 'None.', 'rmd-site-settings' ) : sprintf( _n( '%d plugin is installed but not active.', '%d plugins are installed but not active.', $count, 'rmd-site-settings' ), $count ),
					'advice' => $ok ? $none : __( 'Delete what is not needed; the files of an inactive plugin can still be reached and attacked.', 'rmd-site-settings' ),
					'url'    => self_admin_url( 'plugins.php?plugin_status=inactive' ),
					'link'   => __( 'Open plugins', 'rmd-site-settings' ),
				];
			case 'generator':
				return [
					'topic'  => __( 'WordPress version', 'rmd-site-settings' ),
					'state'  => $ok ? __( 'Hidden in the page source and feeds.', 'rmd-site-settings' ) : __( 'Visible in the page source and feeds.', 'rmd-site-settings' ),
					'advice' => $ok ? $none : __( 'Remove the generator tag.', 'rmd-site-settings' ),
					'url'    => $tab( 'head' ),
					'link'   => $open,
				];
			case 'comments':
				return [
					'topic'  => __( 'Comments', 'rmd-site-settings' ),
					'state'  => $ok ? ( SettingsData::MODE_EVERYWHERE === $facts['comments_mode'] ? __( 'Switched off everywhere.', 'rmd-site-settings' ) : __( 'Switched off for selected post types.', 'rmd-site-settings' ) ) : __( 'Comments follow the WordPress settings.', 'rmd-site-settings' ),
					'advice' => $ok ? $none : __( 'If the site does not use comments, switch them off; open comment forms attract spam.', 'rmd-site-settings' ),
					'url'    => $tab( 'comments' ),
					'link'   => $open,
				];
			default:
				return [
					'topic'  => __( 'Status report', 'rmd-site-settings' ),
					'state'  => $ok ? __( 'Active.', 'rmd-site-settings' ) : ( Advice::ACTION === $item['level'] ? __( 'Set up, but address or key are not valid.', 'rmd-site-settings' ) : __( 'Not set up.', 'rmd-site-settings' ) ),
					'advice' => $ok ? $none : ( Advice::ACTION === $item['level'] ? __( 'Correct RMD_SS_REPORT_URL and RMD_SS_REPORT_KEY.', 'rmd-site-settings' ) . ' ' . $config : __( 'Without the report this site is missing in the maintenance overview.', 'rmd-site-settings' ) ),
					'url'    => $tab( 'security' ),
					'link'   => $open,
				];
		}
	}

	/**
	 * The settings of the other tabs in one table.
	 *
	 * @param array<string, mixed> $facts
	 */
	private static function render_settings( array $facts ): void {
		$head     = Settings::section( 'head' );
		$admin    = Settings::section( 'admin' );
		$access   = Settings::section( 'access' );
		$comments = [
			SettingsData::MODE_OFF        => __( 'WordPress settings apply', 'rmd-site-settings' ),
			SettingsData::MODE_EVERYWHERE => __( 'Switched off everywhere', 'rmd-site-settings' ),
			SettingsData::MODE_POST_TYPES => __( 'Switched off for selected post types', 'rmd-site-settings' ),
		];
		$hidden   = count( array_filter( [ $admin['welcome_panel'], $admin['events_news'], $admin['quick_draft'] ] ) );
		$menus    = count( array_filter( Settings::section( 'menus' )['roles'], static fn( $level ): bool => MenuAccess::NONE !== $level ) );
		$grants   = count( array_filter( $access['post_types'] ) ) + count( array_filter( $access['pages'] ) );

		$rows = [
			'comments' => [ __( 'Comments', 'rmd-site-settings' ), $comments[ $facts['comments_mode'] ] ?? $comments[ SettingsData::MODE_OFF ] ],
			'xmlrpc'   => [ __( 'XML-RPC', 'rmd-site-settings' ), ! empty( $facts['xmlrpc_off'] ) ? __( 'Switched off', 'rmd-site-settings' ) : __( 'Active', 'rmd-site-settings' ) ],
			/* translators: 1: number of removed entries, 2: number of entries that can be removed */
			'head'     => [ __( 'Page head', 'rmd-site-settings' ), sprintf( __( '%1$d of %2$d entries removed', 'rmd-site-settings' ), count( array_filter( $head ) ), count( $head ) ) ],
			'admin'    => [
				__( 'Admin area', 'rmd-site-settings' ),
				sprintf(
					/* translators: 1: "shown" or "hidden", 2: number of hidden dashboard widgets */
					__( 'Support widget %1$s, %2$d of 3 WordPress widgets hidden', 'rmd-site-settings' ),
					$admin['support_widget'] ? __( 'shown', 'rmd-site-settings' ) : __( 'hidden', 'rmd-site-settings' ),
					$hidden
				) . ( '' !== $admin['footer_text'] ? ', ' . __( 'own footer text', 'rmd-site-settings' ) : '' ),
			],
			/* translators: %d: number of roles */
			'menus'    => [ __( 'Menus', 'rmd-site-settings' ), 0 === $menus ? __( 'No additional role has access', 'rmd-site-settings' ) : sprintf( _n( '%d additional role has access', '%d additional roles have access', $menus, 'rmd-site-settings' ), $menus ) ],
			/* translators: %d: number of post types and admin pages */
			'access'   => [ __( 'Admin access', 'rmd-site-settings' ), 0 === $grants ? __( 'Nothing granted', 'rmd-site-settings' ) : sprintf( _n( '%d post type or admin page granted to further roles', '%d post types or admin pages granted to further roles', $grants, 'rmd-site-settings' ), $grants ) ],
			'security' => [
				__( 'Security', 'rmd-site-settings' ),
				sprintf(
					/* translators: 1: number of roles without application passwords, 2: "active" or "not set up" */
					__( 'Application passwords off for %1$d roles, status report %2$s', 'rmd-site-settings' ),
					count( Settings::section( 'app_passwords' )['disabled_roles'] ),
					Reporter::STATE_READY === $facts['report_state'] ? __( 'active', 'rmd-site-settings' ) : __( 'not set up', 'rmd-site-settings' )
				),
			],
		];

		echo '<h2>' . esc_html__( 'Settings at a glance', 'rmd-site-settings' ) . '</h2>';
		echo '<table class="widefat striped rmd-ss-overview rmd-ss-overview-settings"><tbody>';
		foreach ( $rows as $tab => [ $label, $state ] ) {
			printf(
				'<tr><th scope="row"><a href="%s">%s</a></th><td>%s</td></tr>',
				esc_url( SettingsPage::url( [ 'tab' => $tab ] ) ),
				esc_html( $label ),
				esc_html( $state )
			);
		}
		echo '</tbody></table>';
	}
}
