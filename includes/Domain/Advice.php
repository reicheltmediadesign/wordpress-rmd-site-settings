<?php
/**
 * Security recommendations of the overview tab: turns plain facts about the
 * site into a list of findings. Free of WordPress; texts live in
 * Admin\Overview.
 *
 * @package RMD\SiteSettings
 */

namespace RMD\SiteSettings\Domain;

final class Advice {

	/** Something should be changed. */
	public const ACTION = 'action';

	/** Worth a look, no clear problem. */
	public const HINT = 'hint';

	public const OK = 'ok';

	/** Oldest PHP branch that still gets security fixes. */
	public const MIN_PHP = '8.2';

	private const ORDER = [
		self::ACTION => 0,
		self::HINT   => 1,
		self::OK     => 2,
	];

	/**
	 * @param array<string, mixed> $facts Keys: pending_updates, core_update, xmlrpc_off, app_passwords_available,
	 *                                    app_passwords_open_roles, app_passwords_existing, file_edit, debug,
	 *                                    debug_display, https, php_version, inactive_plugins, generator_hidden,
	 *                                    comments_mode, report_state.
	 * @return list<array{id: string, level: string, count: int}> Findings, the urgent ones first.
	 */
	public static function items( array $facts ): array {
		$flag  = static fn( string $key ): bool => ! empty( $facts[ $key ] );
		$count = static fn( string $key ): int => isset( $facts[ $key ] ) && is_numeric( $facts[ $key ] ) ? max( 0, (int) $facts[ $key ] ) : 0;

		$updates = $count( 'pending_updates' ) + ( $flag( 'core_update' ) ? 1 : 0 );
		$items   = [
			self::item( 'updates', $updates > 0 ? self::ACTION : self::OK, $updates ),
			self::item( 'xmlrpc', $flag( 'xmlrpc_off' ) ? self::OK : self::ACTION ),
			self::app_passwords( $flag( 'app_passwords_available' ), $count( 'app_passwords_open_roles' ), $count( 'app_passwords_existing' ) ),
			self::item( 'file_edit', $flag( 'file_edit' ) ? self::ACTION : self::OK ),
			self::item( 'debug', $flag( 'debug' ) ? ( $flag( 'debug_display' ) ? self::ACTION : self::HINT ) : self::OK ),
			self::item( 'https', $flag( 'https' ) ? self::OK : self::ACTION ),
			self::item( 'php', self::php_supported( $facts['php_version'] ?? null ) ? self::OK : self::ACTION ),
			self::item( 'inactive_plugins', $count( 'inactive_plugins' ) > 0 ? self::HINT : self::OK, $count( 'inactive_plugins' ) ),
			self::item( 'generator', $flag( 'generator_hidden' ) ? self::OK : self::HINT ),
			self::item( 'comments', Settings::MODE_OFF === ( $facts['comments_mode'] ?? Settings::MODE_OFF ) ? self::HINT : self::OK ),
			self::item( 'report', self::report( $facts['report_state'] ?? null ) ),
		];

		// usort is not stable before PHP 8.0, the plugin needs 8.1.
		usort( $items, static fn( array $a, array $b ): int => self::ORDER[ $a['level'] ] <=> self::ORDER[ $b['level'] ] );
		return $items;
	}

	/**
	 * @param list<array{id: string, level: string, count: int}> $items
	 * @return array{action: int, hint: int, ok: int}
	 */
	public static function summary( array $items ): array {
		$summary = [
			self::ACTION => 0,
			self::HINT   => 0,
			self::OK     => 0,
		];
		foreach ( $items as $item ) {
			++$summary[ $item['level'] ];
		}
		return $summary;
	}

	/**
	 * @param mixed $version PHP version.
	 */
	public static function php_supported( $version ): bool {
		return is_string( $version ) && version_compare( $version, self::MIN_PHP, '>=' );
	}

	/**
	 * Fine when nobody can use them. Otherwise: unused means they can simply
	 * be switched off, existing ones have to be checked first.
	 *
	 * @return array{id: string, level: string, count: int}
	 */
	private static function app_passwords( bool $available, int $open_roles, int $existing ): array {
		if ( ! $available || 0 === $open_roles ) {
			return self::item( 'app_passwords', self::OK, $existing );
		}
		return self::item( 'app_passwords', 0 === $existing ? self::ACTION : self::HINT, $existing );
	}

	/**
	 * @param mixed $state One of the states of Modules\Reporter.
	 */
	private static function report( $state ): string {
		if ( 'ready' === $state ) {
			return self::OK;
		}
		return 'invalid' === $state ? self::ACTION : self::HINT;
	}

	/**
	 * @return array{id: string, level: string, count: int}
	 */
	private static function item( string $id, string $level, int $count = 0 ): array {
		return [
			'id'    => $id,
			'level' => $level,
			'count' => $count,
		];
	}
}
