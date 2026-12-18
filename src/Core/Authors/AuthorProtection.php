<?php
/**
 * Created by Netivo for Netivo Core Package.
 *
 * @package Netivo\Core
 */

namespace Netivo\Core\Authors;

use WP_Post;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * Keeps every post assigned to a user who counts as an author, so an administrator's (or any
 * other privileged user's) account never shows up as a post's author: in SEO schema, author
 * archives, feeds, oEmbed or the REST API, where its login could leak.
 *
 * A user counts as an author when every role they have is in the author roles: `author`, plus
 * any roles a theme adds with `'author_roles'` in main.config.php. A user who also has another
 * role (e.g. administrator + author) does not count.
 *
 * What it does:
 * - creates a default author, "Autor <site name>" (login autor-<site-slug>), once per site;
 * - gives the default author to every post saved with a non-author as its author, whoever saves
 *   it (editor, REST, WP-CLI, imports, scripts), and keeps the original author's ID in the
 *   hidden `_nt_original_author` post meta;
 * - asks in the editor (block and classic) which author to use, when a post is about to be saved
 *   with a non-author;
 * - limits the author dropdowns and the users sitemap to authors;
 * - moves posts of non-authors to the default author once after it's installed, daily, and when
 *   a user stops counting as an author (also `wp netivo authors sweep`);
 * - redirects author archives of non-authors to the home page;
 * - on the front end, shows the post's author instead of a non-author last editor in
 *   the_modified_author().
 *
 * Turned off with `'author_protection' => false` in main.config.php.
 */
class AuthorProtection {

	/**
	 * Option holding the default author's user ID.
	 */
	public const DEFAULT_AUTHOR_OPTION = 'nt_default_author';

	/**
	 * Option holding the version of the first sweep already scheduled on this site.
	 */
	public const SWEEP_OPTION = 'nt_author_sweep_version';

	/**
	 * Raise to schedule the first sweep again on every site.
	 */
	public const SWEEP_VERSION = '1';

	/**
	 * Hidden post meta holding the author a post had before it was reassigned.
	 */
	public const ORIGINAL_AUTHOR_META = '_nt_original_author';

	/**
	 * WP-Cron hook running the sweep.
	 */
	public const CRON_HOOK = 'nt_author_protection_sweep';

	/**
	 * Script handle of the editor dialog.
	 */
	public const SCRIPT_HANDLE = 'netivo-author-protection';

	/**
	 * The role the default author gets, and the one that always counts as an author.
	 */
	public const AUTHOR_ROLE = 'author';

	/**
	 * How old an auto-draft must be (in seconds) before the sweep touches it, so a post being
	 * written right now is left to the editor.
	 */
	public const AUTO_DRAFT_GRACE = 12 * 3600;

	/**
	 * How many posts the sweep reassigns per query.
	 */
	public const BATCH_SIZE = 500;

	/**
	 * Roles that count as an author.
	 *
	 * @var string[]
	 */
	protected array $roles;

	/**
	 * Post types to protect, or null for every public post type.
	 *
	 * @var string[]|null
	 */
	protected ?array $post_types;

	/**
	 * Original authors of updated posts reassigned in wp_insert_post_data, by post ID, until
	 * wp_insert_post stores them.
	 *
	 * @var array<int, int>
	 */
	protected array $pending_original = [];

	/**
	 * Original author of a new post reassigned in wp_insert_post_data (it has no ID yet).
	 *
	 * @var array{type: string, author: int}|null
	 */
	protected ?array $pending_new = null;

	/**
	 * AuthorProtection constructor.
	 *
	 * @param string[]      $roles         Roles that count as an author besides `author`.
	 * @param string[]|null $post_types    Post types to protect; null for every public one.
	 * @param bool          $auto_register Whether to hook into WordPress now. Pass false to
	 *                                     build the instance without touching any hook.
	 */
	public function __construct( array $roles = [], ?array $post_types = null, bool $auto_register = true ) {
		$roles       = array_filter( array_map( 'strval', $roles ) );
		$this->roles = array_values( array_unique( array_merge( [ self::AUTHOR_ROLE ], $roles ) ) );

		$this->post_types = ( null === $post_types ) ? null : array_values( array_filter( array_map( 'strval', $post_types ) ) );

		if ( $auto_register ) {
			$this->register();
		}
	}

	/**
	 * Hooks everything into WordPress.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'after_switch_theme', [ $this, 'theme_switched' ] );
		add_action( 'admin_init', [ $this, 'admin_init' ] );
		add_action( self::CRON_HOOK, [ $this, 'run_scheduled_sweep' ], 10, 0 );

		add_filter( 'wp_insert_post_data', [ $this, 'filter_post_data' ], 99, 2 );
		add_filter( 'wp_insert_attachment_data', [ $this, 'filter_post_data' ], 99, 2 );
		add_action( 'wp_insert_post', [ $this, 'remember_original_author' ], 10, 3 );
		// Attachments return from wp_insert_post() before its wp_insert_post action.
		add_action( 'add_attachment', [ $this, 'remember_original_attachment_author' ] );
		add_action( 'edit_attachment', [ $this, 'remember_original_attachment_author' ] );

		add_action( 'set_user_role', [ $this, 'user_roles_changed' ], 10, 1 );
		add_action( 'add_user_role', [ $this, 'user_roles_changed' ], 10, 1 );
		add_action( 'remove_user_role', [ $this, 'user_roles_changed' ], 10, 1 );

		add_action( 'template_redirect', [ $this, 'redirect_non_author_archives' ], 1 );
		add_filter( 'the_modified_author', [ $this, 'filter_modified_author' ] );
		add_filter( 'wp_sitemaps_users_query_args', [ $this, 'limit_user_query' ] );
		add_filter( 'wp_dropdown_users_args', [ $this, 'limit_author_dropdown' ], 10, 2 );
		add_filter( 'rest_user_query', [ $this, 'limit_rest_authors_query' ], 10, 2 );

		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_editor_assets' ] );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			new SweepCommand( $this );
		}
	}

	/**
	 * Roles that count as an author.
	 *
	 * @return string[]
	 */
	public function get_roles(): array {
		return $this->roles;
	}

	/**
	 * Post types whose posts must have an author: the configured ones, or every public one.
	 *
	 * @return string[]
	 */
	public function get_post_types(): array {
		if ( null !== $this->post_types ) {
			return $this->post_types;
		}

		return array_values( get_post_types( [ 'public' => true ] ) );
	}

	/**
	 * Whether a user counts as an author: they have at least one role, and all of them are
	 * author roles.
	 *
	 * @param int|WP_User|null $user User or user ID.
	 *
	 * @return bool
	 */
	public function counts_as_author( int|WP_User|null $user ): bool {
		if ( is_int( $user ) ) {
			$user = ( $user > 0 ) ? get_userdata( $user ) : null;
		}

		if ( ! $user instanceof WP_User ) {
			return false;
		}

		$roles = array_values( (array) $user->roles );

		return ! empty( $roles ) && empty( array_diff( $roles, $this->roles ) );
	}

	/**
	 * Roles that do not count as an author: every registered role except the author roles.
	 *
	 * @return string[]
	 */
	protected function other_roles(): array {
		return array_values( array_diff( array_keys( wp_roles()->get_names() ), $this->roles ) );
	}

	/**
	 * Query args selecting only the users who count as an author.
	 *
	 * @return array{role__in: string[], role__not_in: string[]}
	 */
	protected function author_query_args(): array {
		return [
			'role__in'     => $this->roles,
			'role__not_in' => $this->other_roles(),
		];
	}

	/**
	 * Users who count as an author, sorted by display name.
	 *
	 * @return WP_User[]
	 */
	public function get_authors(): array {
		return get_users(
			array_merge(
				$this->author_query_args(),
				[
					'orderby' => 'display_name',
					'order'   => 'ASC',
				]
			)
		);
	}

	/**
	 * IDs of the users who count as an author.
	 *
	 * @return int[]
	 */
	public function get_author_ids(): array {
		return array_map( 'intval', get_users( array_merge( $this->author_query_args(), [ 'fields' => 'ID' ] ) ) );
	}

	/**
	 * The default author's ID, if it exists and still counts as an author.
	 *
	 * @return int The user ID, or 0.
	 */
	public function get_default_author(): int {
		$id = (int) get_option( self::DEFAULT_AUTHOR_OPTION, 0 );

		return ( $id > 0 && $this->counts_as_author( $id ) ) ? $id : 0;
	}

	/**
	 * Returns the default author, creating it first when it's missing or no longer counts as
	 * an author. Its login is autor-<site-slug>. When that login is taken by a user who counts
	 * as an author, that user becomes the default author; when it's taken by anyone else,
	 * autor-<site-slug>-1, -2, ... are tried the same way.
	 *
	 * @return int The default author's user ID, or 0 if it couldn't be created.
	 */
	public function ensure_default_author(): int {
		$id = $this->get_default_author();
		if ( $id > 0 ) {
			return $id;
		}

		$site_name = $this->site_name();
		$base      = $this->default_author_login( $site_name );

		for ( $i = 0; $i < 100; $i++ ) {
			$login    = ( 0 === $i ) ? $base : $base . '-' . $i;
			$existing = get_user_by( 'login', $login );

			if ( $existing instanceof WP_User ) {
				if ( $this->counts_as_author( $existing ) ) {
					$id = (int) $existing->ID;
					break;
				}
				continue;
			}

			$display_name = trim( 'Autor ' . $site_name );
			$created      = wp_insert_user(
				[
					'user_login'   => $login,
					'user_pass'    => wp_generate_password( 32, true, true ),
					'display_name' => $display_name,
					'nickname'     => $display_name,
					'first_name'   => 'Autor',
					'last_name'    => $site_name,
					'role'         => self::AUTHOR_ROLE,
				]
			);

			if ( is_wp_error( $created ) ) {
				wp_trigger_error( __METHOD__, 'Could not create the default author: ' . $created->get_error_message(), E_USER_WARNING );

				return 0;
			}

			$id = (int) $created;
			break;
		}

		if ( $id > 0 ) {
			update_option( self::DEFAULT_AUTHOR_OPTION, $id );
		}

		return $id;
	}

	/**
	 * The site's name, without HTML entities.
	 *
	 * @return string
	 */
	protected function site_name(): string {
		return trim( wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES ) );
	}

	/**
	 * The default author's login for a site name: autor-<site-slug>, at most 50 characters,
	 * leaving room for a -<number> suffix within WordPress's 60.
	 *
	 * @param string $site_name Site name.
	 *
	 * @return string
	 */
	public function default_author_login( string $site_name ): string {
		$slug  = sanitize_title( $site_name );
		$login = '' !== $slug ? 'autor-' . $slug : 'autor';

		return rtrim( substr( $login, 0, 50 ), '-' );
	}

	/**
	 * On after_switch_theme: creates the default author right away.
	 *
	 * @return void
	 */
	public function theme_switched(): void {
		$this->ensure_default_author();
	}

	/**
	 * On admin_init: makes sure the default author exists, the daily sweep is scheduled, and
	 * the first sweep has been scheduled on this site.
	 *
	 * @return void
	 */
	public function admin_init(): void {
		$this->ensure_default_author();

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::CRON_HOOK );
		}

		if ( self::SWEEP_VERSION !== get_option( self::SWEEP_OPTION ) ) {
			// Its own args, so WordPress doesn't drop it as a duplicate of the daily event.
			wp_schedule_single_event( time(), self::CRON_HOOK, [ 'first' ] );
			update_option( self::SWEEP_OPTION, self::SWEEP_VERSION );
		}
	}

	/**
	 * WP-Cron callback: runs the sweep.
	 *
	 * @return void
	 */
	public function run_scheduled_sweep(): void {
		$this->sweep();
	}

	/**
	 * Gives the default author to a post about to be saved with an author who doesn't count as
	 * one. Runs on wp_insert_post_data and wp_insert_attachment_data. Auto-drafts are left
	 * alone: the editor asks when the post is saved, and the sweep catches abandoned ones.
	 *
	 * @param array<string, mixed> $data    Sanitized post data about to be saved.
	 * @param array<string, mixed> $postarr Post data as passed to wp_insert_post().
	 *
	 * @return array<string, mixed>
	 */
	public function filter_post_data( array $data, array $postarr ): array {
		if ( ! in_array( $data['post_type'] ?? '', $this->get_post_types(), true ) ) {
			return $data;
		}

		if ( 'auto-draft' === ( $data['post_status'] ?? '' ) ) {
			return $data;
		}

		$author = (int) ( $data['post_author'] ?? 0 );
		if ( $this->counts_as_author( $author ) ) {
			return $data;
		}

		$default = $this->ensure_default_author();
		if ( $default <= 0 ) {
			return $data;
		}

		$data['post_author'] = $default;

		$post_id = (int) ( $postarr['ID'] ?? 0 );
		if ( $post_id > 0 ) {
			$this->pending_original[ $post_id ] = $author;
		} else {
			$this->pending_new = [
				'type'   => (string) $data['post_type'],
				'author' => $author,
			];
		}

		return $data;
	}

	/**
	 * After a post is saved, keeps the author it had before filter_post_data() reassigned it,
	 * in the hidden _nt_original_author meta. The first original author is kept.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Saved post.
	 * @param bool    $update  Whether this was an update.
	 *
	 * @return void
	 */
	public function remember_original_author( int $post_id, WP_Post $post, bool $update ): void {
		$original = null;

		if ( array_key_exists( $post_id, $this->pending_original ) ) {
			$original = $this->pending_original[ $post_id ];
			unset( $this->pending_original[ $post_id ] );
		} elseif ( ! $update && null !== $this->pending_new && $post->post_type === $this->pending_new['type'] ) {
			$original          = $this->pending_new['author'];
			$this->pending_new = null;
		}

		if ( null !== $original && $original > 0 ) {
			add_post_meta( $post_id, self::ORIGINAL_AUTHOR_META, $original, true );
		}
	}

	/**
	 * remember_original_author() for attachments, which fire add_attachment/edit_attachment
	 * instead of wp_insert_post.
	 *
	 * @param int $post_id Attachment ID.
	 *
	 * @return void
	 */
	public function remember_original_attachment_author( int $post_id ): void {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post ) {
			$this->remember_original_author( $post_id, $post, array_key_exists( $post_id, $this->pending_original ) );
		}
	}

	/**
	 * When a user's roles change and they no longer count as an author, moves their posts to
	 * the default author.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function user_roles_changed( int $user_id ): void {
		if ( $this->counts_as_author( $user_id ) ) {
			return;
		}

		$this->sweep( $user_id );
	}

	/**
	 * Finds the posts of protected types whose author doesn't count as an author. Auto-drafts
	 * count only once they're older than AUTO_DRAFT_GRACE.
	 *
	 * @param int|null $only_author Only this author's posts.
	 * @param int      $limit       At most this many; 0 for all.
	 *
	 * @return array<int, object{ID: string, post_author: string, post_type: string}>
	 */
	public function find_posts_to_reassign( ?int $only_author = null, int $limit = 0 ): array {
		global $wpdb;

		$post_types = $this->get_post_types();
		if ( empty( $post_types ) ) {
			return [];
		}

		$authors = $this->get_author_ids();
		$cutoff  = wp_date( 'Y-m-d H:i:s', time() - self::AUTO_DRAFT_GRACE );

		$sql  = "SELECT ID, post_author, post_type FROM {$wpdb->posts} WHERE post_type IN (" . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')';
		$args = $post_types;

		if ( ! empty( $authors ) ) {
			$sql .= ' AND post_author NOT IN (' . implode( ',', array_fill( 0, count( $authors ), '%d' ) ) . ')';
			$args = array_merge( $args, $authors );
		}

		$sql   .= " AND ( post_status <> 'auto-draft' OR post_date < %s )";
		$args[] = $cutoff;

		if ( null !== $only_author ) {
			$sql   .= ' AND post_author = %d';
			$args[] = $only_author;
		}

		$sql .= ' ORDER BY ID ASC';

		if ( $limit > 0 ) {
			$sql   .= ' LIMIT %d';
			$args[] = $limit;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- built from placeholders only; a bulk scan no cached API offers.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Moves every post of a protected type whose author doesn't count as an author to the
	 * default author, keeping the original author in _nt_original_author. Updates the rows
	 * directly, so the posts' modified dates, revisions and save hooks are left alone.
	 *
	 * @param int|null $only_author Only this author's posts.
	 *
	 * @return int How many posts were reassigned.
	 */
	public function sweep( ?int $only_author = null ): int {
		global $wpdb;

		$default = $this->ensure_default_author();
		if ( $default <= 0 ) {
			return 0;
		}

		$total = 0;

		// Reassigned rows no longer match, so each round picks up the next batch. The cap
		// only guards against a database that refuses the update.
		for ( $round = 0; $round < 1000; $round++ ) {
			$rows = $this->find_posts_to_reassign( $only_author, self::BATCH_SIZE );
			if ( empty( $rows ) ) {
				break;
			}

			$ids = array_map( static fn( $row ) => (int) $row->ID, $rows );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders only; one query per batch instead of one wp_update_post() per post, and clean_post_cache() below.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_author = %d WHERE ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( [ $default ], $ids ) ) );
			if ( ! $updated ) {
				break;
			}

			foreach ( $rows as $row ) {
				if ( (int) $row->post_author > 0 ) {
					add_post_meta( (int) $row->ID, self::ORIGINAL_AUTHOR_META, (int) $row->post_author, true );
				}
				clean_post_cache( (int) $row->ID );
			}

			$total += count( $ids );
		}

		return $total;
	}

	/**
	 * Redirects the author archive (and its feeds) of a user who doesn't count as an author to
	 * the home page. Runs before redirect_canonical(), which would otherwise send ?author=<ID>
	 * to /author/<login>/ and show the login.
	 *
	 * @return void
	 */
	public function redirect_non_author_archives(): void {
		if ( ! is_author() ) {
			return;
		}

		$user = get_queried_object();
		if ( ! $user instanceof WP_User || $this->counts_as_author( $user ) ) {
			return;
		}

		// phpcs:ignore WordPressVIPMinimum.Security.ExitAfterRedirect.NoExit -- terminate() exits; it's a method so tests can replace it.
		wp_safe_redirect( home_url( '/' ), 301 );
		$this->terminate();
	}

	/**
	 * Ends the request after a redirect. Separate so tests can replace it.
	 *
	 * @return void
	 */
	protected function terminate(): void {
		exit;
	}

	/**
	 * On the front end, the_modified_author() shows the post's author instead of a last editor
	 * who doesn't count as an author. The admin keeps showing the real editor.
	 *
	 * @param string|null $display_name Last editor's display name.
	 *
	 * @return string|null
	 */
	public function filter_modified_author( ?string $display_name ): ?string {
		if ( is_admin() ) {
			return $display_name;
		}

		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return $display_name;
		}

		$last_editor = (int) get_post_meta( $post->ID, '_edit_last', true );
		if ( $last_editor <= 0 || $this->counts_as_author( $last_editor ) ) {
			return $display_name;
		}

		$author = get_userdata( (int) $post->post_author );

		return ( $author instanceof WP_User && $this->counts_as_author( $author ) ) ? $author->display_name : '';
	}

	/**
	 * Limits a user query to the users who count as an author (the users sitemap).
	 *
	 * @param array<string, mixed> $args WP_User_Query args.
	 *
	 * @return array<string, mixed>
	 */
	public function limit_user_query( array $args ): array {
		// WP_User_Query ignores role__in/role__not_in when 'who' => 'authors' is set (it drops the
		// blog ID the role query needs), and the author roles are narrower than 'who' anyway.
		unset( $args['who'] );

		return array_merge( $args, $this->author_query_args() );
	}

	/**
	 * Limits the author dropdowns of the classic editor, quick edit and bulk edit to authors.
	 * The post's current author is still listed (include_selected), so it isn't lost silently.
	 *
	 * @param array<string, mixed> $query_args  WP_User_Query args.
	 * @param array<string, mixed> $parsed_args wp_dropdown_users() args.
	 *
	 * @return array<string, mixed>
	 */
	public function limit_author_dropdown( array $query_args, array $parsed_args ): array {
		if ( ! in_array( $parsed_args['name'] ?? '', [ 'post_author_override', 'post_author' ], true ) ) {
			return $query_args;
		}

		return $this->limit_user_query( $query_args );
	}

	/**
	 * Limits the block editor's author list (REST users query with who=authors) to authors.
	 *
	 * @param array<string, mixed> $args    WP_User_Query args.
	 * @param object               $request The REST request (WP_REST_Request).
	 *
	 * @return array<string, mixed>
	 */
	public function limit_rest_authors_query( array $args, object $request ): array {
		if ( ! method_exists( $request, 'get_param' ) || 'authors' !== $request->get_param( 'who' ) ) {
			return $args;
		}

		return $this->limit_user_query( $args );
	}

	/**
	 * Enqueues the dialog asking for an author on the post edit screens of protected types.
	 *
	 * @param string $hook_suffix Admin page.
	 *
	 * @return void
	 */
	public function enqueue_editor_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->post_type, $this->get_post_types(), true ) ) {
			return;
		}

		$post_type = get_post_type_object( $screen->post_type );
		$post      = get_post();
		$is_block  = $screen->is_block_editor();
		$file      = dirname( __DIR__, 3 ) . '/assets/author-protection.js';

		$authors = array_map(
			static fn( WP_User $user ) => [
				'id'   => (int) $user->ID,
				'name' => $user->display_name,
			],
			$this->get_authors()
		);

		$data = [
			'mode'          => $is_block ? 'block' : 'classic',
			'authors'       => $authors,
			'defaultAuthor' => $this->ensure_default_author(),
			'postAuthor'    => ( $post instanceof WP_Post ) ? (int) $post->post_author : get_current_user_id(),
			'canChoose'     => null !== $post_type && current_user_can( $post_type->cap->edit_others_posts ),
			'texts'         => [
				'title'     => __( 'Wybierz autora', 'netivo' ),
				'message'   => __( 'Ta treść nie może być przypisana do konta, które nie ma roli autora (np. administratora), bo jego login mógłby wyciec na stronie. Wybierz autora, do którego zostanie przypisana.', 'netivo' ),
				'label'     => __( 'Autor', 'netivo' ),
				'confirm'   => __( 'Przypisz i zapisz', 'netivo' ),
				'cancel'    => __( 'Anuluj', 'netivo' ),
				'cancelled' => __( 'Zapis anulowany: wybierz autora.', 'netivo' ),
			],
		];

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->asset_url( $file ),
			$is_block ? [ 'wp-hooks', 'wp-data', 'wp-element', 'wp-components', 'wp-editor' ] : [],
			file_exists( $file ) ? (string) filemtime( $file ) : false,
			[ 'in_footer' => true ]
		);

		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.ntAuthorProtection = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * URL of a file inside wp-core, wherever the theme installed it (normally
	 * <theme>/vendor/netivo/wp-core).
	 *
	 * @param string $file Absolute path.
	 *
	 * @return string
	 */
	public function asset_url( string $file ): string {
		$file        = wp_normalize_path( $file );
		$content_dir = wp_normalize_path( WP_CONTENT_DIR );

		if ( str_starts_with( $file, $content_dir . '/' ) ) {
			return content_url( substr( $file, strlen( $content_dir ) ) );
		}

		$root = wp_normalize_path( ABSPATH );
		if ( str_starts_with( $file, $root ) ) {
			return site_url( '/' . ltrim( substr( $file, strlen( $root ) ), '/' ) );
		}

		return '';
	}
}
