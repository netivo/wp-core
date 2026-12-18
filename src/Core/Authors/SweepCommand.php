<?php
/**
 * Created by Netivo for Netivo Core Package.
 *
 * @package Netivo\Core
 */

namespace Netivo\Core\Authors;

use Netivo\Core\CliCommand;

if ( ! defined( 'ABSPATH' ) ) {
	header( 'HTTP/1.0 403 Forbidden' );
	exit;
}

/**
 * `wp netivo authors sweep [--dry-run]`: moves the posts of users who don't count as an author
 * to the default author, as the daily sweep does. Useful right after a data migration.
 */
class SweepCommand extends CliCommand {

	/**
	 * Command name.
	 *
	 * @var string
	 */
	protected string $name = 'netivo authors sweep';

	/**
	 * One-line description.
	 *
	 * @var string
	 */
	protected string $shortdesc = 'Moves posts whose author is not an author (e.g. an administrator) to the default author.';

	/**
	 * Long description.
	 *
	 * @var string
	 */
	protected string $longdesc = 'Creates the default author first if it is missing. The original author is kept in the _nt_original_author post meta. Auto-drafts younger than 12 hours are left alone.';

	/**
	 * SweepCommand constructor.
	 *
	 * @param AuthorProtection $protection    The theme's author protection.
	 * @param bool             $auto_register Whether to register the command now/on cli_init.
	 */
	public function __construct( protected AuthorProtection $protection, bool $auto_register = true ) {
		parent::__construct( $auto_register );
	}

	/**
	 * Runs the sweep, or lists what it would change.
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags and assoc arguments.
	 *
	 * @return void
	 */
	protected function execute( array $args, array $assoc_args ): void { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- signature set by CliCommand.
		$default = $this->protection->get_default_author();

		if ( $this->is_dry_run() ) {
			if ( $default <= 0 ) {
				$this->log( '[dry-run] would create the default author first' );
			}

			$rows = $this->protection->find_posts_to_reassign();
			foreach ( $rows as $row ) {
				$this->log( sprintf( '[dry-run] would reassign %s #%d (author ID %d)', $row->post_type, (int) $row->ID, (int) $row->post_author ) );
			}
			$this->success( sprintf( '%d posts would be reassigned.', count( $rows ) ) );

			return;
		}

		$default = $this->protection->ensure_default_author();
		if ( $default <= 0 ) {
			$this->error( 'The default author could not be created.' );

			return;
		}

		$count = $this->protection->sweep();
		$this->success( sprintf( '%d posts reassigned to the default author (user ID %d).', $count, $default ) );
	}
}
