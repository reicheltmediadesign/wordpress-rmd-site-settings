<?php
/**
 * @package RMD\SiteSettings
 */

declare(strict_types=1);

namespace RMD\SiteSettings\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RMD\SiteSettings\Domain\Advice;
use RMD\SiteSettings\Domain\Report;

final class ReportTest extends TestCase {

	private const KEY = '0123456789abcdef.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA-_';

	public function test_key_is_split_and_anything_else_refused(): void {
		$this->assertSame(
			[
				'site'   => '0123456789abcdef',
				'secret' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA-_',
			],
			Report::parse_key( self::KEY )
		);
		$this->assertNull( Report::parse_key( '' ) );
		$this->assertNull( Report::parse_key( null ) );
		$this->assertNull( Report::parse_key( '0123456789abcdef.short' ) );
		$this->assertNull( Report::parse_key( self::KEY . "\n" ) );
		$this->assertNull( Report::parse_key( strtoupper( self::KEY ) ) );
	}

	public function test_endpoint_must_be_https_except_for_a_local_test(): void {
		$this->assertSame( 'https://monitor.example/ingest.php', Report::parse_endpoint( 'https://monitor.example/ingest.php' ) );
		$this->assertSame( 'http://127.0.0.1:8791/ingest.php', Report::parse_endpoint( 'http://127.0.0.1:8791/ingest.php' ) );
		$this->assertSame( 'http://localhost/ingest.php', Report::parse_endpoint( 'http://localhost/ingest.php' ) );
		$this->assertNull( Report::parse_endpoint( 'http://monitor.example/ingest.php' ) );
		$this->assertNull( Report::parse_endpoint( 'https://user:pass@monitor.example/' ) );
		$this->assertNull( Report::parse_endpoint( 'ftp://monitor.example/' ) );
		$this->assertNull( Report::parse_endpoint( "https://monitor.example/\r\nX-Injected: 1" ) );
		$this->assertNull( Report::parse_endpoint( 'monitor.example' ) );
		$this->assertNull( Report::parse_endpoint( [] ) );
	}

	public function test_signature_matches_the_documented_format(): void {
		$body     = '{"v":1}';
		$expected = hash_hmac( 'sha256', "rmd-report-v1\n0123456789abcdef\n1766650000\n" . str_repeat( 'a', 32 ) . "\n" . hash( 'sha256', $body ), 'secret' );

		$this->assertSame( $expected, Report::sign( 'secret', '0123456789abcdef', '1766650000', str_repeat( 'a', 32 ), $body ) );

		$headers = Report::headers( (array) Report::parse_key( self::KEY ), $body, 1766650000, str_repeat( 'a', 32 ) );
		$this->assertSame( '0123456789abcdef', $headers['X-RMD-Site'] );
		$this->assertSame( '1766650000', $headers['X-RMD-Timestamp'] );
		$this->assertSame( 64, strlen( $headers['X-RMD-Signature'] ) );
	}

	public function test_payload_contains_only_the_known_fields(): void {
		$payload = Report::payload(
			[
				'site'    => [
					'url'         => 'https://example.test',
					'name'        => 'Example',
					'admin_email' => 'admin@example.test',
				],
				'wp'      => [
					'version' => '6.9',
					'update'  => null,
					'debug'   => false,
				],
				'php'     => [
					'version'    => '8.3.1',
					'extensions' => [ 'curl', 7, 'json' ],
				],
				'server'  => [
					'https'       => true,
					'disk_free'   => 1234.0,
					'certificate' => [
						'valid_from' => 1700000000,
						'valid_to'   => 1707776000,
						'issuer'     => "Let's <b>Encrypt</b>",
						'subject'    => 'example.org',
					],
				],
				'plugins' => [
					[
						'id'          => 'akismet/akismet.php',
						'name'        => 'Akismet',
						'version'     => '5.3',
						'active'      => true,
						'known'       => true,
						'new_version' => '5.4',
						'auto_update' => false,
						'slug'        => 'akismet',
						'release'     => null,
					],
					[ 'name' => 'No id' ],
				],
				'themes'  => [
					[
						'id'          => 'child',
						'name'        => 'Child',
						'version'     => '1.0',
						'active'      => true,
						'new_version' => '',
						'parent'      => 'parent',
					],
				],
				'users'   => [ 'admin' ],
			],
			1766650000,
			'nonsense'
		);

		$this->assertSame( 1, $payload['v'] );
		$this->assertSame( 'cron', $payload['trigger'] );
		$this->assertArrayNotHasKey( 'users', $payload );
		$this->assertArrayNotHasKey( 'admin_email', $payload['site'] );
		$this->assertSame( [ 'curl', 'json' ], $payload['php']['extensions'] );
		$this->assertSame( 1234, $payload['server']['disk_free'] );
		$this->assertSame(
			[
				'valid_from' => 1700000000,
				'valid_to'   => 1707776000,
				'issuer'     => "Let's Encrypt",
			],
			$payload['server']['certificate']
		);
		$this->assertCount( 1, $payload['plugins'] );
		$this->assertSame(
			[
				'file'        => 'akismet/akismet.php',
				'name'        => 'Akismet',
				'version'     => '5.3',
				'active'      => true,
				'update'      => '5.4',
				'auto_update' => false,
			],
			$payload['plugins'][0]
		);
		$this->assertNull( $payload['themes'][0]['update'] );
		$this->assertSame( 'parent', $payload['themes'][0]['parent'] );
		$this->assertNull( $payload['backup']['last_success'] );
	}

	public function test_health_counters_and_last_backup_are_read_defensively(): void {
		$this->assertSame(
			[
				'critical'    => 1,
				'recommended' => 4,
			],
			Report::health_counts( '{"good":12,"recommended":4,"critical":1}' )
		);
		$this->assertSame(
			[
				'critical'    => null,
				'recommended' => null,
			],
			Report::health_counts( false )
		);

		$runs = [
			[
				'id'       => 'c',
				'status'   => 'error',
				'finished' => 300,
			],
			[
				'id'       => 'b',
				'status'   => 'success',
				'finished' => 200,
			],
			[
				'id'       => 'a',
				'status'   => 'success',
				'finished' => 100,
			],
		];
		$this->assertSame( 200, Report::last_backup( $runs ) );
		$this->assertNull( Report::last_backup( false ) );
		$this->assertNull( Report::last_backup( [ 'broken' ] ) );
	}

	public function test_backup_profiles_carry_schedule_and_last_run_only(): void {
		$profiles = [
			[
				'id'               => 'full',
				'name'             => "Full <b>backup</b>\n",
				'schedule'         => 'daily',
				'time'             => '03:00',
				'weekday'          => 1,
				'monthday'         => 31,
				'parts'            => [ 'database', 'uploads', 'secret' ],
				'remote'           => true,
				'notify_email'     => 'someone@example.com',
				'exclude_patterns' => [ '/private/' ],
			],
			[
				'id'       => 'files',
				'name'     => '',
				'schedule' => 'yearly',
				'time'     => '25:00',
			],
			[ 'id' => 'Not Valid' ],
			'broken',
		];
		$runs     = [
			[
				'id'       => 'r3',
				'profile'  => 'full',
				'status'   => 'warning',
				'started'  => 1000,
				'finished' => 1600,
				'size'     => 5000,
				'archive'  => 'x.zip',
				'message'  => 'secret',
			],
			[
				'id'       => 'r2',
				'profile'  => 'full',
				'status'   => 'success',
				'started'  => 10,
				'finished' => 20,
			],
			[
				'id'      => 'r1',
				'profile' => 'files',
				'status'  => 'nonsense',
			],
		];

		$list = Report::backup_profiles(
			$profiles,
			$runs,
			[
				'full'  => 9000,
				'files' => 'soon',
			]
		);

		$this->assertCount( 2, $list );
		$this->assertSame(
			[
				'id'       => 'full',
				'name'     => 'Full backup',
				'schedule' => 'daily',
				'time'     => '03:00',
				'weekday'  => 1,
				'monthday' => null,
				'parts'    => [ 'database', 'uploads' ],
				'remote'   => true,
				'next'     => 9000,
				'last'     => [
					'status'   => 'warning',
					'started'  => 1000,
					'finished' => 1600,
					'size'     => 5000,
				],
			],
			$list[0]
		);
		$this->assertSame( 'files', $list[1]['name'] );
		$this->assertSame( 'manual', $list[1]['schedule'] );
		$this->assertNull( $list[1]['time'] );
		$this->assertNull( $list[1]['next'] );
		$this->assertNull( $list[1]['last'] );

		$this->assertSame( [], Report::backup_profiles( false, false ) );
		$payload = Report::payload(
			[
				'backup' => [
					'timezone' => 'Europe/Berlin',
					'profiles' => $list,
				],
			],
			1,
			'cron'
		);
		$this->assertSame( 'Europe/Berlin', $payload['backup']['timezone'] );
		$this->assertSame( 'full', $payload['backup']['profiles'][0]['id'] );
	}

	public function test_certificate_carries_validity_and_issuer_only(): void {
		$facts = Report::certificate_facts(
			[
				'subject'          => [ 'CN' => 'example.org' ],
				'issuer'           => [
					'C'  => 'US',
					'O'  => "Let's Encrypt",
					'CN' => 'R11',
				],
				'validFrom_time_t' => 1700000000,
				'validTo_time_t'   => 1707776000,
				'extensions'       => [ 'subjectAltName' => 'DNS:example.org' ],
			]
		);
		$this->assertSame(
			[
				'valid_from' => 1700000000,
				'valid_to'   => 1707776000,
				'issuer'     => "Let's Encrypt",
			],
			$facts
		);
		$this->assertSame( 'R11', Report::certificate_facts( [ 'issuer' => [ 'CN' => 'R11' ] ] )['issuer'] );

		$empty = [
			'valid_from' => null,
			'valid_to'   => null,
			'issuer'     => null,
		];
		$this->assertSame( $empty, Report::certificate_facts( false ) );
		$this->assertSame( $empty, Report::payload( [ 'server' => [ 'certificate' => $empty ] ], 1, 'cron' )['server']['certificate'] );
		$this->assertNull( Report::payload( [], 1, 'cron' )['server']['certificate'] );
	}

	public function test_request_for_a_report_needs_a_fresh_signature_of_this_site(): void {
		$key     = (array) Report::parse_key( self::KEY );
		$now     = 1766650000;
		$nonce   = str_repeat( 'a', 32 );
		$headers = static function ( int $timestamp, ?string $secret = null, ?string $site = null ) use ( $key, $nonce ): array {
			$site = $site ?? $key['site'];
			return [
				'site'      => $site,
				'timestamp' => (string) $timestamp,
				'nonce'     => $nonce,
				'signature' => Report::sign_request( $secret ?? $key['secret'], $site, (string) $timestamp, $nonce ),
			];
		};

		$this->assertSame(
			hash_hmac( 'sha256', "rmd-trigger-v1\n0123456789abcdef\n1766650000\n" . $nonce, 'secret' ),
			Report::sign_request( 'secret', '0123456789abcdef', '1766650000', $nonce )
		);
		$this->assertTrue( Report::request_valid( $key, $headers( $now ), $now, 0 ) );
		$this->assertTrue( Report::request_valid( $key, $headers( $now - 200 ), $now, $now - 201 ) );

		// Wrong key, another site, too old, ahead of the clock, sent again.
		$this->assertFalse( Report::request_valid( $key, $headers( $now, str_repeat( 'B', 43 ) ), $now, 0 ) );
		$this->assertFalse( Report::request_valid( $key, $headers( $now, null, 'fedcba9876543210' ), $now, 0 ) );
		$this->assertFalse( Report::request_valid( $key, $headers( $now - 301 ), $now, 0 ) );
		$this->assertFalse( Report::request_valid( $key, $headers( $now + 301 ), $now, 0 ) );
		$this->assertFalse( Report::request_valid( $key, $headers( $now ), $now, $now ) );

		// The signature of a report is not one of a request.
		$report              = $headers( $now );
		$report['signature'] = Report::sign( $key['secret'], $key['site'], (string) $now, $nonce, '' );
		$this->assertFalse( Report::request_valid( $key, $report, $now, 0 ) );

		$changed              = $headers( $now );
		$changed['timestamp'] = (string) ( $now + 1 );
		$this->assertFalse( Report::request_valid( $key, $changed, $now, 0 ) );
		$this->assertFalse( Report::request_valid( $key, [], $now, 0 ) );
		$this->assertFalse( Report::request_valid( $key, [ 'signature' => [ 'x' ] ] + $headers( $now ), $now, 0 ) );
	}

	public function test_advice_carries_known_recommendations_without_texts(): void {
		$items = Advice::items(
			[
				'pending_updates'          => 2,
				'xmlrpc_off'               => true,
				'app_passwords_available'  => true,
				'app_passwords_open_roles' => 3,
				'app_passwords_existing'   => 2,
				'file_edit'                => true,
				'https'                    => true,
				'php_version'              => '8.3.1',
				'inactive_plugins'         => 4,
				'generator_hidden'         => false,
				'comments_mode'            => 'everywhere',
				'report_state'             => 'ready',
			]
		);
		$advice = Report::advice( $items );

		$this->assertSame(
			[
				'app_passwords'    => [ 'hint', 2 ],
				'comments'         => [ 'ok', 0 ],
				'file_edit'        => [ 'action', 0 ],
				'generator'        => [ 'hint', 0 ],
				'inactive_plugins' => [ 'hint', 4 ],
				'xmlrpc'           => [ 'ok', 0 ],
			],
			( static function ( array $rows ): array {
				$map = [];
				foreach ( $rows as $row ) {
					$map[ $row['id'] ] = [ $row['level'], $row['count'] ];
				}
				ksort( $map );
				return $map;
			} )( $advice )
		);

		$odd = [
			[
				'id'    => 'xmlrpc',
				'level' => 'ok',
				'count' => 0,
				'state' => 'Switched off.',
			],
			[
				'id'    => 'xmlrpc',
				'level' => 'action',
			],
			[
				'id'    => 'users',
				'level' => 'ok',
			],
			[
				'id'    => 'comments',
				'level' => 'fine',
			],
			'broken',
		];
		$this->assertSame(
			[
				[
					'id'    => 'xmlrpc',
					'level' => 'ok',
					'count' => 0,
				],
			],
			Report::advice( $odd )
		);
		$this->assertSame( $advice, Report::payload( [ 'advice' => $items ], 1, 'cron' )['advice'] );
		$this->assertSame( [], Report::payload( [], 1, 'cron' )['advice'] );
	}

	public function test_cache_settings_carry_switches_and_clear_types_only(): void {
		$stored = (string) json_encode(
			[
				'wpFastestCacheStatus'          => 'on',
				'wpFastestCachePreload'         => 'on',
				'wpFastestCachePreload_number'  => '4',
				'wpFastestCacheNewPost'         => 'on',
				'wpFastestCacheNewPost_type'    => 'homepage',
				'wpFastestCacheUpdatePost'      => 'on',
				'wpFastestCacheUpdatePost_type' => 'odd',
				'wpFastestCacheGzip'            => 'on',
				'wpFastestCacheLanguage'        => 'de',
			]
		);

		$cache = Report::cache_settings( $stored );
		$this->assertSame(
			[
				'plugin'          => 'wp-fastest-cache',
				'enabled'         => true,
				'preload'         => true,
				'logged_in'       => false,
				'mobile'          => false,
				'gzip'            => true,
				'browser_caching' => false,
				'disable_emojis'  => false,
				'minify_html'     => false,
				'minify_css'      => false,
				'combine_css'     => false,
				'combine_js'      => false,
				'new_post'        => 'homepage',
				'update_post'     => 'post',
			],
			$cache
		);
		$this->assertNull( Report::cache_settings( '{"wpFastestCacheNewPost_type":"homepage"}' )['new_post'] );
		$this->assertNull( Report::cache_settings( false ) );
		$this->assertNull( Report::cache_settings( 'no json' ) );

		$this->assertSame( $cache, Report::payload( [ 'cache' => $cache ], 1, 'cron' )['cache'] );
		$this->assertNull( Report::payload( [], 1, 'cron' )['cache'] );
		$this->assertNull( Report::payload( [ 'cache' => [ 'plugin' => 'other' ] ], 1, 'cron' )['cache'] );
	}

	public function test_health_findings_keep_headline_and_status_only(): void {
		$this->assertSame(
			[
				'test'   => 'https_status',
				'label'  => 'Your website does not use HTTPS',
				'status' => 'critical',
			],
			Report::health_issue(
				[
					'test'        => 'https_status',
					'label'       => "Your website does <b>not</b> use\n HTTPS",
					'status'      => 'critical',
					'description' => '<p>Long text</p>',
					'actions'     => '<a href="#">Fix</a>',
				]
			)
		);
		$this->assertNull(
			Report::health_issue(
				[
					'test'   => 'php_version',
					'label'  => 'Fine',
					'status' => 'good',
				]
			)
		);
		$this->assertNull( Report::health_issue( [ 'status' => 'critical' ] ) );
		$this->assertNull( Report::health_issue( 'broken' ) );

		$stored = Report::parse_health(
			[
				'time'   => 1766650000,
				'issues' => [
					[
						'test'   => 'a',
						'label'  => 'A',
						'status' => 'recommended',
					],
					[
						'test'   => 'b',
						'label'  => 'B',
						'status' => 'good',
					],
					'broken',
				],
			]
		);
		$this->assertSame( 1766650000, $stored['time'] );
		$this->assertCount( 1, $stored['issues'] );
		$this->assertSame(
			[
				'time'   => 0,
				'issues' => [],
			],
			Report::parse_health( false )
		);

		$payload = Report::payload(
			[
				'health' => [
					'critical'   => 1,
					'checked_at' => 1766650000,
					'issues'     => $stored['issues'],
				],
			],
			1766650000,
			'cron'
		);
		$this->assertSame( 1766650000, $payload['health']['checked_at'] );
		$this->assertSame( 'a', $payload['health']['issues'][0]['test'] );
	}

	public function test_answers_are_reduced_to_known_words(): void {
		$this->assertSame( 'ok', Report::result( 200, "ok\n" ) );
		$this->assertSame( 'forbidden', Report::result( 403, "forbidden\n" ) );
		$this->assertSame( 'clock_skew', Report::result( 409, 'clock_skew' ) );
		$this->assertSame( 'rejected', Report::result( 200, '<html>Login</html>' ) );
		$this->assertSame( 'rejected', Report::result( 500, 'ok' ) );
		$this->assertSame( 'rejected', Report::result( 404, '<script>alert(1)</script>' ) );
	}

	public function test_stored_status_is_parsed_strictly(): void {
		$status = Report::status( 1766650000, 'error', 0, "cURL error 28:\ntimed out" . str_repeat( 'x', 300 ) );
		$this->assertStringStartsWith( 'cURL error 28: timed out', $status['message'] );
		$this->assertSame( 200, strlen( $status['message'] ) );

		$this->assertSame( $status, Report::parse_status( $status ) );
		$this->assertNull( Report::parse_status( false ) );
		$this->assertNull(
			Report::parse_status(
				[
					'time'   => 0,
					'result' => 'ok',
				]
			)
		);
		$this->assertNull(
			Report::parse_status(
				[
					'time'   => 5,
					'result' => '<b>',
				]
			)
		);
	}
}
