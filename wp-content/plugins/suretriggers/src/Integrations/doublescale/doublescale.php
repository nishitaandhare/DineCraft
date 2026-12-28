<?php
/**
 * DoubleScale CRM core integrations file
 *
 * @since 1.0.0
 * @package SureTrigger
 */

namespace SureTriggers\Integrations\DoubleScale;

use SureTriggers\Controllers\IntegrationsController;
use SureTriggers\Integrations\Integrations;
use SureTriggers\Traits\SingletonLoader;

/**
 * Class DoubleScale
 *
 * @package SureTriggers\Integrations\DoubleScale
 */
class DoubleScale extends Integrations {

	use SingletonLoader;

	/**
	 * ID
	 *
	 * @var string
	 */
	protected $id = 'DoubleScale';

	/**
	 * SureTrigger constructor.
	 */
	public function __construct() {
		$this->name        = __( 'DoubleScale CRM', 'suretriggers' );
		$this->description = __( 'DoubleScale is a self-hosted WordPress CRM for contacts, sales, marketing, booking and helpdesk.', 'suretriggers' );
		$this->icon_url    = SURE_TRIGGERS_URL . 'assets/icons/doublescale.svg';

		parent::__construct();
	}

	/**
	 * Convert a DoubleScale model (Eloquent-style) or array into a flat array.
	 * Models keep their data in a protected `$attributes` property, so a raw
	 * `(array)` cast would leak internal state; use `toArray()` instead.
	 *
	 * @param mixed $entity Entity.
	 * @return array
	 */
	public static function get_entity_context( $entity ) {
		if ( empty( $entity ) ) {
			return [];
		}

		if ( is_object( $entity ) && method_exists( $entity, 'toArray' ) ) {
			$data = $entity->toArray();
			return is_array( $data ) ? $data : [];
		}

		return (array) $entity;
	}

	/**
	 * Build trigger context for a contact plus the tags/lists that were applied or removed.
	 *
	 * @param mixed  $contact  Contact model.
	 * @param array  $term_ids Term IDs.
	 * @param string $type     'tag' or 'list'.
	 * @return array
	 */
	public static function get_contact_terms_context( $contact, $term_ids, $type ) {
		$context = self::get_entity_context( $contact );
		$model   = 'list' === $type ? '\DoubleScale\Modules\Contacts\Models\ListModel' : '\DoubleScale\Modules\Contacts\Models\TagModel';
		$terms   = [];

		$term_ids = array_map( 'absint', (array) $term_ids );

		if ( ! empty( $term_ids ) && class_exists( $model ) ) {
			foreach ( $model::whereIn( 'id', $term_ids )->get() as $term ) {
				$terms[] = [
					'id'   => (int) $term->id,
					'name' => (string) $term->name,
				];
			}
		}

		$context[ $type . '_ids' ]   = $term_ids;
		$context[ $type . 's' ]      = $terms;
		$context[ $type . '_names' ] = implode( ', ', wp_list_pluck( $terms, 'name' ) );

		return $context;
	}

	/**
	 * Normalize a field value (scalar, comma-separated string, or array of
	 * scalars / {value,label} objects) into a flat array of non-empty strings.
	 *
	 * @param mixed $value Raw value.
	 * @return array
	 */
	public static function normalize_items( $value ) {
		if ( empty( $value ) ) {
			return [];
		}

		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		} elseif ( ! is_array( $value ) ) {
			$value = [ $value ];
		}

		$items = [];
		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				if ( isset( $item['value'] ) && is_scalar( $item['value'] ) ) {
					$item = $item['value'];
				} elseif ( isset( $item['label'] ) && is_scalar( $item['label'] ) ) {
					$item = $item['label'];
				} else {
					continue;
				}
			}
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = trim( sanitize_text_field( (string) $item ) );
			if ( '' !== $item ) {
				$items[] = $item;
			}
		}

		return array_values( array_unique( $items ) );
	}

	/**
	 * Resolve tag/list values (IDs or names) to term IDs.
	 *
	 * @param string $type   'tag' or 'list'.
	 * @param mixed  $value  Raw field value.
	 * @param bool   $create Create missing terms by name.
	 * @return array
	 */
	public static function resolve_term_ids( $type, $value, $create ) {
		$model = 'list' === $type ? '\DoubleScale\Modules\Contacts\Models\ListModel' : '\DoubleScale\Modules\Contacts\Models\TagModel';

		if ( ! class_exists( $model ) ) {
			return [];
		}

		$ids = [];
		foreach ( self::normalize_items( $value ) as $item ) {
			$term = null;
			if ( ctype_digit( $item ) ) {
				$term = $model::find( (int) $item );
			}
			if ( ! $term ) {
				$term = $create ? $model::getOrCreate( $item ) : $model::get_by_name( $item );
			}
			if ( $term && ! empty( $term->id ) ) {
				$ids[] = (int) $term->id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Find a contact by ID or email.
	 *
	 * @param array $options Selected options (`contact_id` and/or `email`).
	 * @return \DoubleScale\Modules\Contacts\Models\ContactModel|null
	 */
	public static function find_contact( $options ) {
		$model = '\DoubleScale\Modules\Contacts\Models\ContactModel';

		if ( ! class_exists( '\DoubleScale\Modules\Contacts\Models\ContactModel' ) ) {
			return null;
		}

		if ( ! empty( $options['contact_id'] ) && is_numeric( $options['contact_id'] ) ) {
			$contact = $model::find( absint( $options['contact_id'] ) );
			if ( $contact ) {
				return $contact;
			}
		}

		if ( ! empty( $options['email'] ) && is_string( $options['email'] ) ) {
			return $model::get_by_email( sanitize_email( $options['email'] ) );
		}

		return null;
	}

	/**
	 * Is DoubleScale plugin installed and active.
	 *
	 * @return bool
	 */
	public function is_plugin_installed() {
		return defined( 'DOUBLESCALE_FREE_PLUGIN_LOADED' ) || class_exists( '\DoubleScale\Lifecycle' );
	}

}

IntegrationsController::register( DoubleScale::class );
