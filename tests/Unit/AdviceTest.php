<?php

namespace RMD\SiteSettings\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RMD\SiteSettings\Domain\Advice;

final class AdviceTest extends TestCase {

	/**
	 * @return array<string, mixed>
	 */
	private static function hardened(): array {
		return [
			'pending_updates'          => 0,
			'core_update'              => false,
			'xmlrpc_off'               => true,
			'app_passwords_available'  => true,
			'app_passwords_open_roles' => 0,
			'app_passwords_existing'   => 0,
			'file_edit'                => false,
			'debug'                    => false,
			'debug_display'            => false,
			'https'                    => true,
			'php_version'              => '8.3.1',
			'inactive_plugins'         => 0,
			'generator_hidden'         => true,
			'comments_mode'            => 'everywhere',
			'report_state'             => 'ready',
		];
	}

	/**
	 * @param array<string, mixed> $facts
	 * @return array<string, array{id: string, level: string, count: int}>
	 */
	private static function by_id( array $facts ): array {
		return array_column( Advice::items( $facts ), null, 'id' );
	}

	public function test_a_hardened_site_has_nothing_to_do(): void {
		$items = Advice::items( self::hardened() );

		$this->assertCount( 11, $items );
		$this->assertSame(
			[
				'action' => 0,
				'hint'   => 0,
				'ok'     => 11,
			],
			Advice::summary( $items )
		);
	}

	public function test_a_fresh_site_lists_actions_first(): void {
		$items = Advice::items( [] );

		$this->assertSame( 'action', $items[0]['level'] );
		$this->assertSame( 'ok', $items[ count( $items ) - 1 ]['level'] );
		$by_id = array_column( $items, 'level', 'id' );
		$this->assertSame( 'action', $by_id['xmlrpc'] );
		$this->assertSame( 'action', $by_id['https'] );
		$this->assertSame( 'action', $by_id['php'] );
		$this->assertSame( 'hint', $by_id['generator'] );
		$this->assertSame( 'hint', $by_id['comments'] );
		$this->assertSame( 'hint', $by_id['report'] );
		$this->assertSame( 'ok', $by_id['updates'] );
		$this->assertSame( 'ok', $by_id['file_edit'] );
	}

	public function test_updates_count_core_too(): void {
		$item = self::by_id(
			[
				'pending_updates' => 2,
				'core_update'     => true,
			] + self::hardened()
		)['updates'];

		$this->assertSame( 'action', $item['level'] );
		$this->assertSame( 3, $item['count'] );
	}

	public function test_application_passwords_depend_on_use(): void {
		$open = [ 'app_passwords_open_roles' => 3 ] + self::hardened();

		$this->assertSame( 'action', self::by_id( $open )['app_passwords']['level'] );
		$this->assertSame( 'hint', self::by_id( [ 'app_passwords_existing' => 2 ] + $open )['app_passwords']['level'] );
		$this->assertSame( 'ok', self::by_id( [ 'app_passwords_available' => false ] + $open )['app_passwords']['level'] );
	}

	public function test_debug_is_urgent_only_when_errors_are_shown(): void {
		$this->assertSame( 'hint', self::by_id( [ 'debug' => true ] + self::hardened() )['debug']['level'] );
		$this->assertSame(
			'action',
			self::by_id(
				[
					'debug'         => true,
					'debug_display' => true,
				] + self::hardened()
			)['debug']['level']
		);
	}

	public function test_php_and_report_states(): void {
		$this->assertTrue( Advice::php_supported( '8.2.0' ) );
		$this->assertFalse( Advice::php_supported( '8.1.30' ) );
		$this->assertFalse( Advice::php_supported( null ) );
		$this->assertSame( 'action', self::by_id( [ 'report_state' => 'invalid' ] + self::hardened() )['report']['level'] );
		$this->assertSame( 'hint', self::by_id( [ 'report_state' => 'off' ] + self::hardened() )['report']['level'] );
	}
}
