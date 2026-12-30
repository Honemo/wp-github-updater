<?php
/**
 * PHPUnit bootstrap file
 *
 * @package honemo\updater
 */

// Composer autoloader.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Load Brain Monkey.
require_once dirname( __DIR__ ) . '/vendor/antecedent/patchwork/Patchwork.php';

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal WP_Error stand-in for unit tests (WordPress core is not loaded).
	 */
	class WP_Error {
		/**
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 */
		public function __construct( private string $code = '', private string $message = '' ) {
		}

		/**
		 * @return string
		 */
		public function get_error_code(): string {
			return $this->code;
		}

		/**
		 * @return string
		 */
		public function get_error_message(): string {
			return $this->message;
		}
	}
}
