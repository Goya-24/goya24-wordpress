<?php
/**
 * The settings screen's wiring: menu, links, notice, uninstall.
 *
 * @package Goya24
 */

class Test_Admin extends WP_UnitTestCase {

	const KEY = 'd24_pk_oPJYZVIIFNlTucNtha4LLFdh';

	/**
	 * @var Goya24_Admin
	 */
	private $admin;

	public function set_up() {
		parent::set_up();
		delete_option( Goya24_Options::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$this->admin = new Goya24_Admin();
	}

	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		remove_filter( 'wp_redirect', '__return_false' );
		set_current_screen( 'front' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_the_screen_sits_under_settings() {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->admin->menu();

		$slugs = wp_list_pluck( $submenu['options-general.php'], 2 );
		$this->assertContains( 'goya24', $slugs );
	}

	public function test_the_option_is_registered_with_its_sanitizer() {
		$this->admin->register();

		$registered = get_registered_settings();
		$this->assertArrayHasKey( Goya24_Options::OPTION, $registered );
		$this->assertSame( array( 'Goya24_Options', 'sanitize' ), $registered[ Goya24_Options::OPTION ]['sanitize_callback'] );
		$this->assertFalse( $registered[ Goya24_Options::OPTION ]['show_in_rest'] );
		$this->assertSame( Goya24_Admin::CAP, $registered[ Goya24_Options::OPTION ]['capability'] );
	}

	public function test_the_plugins_list_offers_connect_then_settings() {
		$links = $this->admin->action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
		$this->assertStringContainsString( '>Connect<', $links[0] );
		$this->assertStringContainsString( 'page=goya24', $links[0] );

		Goya24_Options::update( array( 'key' => self::KEY ) );
		$links = $this->admin->action_links( array() );
		$this->assertStringContainsString( '>Settings<', $links[0] );
	}

	public function test_the_notice_shows_until_connected_and_can_be_dismissed() {
		$html = get_echo( array( $this->admin, 'connect_notice' ) );
		$this->assertStringContainsString( 'not connected yet', $html );
		$this->assertStringContainsString( 'page=goya24', $html );

		update_user_meta( get_current_user_id(), Goya24_Admin::DISMISSED_META, 1 );
		$this->assertSame( '', get_echo( array( $this->admin, 'connect_notice' ) ) );
		delete_user_meta( get_current_user_id(), Goya24_Admin::DISMISSED_META );

		Goya24_Options::update( array( 'key' => self::KEY ) );
		$this->assertSame( '', get_echo( array( $this->admin, 'connect_notice' ) ) );
	}

	public function test_the_notice_stays_off_other_screens_and_away_from_other_roles() {
		set_current_screen( 'edit-post' );
		$this->assertSame( '', get_echo( array( $this->admin, 'connect_notice' ) ) );

		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', get_echo( array( $this->admin, 'connect_notice' ) ) );
	}

	public function test_the_screen_renders_both_states() {
		$html = get_echo( array( $this->admin, 'render' ) );
		$this->assertStringContainsString( 'Connect to goya24', $html );
		$this->assertStringContainsString( 'admin-post.php?action=goya24_connect', $html );
		$this->assertStringNotContainsString( 'Disconnect', $html );

		Goya24_Options::update(
			array(
				'key'            => self::KEY,
				'secret'         => 'd951a306786d19b30bd5b1c8aa6902183cbb38d0df87a670fd338b09cdc942ee',
				'workspace_name' => 'Shop',
				'connected_at'   => '2026-09-12T00:00:00+00:00',
			)
		);
		$html = get_echo( array( $this->admin, 'render' ) );
		$this->assertStringContainsString( 'Connected', $html );
		$this->assertStringContainsString( 'Shop', $html );
		$this->assertStringContainsString( 'server-signed JWT', $html );
		$this->assertStringContainsString( 'action=goya24_disconnect', $html );
		$this->assertStringNotContainsString( 'd951a306', $html, 'the secret is never printed' );
	}

	public function test_uninstall_removes_everything_the_plugin_stored() {
		Goya24_Options::update( array( 'key' => self::KEY ) );
		set_transient( Goya24_Connect::STATE_TRANSIENT, 'x', 60 );
		update_user_meta( get_current_user_id(), Goya24_Admin::DISMISSED_META, 1 );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'goya24/goya24.php' );
		}
		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertFalse( get_option( Goya24_Options::OPTION ) );
		$this->assertFalse( get_transient( Goya24_Connect::STATE_TRANSIENT ) );
		$this->assertSame( '', get_user_meta( get_current_user_id(), Goya24_Admin::DISMISSED_META, true ) );
	}

	public function test_disconnect_refuses_a_missing_nonce_and_an_editor() {
		Goya24_Options::update( array( 'key' => self::KEY ) );
		$this->silence_redirects();
		$this->death_throws();

		try {
			$this->admin->disconnect();
			$this->fail( 'a disconnect without a nonce must die' );
		} catch ( RuntimeException $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->assertTrue( Goya24_Options::is_connected() );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'goya24_disconnect' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			$this->admin->disconnect();
			$this->fail( 'an editor must not disconnect the site' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		$this->assertTrue( Goya24_Options::is_connected() );
	}

	public function test_disconnect_with_nonce_and_capability_forgets_the_workspace() {
		Goya24_Options::update( array( 'key' => self::KEY ) );
		$this->silence_redirects();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'goya24_disconnect' );

		$this->admin->disconnect();

		$this->assertFalse( Goya24_Options::is_connected() );
	}

	public function test_connect_and_dismiss_refuse_a_missing_nonce() {
		$this->silence_redirects();
		$this->death_throws();

		try {
			$this->admin->connect();
			$this->fail( 'connect without a nonce must die' );
		} catch ( RuntimeException $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->assertFalse( get_transient( Goya24_Connect::STATE_TRANSIENT ) );

		try {
			$this->admin->dismiss_notice();
			$this->fail( 'dismiss without a nonce must die' );
		} catch ( RuntimeException $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->assertSame( '', get_user_meta( get_current_user_id(), Goya24_Admin::DISMISSED_META, true ) );
	}

	public function test_dismiss_notice_with_nonce_and_capability_hides_it() {
		$this->silence_redirects();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'goya24_dismiss_notice' );

		$this->admin->dismiss_notice();

		$this->assertSame( '1', (string) get_user_meta( get_current_user_id(), Goya24_Admin::DISMISSED_META, true ) );
	}

	public function test_connect_store_refuses_an_editor_even_with_a_nonce() {
		$this->silence_redirects();
		$this->death_throws();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'goya24_connect_store' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		try {
			$this->admin->connect_store();
			$this->fail( 'an editor must not start the store connection' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
	}

	public function test_store_return_url_is_not_html_escaped() {
		$url = add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'goya24_store_returned' ),
			Goya24_Admin::url( array( 'goya24' => 'store' ) )
		);
		$this->assertStringNotContainsString( '&amp;', $url );
		$this->assertStringContainsString( '_wpnonce=', $url );
		$this->assertStringContainsString( 'goya24=store', $url );

		$escaped = wp_nonce_url( Goya24_Admin::url( array( 'goya24' => 'store' ) ), 'goya24_store_returned' );
		$this->assertStringContainsString( '&amp;', $escaped, 'wp_nonce_url is for hrefs; the WooCommerce return_url must not use it' );
	}

	public function test_store_returned_needs_capability_and_the_nonce_from_the_button() {
		$this->silence_redirects();
		$_GET['page']      = Goya24_Admin::PAGE;
		$_GET['goya24'] = 'store';
		$_GET['success']   = '1';

		$this->admin->store_returned();
		$this->assertSame( '', Goya24_Options::get( 'store_connected_at' ), 'no nonce: the store stays disconnected' );

		$_GET['_wpnonce'] = wp_create_nonce( 'goya24_store_returned' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->admin->store_returned();
		$this->assertSame( '', Goya24_Options::get( 'store_connected_at' ), 'an editor cannot mark the store connected' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['_wpnonce'] = wp_create_nonce( 'goya24_store_returned' );
		$this->admin->store_returned();
		$this->assertNotSame( '', Goya24_Options::get( 'store_connected_at' ) );
	}

	/**
	 * Keep redirects from sending headers or ending the test.
	 *
	 * @return void
	 */
	private function silence_redirects() {
		add_filter( 'wp_redirect', '__return_false' );
	}

	/**
	 * Turn wp_die() into an exception the test can catch.
	 *
	 * @return void
	 */
	private function death_throws() {
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message ) {
					throw new RuntimeException( is_string( $message ) ? $message : 'wp_die' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double for wp_die(), not output.
				};
			}
		);
	}
}
