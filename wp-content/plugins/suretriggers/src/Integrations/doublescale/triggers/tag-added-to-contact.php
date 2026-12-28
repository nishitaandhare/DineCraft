<?php
/**
 * TagAddedToContactDoubleScale.
 * php version 5.6
 *
 * @category TagAddedToContactDoubleScale
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\DoubleScale\Triggers;

use SureTriggers\Controllers\AutomationController;
use SureTriggers\Integrations\DoubleScale\DoubleScale;
use SureTriggers\Traits\SingletonLoader;

if ( ! class_exists( 'TagAddedToContactDoubleScale' ) ) :

	/**
	 * TagAddedToContactDoubleScale
	 *
	 * @category TagAddedToContactDoubleScale
	 * @package  SureTriggers
	 * @author   BSF <username@example.com>
	 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
	 * @link     https://www.brainstormforce.com/
	 * @since    1.0.0
	 *
	 * @psalm-suppress UndefinedTrait
	 */
	class TagAddedToContactDoubleScale {

		/**
		 * Integration type.
		 *
		 * @var string
		 */
		public $integration = 'DoubleScale';

		/**
		 * Trigger name.
		 *
		 * @var string
		 */
		public $trigger = 'tag_added_to_contact_doublescale';

		use SingletonLoader;

		/**
		 * Constructor
		 *
		 * @since  1.0.0
		 */
		public function __construct() {
			add_filter( 'sure_trigger_register_trigger', [ $this, 'register' ] );
		}

		/**
		 * Register action.
		 *
		 * @param array $triggers trigger data.
		 * @return array
		 */
		public function register( $triggers ) {
			$triggers[ $this->integration ][ $this->trigger ] = [
				'label'         => __( 'Tag Added to Contact', 'suretriggers' ),
				'action'        => 'tag_added_to_contact_doublescale',
				'common_action' => 'doublescale_contact_tag_apply',
				'function'      => [ $this, 'trigger_listener' ],
				'priority'      => 10,
				'accepted_args' => 2,
			];

			return $triggers;
		}

		/**
		 * Trigger listener
		 *
		 * @param mixed $entity Contact model.
		 * @param array $term_ids Applied/removed tag IDs.
		 *
		 * @return void
		 */
		public function trigger_listener( $entity, $term_ids = [] ) {
			if ( empty( $entity ) ) {
				return;
			}

			$context = DoubleScale::get_contact_terms_context( $entity, $term_ids, 'tag' );

			AutomationController::sure_trigger_handle_trigger(
				[
					'trigger' => $this->trigger,
					'context' => $context,
				]
			);
		}
	}

	/**
	 * Ignore false positive
	 *
	 * @psalm-suppress UndefinedMethod
	 */
	TagAddedToContactDoubleScale::get_instance();

endif;
