<?php
/**
 * Minimal stand-ins for the WordPress classes the code under test type-checks against
 * (WP_User, WP_Post). Only the properties wp-core reads are declared.
 */

declare( strict_types=1 );

if ( ! class_exists( 'WP_User' ) ) {
	#[\AllowDynamicProperties]
	class WP_User {
		public int $ID = 0;

		/** @var string[] */
		public array $roles = [];

		public string $user_login = '';

		public string $display_name = '';

		public function __construct( int $id = 0, array $roles = [], string $user_login = '', string $display_name = '' ) {
			$this->ID           = $id;
			$this->roles        = $roles;
			$this->user_login   = $user_login;
			$this->display_name = $display_name;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	#[\AllowDynamicProperties]
	class WP_Post {
		public int $ID = 0;

		public string $post_type = 'post';

		public string $post_author = '0';

		public function __construct( int $id = 0, string $post_type = 'post', int $post_author = 0 ) {
			$this->ID          = $id;
			$this->post_type   = $post_type;
			$this->post_author = (string) $post_author;
		}
	}
}
