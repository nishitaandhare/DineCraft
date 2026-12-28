<?php
/**
 * CreateCouponCode.
 * php version 5.6
 *
 * @category CreateCouponCode
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\Woocommerce\Actions;

use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Traits\SingletonLoader;

/**
 * CreateCouponCode
 *
 * @category CreateCouponCode
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class CreateCouponCode extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'WooCommerce';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'wc_create_coupon_code';

	use SingletonLoader;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct();
		add_filter( 'rest_request_before_callbacks', [ $this, 'remove_blank_user_email' ], 10, 3 );
	}

	/**
	 * User Email is optional for this action. A blank value is removed from the
	 * request, so that it is handled the same way as actions without this field.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  REST request.
	 *
	 * @return mixed
	 */
	public function remove_blank_user_email( $response, $handler, $request ) {
		if ( $this->action !== $request->get_param( 'type_event' ) || $this->integration !== $request->get_param( 'integration' ) ) {
			return $response;
		}

		$selected_options = $request->get_param( 'selected_options' );

		if ( is_array( $selected_options ) && isset( $selected_options['wp_user_email'] ) && empty( $selected_options['wp_user_email'] ) ) {
			unset( $selected_options['wp_user_email'] );
			$request->set_param( 'selected_options', $selected_options );
		}

		return $response;
	}

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Generate a coupon code.', 'suretriggers' ),
			'action'   => 'wc_create_coupon_code',
			'function' => [ $this, 'action_listener' ],
		];
		return $actions;
	}

	/**
	 * Action listener.
	 *
	 * @param int   $user_id user_id.
	 * @param int   $automation_id automation_id.
	 * @param array $fields fields.
	 * @param array $selected_options selectedOptions.
	 *
	 * @return void|array|bool
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {
		// User Email is optional, so a user is required only when an email was given.
		if ( ! $user_id && ! empty( $selected_options['wp_user_email'] ) ) {
			$this->log_error( 'User not found.', [ 'automation_id' => $automation_id ] );
			return [
				'status'  => 'error',
				'message' => __( 'User Not found', 'suretriggers' ), 
				
			];
		}

		foreach ( $fields as $field ) {
			if ( array_key_exists( 'validationProps', $field ) && empty( $selected_options[ $field['name'] ] ) ) {
				$this->log_error(
					'Required field is missing.',
					[
						'automation_id' => $automation_id,
						'field'         => $field['name'],
					]
				);
				return [
					'status'  => 'error',
					'message' => __( 'Required field is missing: ', 'suretriggers' ) . $field['name'],
				];
			}
		}

		$coupon_code              = ! empty( $selected_options['coupon_code'] ) ? $selected_options['coupon_code'] : $this->get_coupon_code();
		$description              = $selected_options['description'];
		$discount_type            = $selected_options['discount_type'];
		$coupon_amt               = $selected_options['coupon_amt'];
		$is_free_shipping         = $selected_options['is_free_shipping'] ? 'yes' : 'no';
		$expiry_date              = isset( $selected_options['expiry_date'] ) ? $selected_options['expiry_date'] : '';
		$min_spend                = $selected_options['min_spend'];
		$max_spend                = $selected_options['max_spend'];
		$is_individual            = $selected_options['is_individual'] ? 'yes' : 'no';
		$exclude_sale_items       = $selected_options['exclude_sale_items'] ? 'yes' : 'no';
		$allowed_emails           = ! empty( $selected_options['allowed_emails'] ) ? array_filter( array_map( 'sanitize_email', explode( ',', $selected_options['allowed_emails'] ) ) ) : '';
		$usage_limit_per_coupon   = $selected_options['usage_limit_per_coupon'];
		$limit_items              = $selected_options['limit_items'];
		$usage_limit_per_user     = $selected_options['usage_limit_per_user'];
		$product_cat_ids          = [];
		$product_cat_name         = [];
		$product_cat_exclude_ids  = [];
		$product_cat_exclude_name = [];
		$product_ids              = [];
		$product_names            = [];
		$exclude_product_ids      = [];
		$exclude_product_names    = [];

		if ( isset( $selected_options['product_cat'] ) ) {
			foreach ( $selected_options['product_cat'] as $product_cat ) {
				$product_cat_ids[]  = $product_cat['value'];
				$product_cat_name[] = $product_cat['label'];
			}
		}
		if ( isset( $selected_options['exclude_product_cat'] ) ) {
			foreach ( $selected_options['exclude_product_cat'] as $exclude_product_cat ) {
				$product_cat_exclude_ids[]  = $exclude_product_cat['value'];
				$product_cat_exclude_name[] = $exclude_product_cat['label'];
			}
		}
		if ( isset( $selected_options['product'] ) ) {
			foreach ( $selected_options['product'] as $product ) {
				$product_ids[]   = $product['value'];
				$product_names[] = $product['label'];
			}
		}
		if ( isset( $selected_options['exclude_product'] ) ) {
			foreach ( $selected_options['exclude_product'] as $exclude_product ) {
				$exclude_product_ids[]   = $exclude_product['value'];
				$exclude_product_names[] = $exclude_product['label'];
			}
		}
		$products         = ! empty( $product_ids ) ? implode( ',', array_map( 'intval', $product_ids ) ) : '';
		$exclude_products = ! empty( $exclude_product_ids ) ? implode( ',', array_map( 'intval', $exclude_product_ids ) ) : '';
		$args             = [
			'post_title'   => $coupon_code,
			'post_content' => '',
			'post_status'  => 'publish',
			'post_author'  => $user_id,
			'post_type'    => 'shop_coupon',
			'post_excerpt' => $description,
		];

		$coupon_id = wp_insert_post( $args, true );

		if ( is_wp_error( $coupon_id ) ) {
			$this->log_error(
				'Coupon could not be created.',
				[
					'automation_id' => $automation_id,
					'error'         => $coupon_id->get_error_message(),
				]
			);
			return [
				'status'  => 'error',
				'message' => $coupon_id->get_error_message(),
			];
		}

		$coupon_data = [
			'discount_type'                        => $discount_type,
			'coupon_amount'                        => $coupon_amt,
			'free_shipping'                        => $is_free_shipping,
			'expiry_date'                          => $expiry_date,
			'minimum_amount'                       => $min_spend,
			'maximum_amount'                       => $max_spend,
			'individual_use'                       => $is_individual,
			'exclude_sale_items'                   => $exclude_sale_items,
			'product_ids'                          => $products,
			'product_ids_list'                     => implode( ',', $product_ids ),
			'product_names'                        => $product_names,
			'product_names_list'                   => implode( ',', $product_names ),
			'exclude_product_ids'                  => $exclude_products,
			'exclude_product_ids_list'             => implode( ',', $exclude_product_ids ),
			'exclude_product_names'                => $exclude_product_names,
			'exclude_product_names_list'           => implode( ',', $exclude_product_names ),
			'product_categories'                   => $product_cat_ids,
			'product_categories_list'              => implode( ',', $product_cat_ids ),
			'product_categories_name'              => $product_cat_name,
			'product_categories_name_list'         => implode( ',', $product_cat_name ),
			'exclude_product_categories'           => $product_cat_exclude_ids,
			'exclude_product_categories_list'      => implode( ',', $product_cat_exclude_ids ),
			'exclude_product_categories_name'      => $product_cat_exclude_name,
			'exclude_product_categories_name_list' => implode( ',', $product_cat_exclude_name ),
			'customer_email'                       => $allowed_emails,
			'usage_limit'                          => $usage_limit_per_coupon,
			'limit_usage_to_x_items'               => $limit_items,
			'usage_limit_per_user'                 => $usage_limit_per_user,
		];

		$coupon_meta_fields                 = $coupon_data;
		$coupon_meta_fields['date_expires'] = $expiry_date;

		foreach ( $coupon_meta_fields as $key => $value ) {
			update_post_meta( $coupon_id, $key, $value );
		}

		$user_firstname = get_user_meta( $user_id, 'first_name', true );
		$coupon_code    = get_the_title( $coupon_id );

		$variable_fields                           = $coupon_data;
		$variable_fields['user_first_name']        = $user_firstname;
		$variable_fields['coupon_code']            = $coupon_code;
		$variable_fields['coupon_id']              = $coupon_id;
		$variable_fields['coupon_description']     = $description;
		$variable_fields['client_parse_site_name'] = get_bloginfo( 'name' );

		return $variable_fields;
	}

	/**
	 * Write a failure to the PHP error log.
	 *
	 * @param string $message Log message.
	 * @param array  $context Extra details, without personal data.
	 *
	 * @return void
	 */
	private function log_error( $message, $context ) {
		error_log( '[OttoKit][WooCommerce][Create Coupon] ' . $message . ' ' . wp_json_encode( $context ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * Generate random coupon code.
	 *
	 * @return string|false
	 */
	public function get_coupon_code() {
		return substr( str_shuffle( 'ABCDEFGHJKMNPQRSTUVWXYZ23456789' ), 0, 8 );
	}
}

CreateCouponCode::get_instance();
