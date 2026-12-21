<?php
declare( strict_types=1 );

namespace Netivo\Core\Tests\Unit\Authors;

use Brain\Monkey\Functions;
use Netivo\Core\Authors\AuthorProtection;
use Netivo\Core\Tests\Support\FakeWpdb;
use Netivo\Core\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use WP_Post;
use WP_User;

#[CoversClass( AuthorProtection::class )]
class AuthorProtectionTest extends TestCase {

	/** @var array<int, WP_User> Users get_userdata()/get_user_by() know about, by ID. */
	private array $users = [];

	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();

		$this->users   = [];
		$this->options = [];

		Functions\when( 'get_userdata' )->alias( fn( $id ) => $this->users[ (int) $id ] ?? false );
		Functions\when( 'get_user_by' )->alias( function ( string $field, $value ) {
			foreach ( $this->users as $user ) {
				if ( 'login' === $field && $user->user_login === $value ) {
					return $user;
				}
			}

			return false;
		} );
		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( string $name, $value ) {
			$this->options[ $name ] = $value;

			return true;
		} );
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page', 'product' => 'product', 'attachment' => 'attachment' ] );
		Functions\when( 'wp_roles' )->justReturn( new class() {
			public function get_names(): array {
				return [ 'administrator' => 'Administrator', 'editor' => 'Editor', 'author' => 'Author', 'contributor' => 'Contributor', 'subscriber' => 'Subscriber', 'blog_author' => 'Blog author' ];
			}
		} );
		Functions\when( 'sanitize_title' )->alias( static function ( string $title ): string {
			$title = strtr( $title, [ 'ś' => 's', 'Ś' => 'S', 'ł' => 'l', 'ż' => 'z', 'ó' => 'o', 'ą' => 'a', 'ę' => 'e' ] );

			return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ), '-' );
		} );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ) => html_entity_decode( $text, ENT_QUOTES ) );
		Functions\when( 'wp_generate_password' )->justReturn( 'secret' );
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	private function protection( array $roles = [], ?array $post_types = null ): AuthorProtection {
		return new AuthorProtection( $roles, $post_types, false );
	}

	private function user( int $id, array $roles, string $login = '', string $name = '' ): WP_User {
		$user                = new WP_User( $id, $roles, $login ?: 'user' . $id, $name ?: 'User ' . $id );
		$this->users[ $id ] = $user;

		return $user;
	}

	public function test_only_users_whose_every_role_is_an_author_role_count_as_authors(): void {
		$protection = $this->protection( [ 'blog_author' ] );

		$this->assertTrue( $protection->counts_as_author( $this->user( 1, [ 'author' ] ) ) );
		$this->assertTrue( $protection->counts_as_author( $this->user( 2, [ 'blog_author' ] ) ) );
		$this->assertTrue( $protection->counts_as_author( $this->user( 3, [ 'author', 'blog_author' ] ) ) );
		$this->assertFalse( $protection->counts_as_author( $this->user( 4, [ 'administrator' ] ) ) );
		$this->assertFalse( $protection->counts_as_author( $this->user( 5, [ 'administrator', 'author' ] ) ) );
		$this->assertFalse( $protection->counts_as_author( $this->user( 6, [] ) ) );
		$this->assertFalse( $protection->counts_as_author( 0 ) );
		$this->assertFalse( $protection->counts_as_author( 999 ) );
		$this->assertTrue( $protection->counts_as_author( 1 ) );
	}

	public function test_author_roles_always_include_author_and_add_the_configured_ones(): void {
		$this->assertSame( [ 'author' ], $this->protection()->get_roles() );
		$this->assertSame( [ 'author', 'blog_author' ], $this->protection( [ 'blog_author', 'author', '' ] )->get_roles() );
	}

	public function test_post_types_default_to_every_public_one_or_the_configured_list(): void {
		$this->assertSame( [ 'post', 'page', 'product', 'attachment' ], $this->protection()->get_post_types() );
		$this->assertSame( [ 'post' ], $this->protection( [], [ 'post' ] )->get_post_types() );
	}

	public function test_default_author_login_is_autor_plus_the_site_slug(): void {
		$protection = $this->protection();

		$this->assertSame( 'autor-swiat-druku', $protection->default_author_login( 'Świat Druku' ) );
		$this->assertSame( 'autor', $protection->default_author_login( '' ) );
		$this->assertSame( 50, strlen( $protection->default_author_login( str_repeat( 'a', 80 ) ) ) );
	}

	public function test_ensure_default_author_creates_the_user_when_the_login_is_free(): void {
		$this->options['blogname'] = 'Świat &amp; Druk';
		$inserted                  = [];
		Functions\when( 'wp_insert_user' )->alias( function ( array $data ) use ( &$inserted ) {
			$inserted[] = $data;
			$this->user( 50, [ 'author' ], $data['user_login'], $data['display_name'] );

			return 50;
		} );

		$id = $this->protection()->ensure_default_author();

		$this->assertSame( 50, $id );
		$this->assertCount( 1, $inserted );
		$this->assertSame( 'autor-swiat-druk', $inserted[0]['user_login'] );
		$this->assertSame( 'Autor Świat & Druk', $inserted[0]['display_name'] );
		$this->assertSame( 'author', $inserted[0]['role'] );
		$this->assertArrayNotHasKey( 'user_email', $inserted[0] );
		$this->assertSame( 50, $this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] );
	}

	public function test_ensure_default_author_is_created_even_when_the_site_has_other_authors(): void {
		$this->options['blogname'] = 'Bayonet';
		$this->user( 7, [ 'author' ], 'jan' );
		Functions\expect( 'wp_insert_user' )->once()->andReturn( 51 );

		$this->assertSame( 51, $this->protection()->ensure_default_author() );
	}

	public function test_ensure_default_author_uses_an_author_that_already_has_the_login(): void {
		$this->options['blogname'] = 'Bayonet';
		$this->user( 8, [ 'author' ], 'autor-bayonet' );
		Functions\expect( 'wp_insert_user' )->never();

		$this->assertSame( 8, $this->protection()->ensure_default_author() );
		$this->assertSame( 8, $this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] );
	}

	public function test_ensure_default_author_adds_a_number_when_a_non_author_has_the_login(): void {
		$this->options['blogname'] = 'Bayonet';
		$this->user( 9, [ 'administrator' ], 'autor-bayonet' );
		$this->user( 10, [ 'editor' ], 'autor-bayonet-1' );
		$logins = [];
		Functions\when( 'wp_insert_user' )->alias( function ( array $data ) use ( &$logins ) {
			$logins[] = $data['user_login'];

			return 52;
		} );

		$this->assertSame( 52, $this->protection()->ensure_default_author() );
		$this->assertSame( [ 'autor-bayonet-2' ], $logins );
	}

	public function test_ensure_default_author_keeps_a_valid_stored_author(): void {
		$this->user( 11, [ 'author' ], 'autor-x' );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 11;
		Functions\expect( 'wp_insert_user' )->never();

		$this->assertSame( 11, $this->protection()->ensure_default_author() );
	}

	public function test_ensure_default_author_replaces_a_stored_author_who_is_no_longer_an_author(): void {
		$this->options['blogname'] = 'Bayonet';
		$this->user( 12, [ 'editor' ], 'autor-bayonet' );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 12;
		Functions\expect( 'wp_insert_user' )->once()->andReturn( 53 );

		$this->assertSame( 53, $this->protection()->ensure_default_author() );
		$this->assertSame( 53, $this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] );
	}

	public function test_a_post_saved_by_an_administrator_gets_the_default_author_and_keeps_the_original(): void {
		$this->user( 1, [ 'administrator' ] );
		$this->user( 20, [ 'author' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		$protection = $this->protection();

		$data = $protection->filter_post_data( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => 1 ], [ 'ID' => 33 ] );
		$this->assertSame( 20, $data['post_author'] );

		Functions\expect( 'add_post_meta' )->once()->with( 33, AuthorProtection::ORIGINAL_AUTHOR_META, 1, true );
		$protection->remember_original_author( 33, new WP_Post( 33, 'post', 20 ), true );
	}

	public function test_a_new_post_remembers_its_original_author_once_it_has_an_id(): void {
		$this->user( 1, [ 'administrator' ] );
		$this->user( 20, [ 'author' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		$protection = $this->protection();

		$data = $protection->filter_post_data( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_author' => 1 ], [] );
		$this->assertSame( 20, $data['post_author'] );

		Functions\expect( 'add_post_meta' )->once()->with( 34, AuthorProtection::ORIGINAL_AUTHOR_META, 1, true );
		// A revision saved in between (another post type) must not take it.
		$protection->remember_original_author( 35, new WP_Post( 35, 'revision', 1 ), false );
		$protection->remember_original_author( 34, new WP_Post( 34, 'attachment', 20 ), false );
	}

	public function test_an_uploaded_attachment_remembers_its_original_author(): void {
		$this->user( 1, [ 'administrator' ] );
		$this->user( 20, [ 'author' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		$protection = $this->protection();

		$data = $protection->filter_post_data( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_author' => 1 ], [] );
		$this->assertSame( 20, $data['post_author'] );

		Functions\when( 'get_post' )->justReturn( new WP_Post( 36, 'attachment', 20 ) );
		Functions\expect( 'add_post_meta' )->once()->with( 36, AuthorProtection::ORIGINAL_AUTHOR_META, 1, true );
		$protection->remember_original_attachment_author( 36 );
	}

	public function test_posts_by_authors_auto_drafts_and_unprotected_types_are_left_alone(): void {
		$this->user( 1, [ 'administrator' ] );
		$this->user( 20, [ 'author' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		$protection = $this->protection();
		Functions\expect( 'wp_insert_user' )->never();

		$by_author = [ 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 20 ];
		$auto      = [ 'post_type' => 'post', 'post_status' => 'auto-draft', 'post_author' => 1 ];
		$menu      = [ 'post_type' => 'nav_menu_item', 'post_status' => 'publish', 'post_author' => 1 ];

		$this->assertSame( $by_author, $protection->filter_post_data( $by_author, [] ) );
		$this->assertSame( $auto, $protection->filter_post_data( $auto, [] ) );
		$this->assertSame( $menu, $protection->filter_post_data( $menu, [] ) );
	}

	public function test_a_post_without_an_author_gets_the_default_author_but_no_original(): void {
		$this->user( 20, [ 'author' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		$protection = $this->protection();

		$data = $protection->filter_post_data( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => 0 ], [ 'ID' => 40 ] );
		$this->assertSame( 20, $data['post_author'] );

		Functions\expect( 'add_post_meta' )->never();
		$protection->remember_original_author( 40, new WP_Post( 40, 'post', 20 ), true );
	}

	public function test_the_author_archive_of_a_non_author_redirects_home(): void {
		Functions\when( 'is_author' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( $this->user( 1, [ 'administrator' ] ) );
		Functions\when( 'home_url' )->justReturn( 'https://example.test/' );
		Functions\expect( 'wp_safe_redirect' )->once()->with( 'https://example.test/', 301 );

		$protection = new TerminatingAuthorProtection( [], null, false );
		$protection->redirect_non_author_archives();

		$this->assertTrue( $protection->terminated );
	}

	public function test_the_author_archive_of_an_author_is_left_alone(): void {
		Functions\when( 'is_author' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( $this->user( 20, [ 'author' ] ) );
		Functions\expect( 'wp_safe_redirect' )->never();

		$protection = new TerminatingAuthorProtection( [], null, false );
		$protection->redirect_non_author_archives();

		$this->assertFalse( $protection->terminated );
	}

	public function test_modified_author_shows_the_post_author_on_the_front_end_when_an_admin_edited_last(): void {
		$this->user( 1, [ 'administrator' ], 'admin', 'Admin Name' );
		$this->user( 20, [ 'author' ], 'autor', 'Autor Strony' );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_post' )->justReturn( new WP_Post( 5, 'post', 20 ) );
		Functions\when( 'get_post_meta' )->justReturn( '1' );

		$this->assertSame( 'Autor Strony', $this->protection()->filter_modified_author( 'Admin Name' ) );
	}

	public function test_modified_author_is_unchanged_in_the_admin_and_for_author_editors(): void {
		$this->user( 1, [ 'administrator' ], 'admin', 'Admin Name' );
		$this->user( 20, [ 'author' ], 'autor', 'Autor Strony' );
		Functions\when( 'get_post' )->justReturn( new WP_Post( 5, 'post', 20 ) );

		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( '1' );
		$this->assertSame( 'Admin Name', $this->protection()->filter_modified_author( 'Admin Name' ) );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '20' );
		$this->assertSame( 'Autor Strony', $this->protection()->filter_modified_author( 'Autor Strony' ) );
	}

	public function test_author_dropdowns_list_only_authors_and_other_dropdowns_are_untouched(): void {
		$protection = $this->protection( [ 'blog_author' ] );
		$args       = [ 'who' => 'authors' ];

		$limited = $protection->limit_author_dropdown( $args, [ 'name' => 'post_author_override' ] );
		$this->assertArrayNotHasKey( 'who', $limited, "WP_User_Query ignores the role args when 'who' is set." );
		$this->assertSame( [ 'author', 'blog_author' ], $limited['role__in'] );
		$this->assertSame( [ 'administrator', 'editor', 'contributor', 'subscriber' ], $limited['role__not_in'] );

		$this->assertSame( $args, $protection->limit_author_dropdown( $args, [ 'name' => 'reassign_user' ] ) );
	}

	public function test_the_rest_authors_query_is_limited_only_for_who_authors(): void {
		$protection = $this->protection();
		$request    = new class( 'authors' ) {
			public function __construct( private string $who ) {
			}

			public function get_param( string $name ): ?string {
				return 'who' === $name ? $this->who : null;
			}
		};

		$this->assertArrayHasKey( 'role__in', $protection->limit_rest_authors_query( [], $request ) );
		$this->assertSame( [], $protection->limit_rest_authors_query( [], new class() {
			public function get_param( string $name ): ?string {
				return null;
			}
		} ) );
	}

	public function test_sweep_reassigns_posts_of_non_authors_in_batches_and_keeps_the_original_author(): void {
		$this->user( 20, [ 'author' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		Functions\when( 'get_users' )->justReturn( [ '20', '21' ] );
		Functions\when( 'wp_date' )->justReturn( '2026-12-18 00:00:00' );

		$wpdb          = new QueuedWpdb();
		$wpdb->posts   = 'wp_posts';
		$wpdb->results = [
			[ (object) [ 'ID' => '100', 'post_author' => '1', 'post_type' => 'post' ], (object) [ 'ID' => '101', 'post_author' => '0', 'post_type' => 'page' ] ],
			[],
		];
		$GLOBALS['wpdb'] = $wpdb;

		$meta    = [];
		$cleaned = [];
		Functions\when( 'add_post_meta' )->alias( function ( $id, $key, $value ) use ( &$meta ) {
			$meta[] = [ $id, $key, $value ];

			return true;
		} );
		Functions\when( 'clean_post_cache' )->alias( function ( $id ) use ( &$cleaned ) {
			$cleaned[] = $id;
		} );

		$count = $this->protection()->sweep();

		$this->assertSame( 2, $count );
		$this->assertStringContainsString( "post_type IN ('post','page','product','attachment')", $wpdb->queries[0] );
		$this->assertStringContainsString( 'post_author NOT IN (20,21)', $wpdb->queries[0] );
		$this->assertStringContainsString( "( post_status <> 'auto-draft' OR post_date < '2026-12-18 00:00:00' )", $wpdb->queries[0] );
		$this->assertStringContainsString( 'LIMIT 500', $wpdb->queries[0] );
		$this->assertSame( 'UPDATE wp_posts SET post_author = 20 WHERE ID IN (100,101)', $wpdb->queries[1] );
		$this->assertSame( [ [ 100, AuthorProtection::ORIGINAL_AUTHOR_META, 1 ] ], $meta );
		$this->assertSame( [ 100, 101 ], $cleaned );

		unset( $GLOBALS['wpdb'] );
	}

	public function test_a_user_who_stops_being_an_author_has_their_posts_swept(): void {
		$this->user( 20, [ 'author' ] );
		$this->user( 30, [ 'editor' ] );
		$this->options[ AuthorProtection::DEFAULT_AUTHOR_OPTION ] = 20;
		Functions\when( 'get_users' )->justReturn( [ 20 ] );
		Functions\when( 'wp_date' )->justReturn( '2026-12-18 00:00:00' );

		$wpdb            = new QueuedWpdb();
		$wpdb->posts     = 'wp_posts';
		$wpdb->results   = [ [] ];
		$GLOBALS['wpdb'] = $wpdb;

		$this->protection()->user_roles_changed( 30 );
		$this->protection()->user_roles_changed( 20 );

		$this->assertCount( 1, $wpdb->queries );
		$this->assertStringContainsString( 'AND post_author = 30', $wpdb->queries[0] );

		unset( $GLOBALS['wpdb'] );
	}

	public function test_asset_url_maps_a_file_under_wp_content(): void {
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', '/var/www/wp-content' );
		}
		Functions\when( 'wp_normalize_path' )->returnArg();
		Functions\when( 'content_url' )->alias( static fn( string $path ) => 'https://example.test/wp-content' . $path );

		$this->assertSame(
			'https://example.test/wp-content/themes/t/vendor/netivo/wp-core/assets/author-protection.js',
			$this->protection()->asset_url( WP_CONTENT_DIR . '/themes/t/vendor/netivo/wp-core/assets/author-protection.js' )
		);
	}
}

/**
 * AuthorProtection whose redirect doesn't end the test run.
 */
class TerminatingAuthorProtection extends AuthorProtection {

	public bool $terminated = false;

	protected function terminate(): void {
		$this->terminated = true;
	}
}

/**
 * FakeWpdb returning a queue of get_results() answers.
 */
class QueuedWpdb extends FakeWpdb {

	/** @var array<int, array> */
	public array $results = [];

	public function get_results( string $query ): array {
		$this->queries[] = $query;

		return array_shift( $this->results ) ?? [];
	}
}
