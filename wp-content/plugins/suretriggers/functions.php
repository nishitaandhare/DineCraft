<?php
/**
 * Global AutomatePlug Functions.
 *
 * @package  Automateplug
 */

/**
 * Safely unserialize a value, blocking PHP object instantiation.
 *
 * Drop-in replacement for unserialize() / maybe_unserialize() on any data
 * that originates from user input or external storage. Uses is_serialized()
 * to detect serialized strings without calling unserialize(), then deserializes
 * with allowed_classes => false so no PHP objects are ever instantiated.
 *
 * @param mixed $data Value to unserialize.
 * @return mixed Unserialized value, or original value if not serialized.
 */
function st_safe_unserialize( $data ) {
	if ( ! is_string( $data ) || ! is_serialized( $data ) ) {
		return $data;
	}
	// PHP 5.6 has no allowed_classes option (unserialize() takes one
	// argument there and would return null): refuse anything containing an
	// object instead.
	if ( PHP_VERSION_ID < 70000 ) {
		if ( preg_match( '/(^|[;{}])\s*[OC]:[+\-]?\d+:"/', $data ) ) {
			return false;
		}
		return @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged
	}
	// phpcs:ignore PHPCompatibility.FunctionUse.NewFunctionParameters.unserialize_optionsFound -- allowed_classes requires PHP 7.0+; WP minimum is 7.2+
	return unserialize( $data, [ 'allowed_classes' => false ] );
}

/**
 * Check whether a user's sign-in details are off limits to automations.
 *
 * Actions that update an existing user ("Update User", "Create User If Not
 * Exists" and ProfilePress "Add/Update Customer") can change the user's
 * password, email and username from `selected_options`. On an
 * administrator that is an account takeover, so those three fields are
 * left unchanged when the target user can manage the site or promote
 * users (change other users' roles), on this site or, on multisite, any
 * site of the network they belong to. Every other
 * field (names, display name, URL, meta) still updates as before.
 *
 * Site owners who deliberately need an automation to change an
 * administrator's sign-in details can return false from the
 * `suretriggers_is_protected_user` filter.
 *
 * @param int $user_id User being updated.
 * @return bool True if the user's password, email and username must not be changed.
 */
function st_is_protected_user( $user_id ) {
	$user_id = absint( $user_id );

	if ( ! $user_id ) {
		return false;
	}

	$is_protected = user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'promote_users' );

	// Users are shared across a network, so an administrator of any site in
	// it is protected, not only of the site running the automation.
	if ( ! $is_protected && is_multisite() ) {
		if ( is_super_admin( $user_id ) ) {
			$is_protected = true;
		} else {
			$current_blog_id = get_current_blog_id();
			foreach ( array_keys( get_blogs_of_user( $user_id ) ) as $blog_id ) {
				if ( (int) $blog_id === $current_blog_id ) {
					continue;
				}
				switch_to_blog( (int) $blog_id );
				$is_protected = user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'promote_users' );
				restore_current_blog();
				if ( $is_protected ) {
					break;
				}
			}
		}
	}

	return (bool) apply_filters( 'suretriggers_is_protected_user', $is_protected, $user_id );
}

/**
 * Check whether an automation is allowed to assign the given role to a user.
 *
 * Role-assignment actions (WordPress "Change Role"/"Add New Role", Ultimate
 * Member equivalents, user-creation actions, etc.) take the role as a plain
 * string from the automation's `selected_options`. That value can originate
 * from a hard-coded dropdown choice, but it can just as easily come from a
 * mapped field fed by an incoming webhook, form submission, or raw REST
 * request body — there is no reliable way at execution time to tell those
 * apart. `administrator` is therefore blocked by default so no automation
 * can be used, intentionally or via a spoofed payload, to escalate a user to
 * Administrator. Site owners who deliberately need an automation to grant
 * Administrator can restore that via the `suretriggers_blocked_user_roles`
 * filter.
 *
 * @param string $role Role slug requested by the automation.
 * @return bool True if the role may be assigned, false if it is blocked.
 */
function st_is_assignable_user_role( $role ) {
	if ( ! is_string( $role ) || '' === $role ) {
		return false;
	}

	$blocked_roles = apply_filters( 'suretriggers_blocked_user_roles', [ 'administrator' ] );

	if ( ! is_array( $blocked_roles ) ) {
		$blocked_roles = [ 'administrator' ];
	}

	$blocked_roles = array_map( 'strtolower', $blocked_roles );

	if ( in_array( strtolower( $role ), $blocked_roles, true ) ) {
		return false;
	}

	// Blocking the name alone is not enough: a role under any other name can
	// carry Administrator-level capabilities (for example one made with the
	// "Create Role" action). Sites that removed `administrator` from the
	// blocked list have opted in to granting admin access, so they skip this.
	if ( in_array( 'administrator', $blocked_roles, true ) && function_exists( 'get_role' ) ) {
		$role_object = get_role( $role );
		if ( $role_object && st_capabilities_grant_admin_access( (array) $role_object->capabilities ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Capabilities that only Administrators have on a standard site.
 *
 * No built-in role below Administrator (Editor, Author, Contributor,
 * Subscriber) nor WooCommerce's Shop Manager/Customer has any of these, so
 * blocking them never stops an automation from assigning those roles.
 * edit_users and promote_users are included because a user with either
 * can change an Administrator's email or role and so take over the site.
 *
 * @param bool $for_new_role True when an automation is creating a role. New
 *                           roles may not get create_users or
 *                           unfiltered_html either.
 * @return string[]
 */
function st_get_blocked_role_capabilities( $for_new_role = false ) {
	$capabilities = [
		'manage_options',
		'install_plugins',
		'activate_plugins',
		'update_plugins',
		'delete_plugins',
		'edit_plugins',
		'upload_plugins',
		'install_themes',
		'update_themes',
		'delete_themes',
		'edit_themes',
		'upload_themes',
		'switch_themes',
		'edit_files',
		'update_core',
		'update_php',
		'install_languages',
		'update_languages',
		'manage_privacy_options',
		'edit_users',
		'promote_users',
		'delete_users',
		'remove_users',
		'unfiltered_upload',
		'level_10',
		'manage_network',
		'manage_sites',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'create_sites',
		'delete_sites',
		'upgrade_network',
		'setup_network',
	];

	// Editors have unfiltered_html on single sites, so it only blocks new roles.
	if ( $for_new_role ) {
		$capabilities = array_merge( $capabilities, [ 'create_users', 'unfiltered_html' ] );
	}

	/**
	 * Filter the capabilities an automation may not grant through a role.
	 *
	 * @param string[] $capabilities Capability names.
	 * @param bool     $for_new_role Whether a new role is being created.
	 */
	$capabilities = apply_filters( 'suretriggers_blocked_role_capabilities', $capabilities, $for_new_role );

	return is_array( $capabilities ) ? array_map( 'strtolower', $capabilities ) : [];
}

/**
 * Check whether a capability map grants any blocked (admin-level) capability.
 *
 * @param array<string, mixed> $capabilities Capability => granted map, as stored on a role.
 * @param bool                 $for_new_role See st_get_blocked_role_capabilities().
 * @return bool
 */
function st_capabilities_grant_admin_access( $capabilities, $for_new_role = false ) {
	$blocked = st_get_blocked_role_capabilities( $for_new_role );

	foreach ( $capabilities as $capability => $granted ) {
		if ( $granted && in_array( strtolower( (string) $capability ), $blocked, true ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Check whether an automation is allowed to write the given user meta key.
 *
 * Actions that write user meta by a key from `selected_options` ("Set User
 * Meta", the user meta mapping in "Create User If Not Exists" and the
 * Fluent Forms "Register a New User" action) must not touch the keys
 * WordPress uses for roles, capabilities, login sessions and Application
 * Passwords. Writing those directly would grant Administrator and skip the
 * same rule `st_is_assignable_user_role()` enforces for role actions.
 *
 * The key is normalised the way WordPress and MySQL would see it before the
 * check: slashes are removed (update_metadata() unslashes the key), it is
 * lower-cased and trimmed (the usermeta collation ignores case and trailing
 * spaces), and keys with non-ASCII or control characters are refused. On multisite, every site's `{prefix}{id}_capabilities` and
 * `{prefix}{id}_user_level` key is covered.
 *
 * Site owners who deliberately need an automation to write one of these
 * keys can change the list with the `suretriggers_protected_user_meta_keys`
 * filter.
 *
 * @param string $meta_key Meta key requested by the automation.
 * @return bool True if the key may be written, false if it is protected.
 */
function st_is_writable_user_meta_key( $meta_key ) {
	if ( ! is_scalar( $meta_key ) ) {
		return false;
	}

	$key = strtolower( trim( wp_unslash( (string) $meta_key ) ) );

	if ( '' === $key ) {
		return false;
	}

	// MySQL compares meta_key with the table collation, which ignores
	// accents, character width and some control characters, so a key like
	// "wp_capabilitiés" can update the real wp_capabilities row. Only plain
	// printable ASCII keys are accepted.
	if ( preg_match( '/[^\x20-\x7E]/', $key ) ) {
		return false;
	}

	global $wpdb;

	$protected_keys = apply_filters(
		'suretriggers_protected_user_meta_keys',
		[
			$wpdb->get_blog_prefix() . 'capabilities',
			$wpdb->get_blog_prefix() . 'user_level',
			'session_tokens',
			'_application_passwords',
		]
	);

	if ( ! is_array( $protected_keys ) ) {
		$protected_keys = [];
	}

	if ( in_array( $key, array_map( 'strtolower', $protected_keys ), true ) ) {
		return false;
	}

	// Per-site role keys on multisite, e.g. wp_2_capabilities. Skipped when
	// the filter has removed the main site's capabilities key, so the filter
	// stays the single switch.
	if ( in_array( strtolower( $wpdb->get_blog_prefix() . 'capabilities' ), array_map( 'strtolower', $protected_keys ), true ) ) {
		$pattern = '/^' . preg_quote( strtolower( $wpdb->base_prefix ), '/' ) . '(\d+_)?(capabilities|user_level)$/';
		if ( preg_match( $pattern, $key ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Get or prepare user id.
 *
 * @return int
 */
function ap_get_current_user_id() {

	$user_id = get_current_user_id();

	if ( $user_id ) {
		return $user_id;
	}

	if ( ! session_id() ) { //phpcs:ignore
		session_start(); //phpcs:ignore
	}

	if ( isset( $_SESSION['ap_user_identifier'] ) ) {
		return $_SESSION['ap_user_identifier']; //phpcs:ignore
	}

	$ap_user_id                     = wp_rand( 1000000000, 9999999999 );
	$_SESSION['ap_user_identifier'] = $ap_user_id; //phpcs:ignore

	return $_SESSION['ap_user_identifier']; //phpcs:ignore

}

/**
 * Get or prepare user id.
 *
 * @param string $email user email.
 *
 * @return int|bool
 */
function ap_get_user_id_from_email( $email ) {

	if ( empty( $email ) || ! email_exists( $email ) ) {
		return false;
	}

	$get_user = get_user_by( 'email', $email );
	if ( ! $get_user instanceof WP_User ) {
		return false;
	}
	return intval( $get_user->ID );

}

add_action(
	'in_admin_header',
	function () {
		if ( isset( $_GET['page'] ) && 'suretriggers' === sanitize_text_field( $_GET['page'] ) ) { // phpcs:ignore
			remove_all_actions( 'admin_notices' );
			remove_all_actions( 'all_admin_notices' );
		}
	},
	999
);

add_action( 'wp_login', 'suretrigger_capture_login_time', 10, 2 );

/**
 * Login time.
 *
 * @param string $user_login user login.
 * @param object $user user.
 * @return void
 */
function suretrigger_capture_login_time( $user_login, $user ) {
	if ( ! property_exists( $user, 'ID' ) ) {
		return;
	}
	update_user_meta( $user->ID, 'st_last_login', time() );
}

/**
 * Add 5-star rating display to plugin row.
 */
add_filter( 'plugin_row_meta', 'suretriggers_add_plugin_rating', 10, 2 );

/**
 * Add 5-star rating to plugin meta row.
 *
 * @param array  $links An array of the plugin's metadata.
 * @param string $file Path to the plugin file relative to the plugins directory.
 * @return array Modified array of plugin metadata.
 */
function suretriggers_add_plugin_rating( $links, $file ) {
	if ( plugin_basename( SURE_TRIGGERS_FILE ) === $file ) {
		// Check if user has already clicked the rating (stored in user meta).
		$user_id        = get_current_user_id();
		$rating_clicked = get_user_meta( $user_id, 'suretriggers_rating_clicked', true );
		
		// If rating has been clicked, don't show it.
		if ( $rating_clicked ) {
			return $links;
		}
		
		$rating_html  = '<span class="suretriggers-rating-wrapper" id="suretriggers-rating-wrapper">';
		$rating_html .= '<a href="https://wordpress.org/support/plugin/suretriggers/reviews/" target="_blank" class="suretriggers-rating-link" title="Rate this plugin" aria-label="Rate SureTriggers 5 stars on WordPress.org">';
		$rating_html .= '<span class="star-rating" role="img" aria-label="5 out of 5 stars">';
		for ( $i = 1; $i <= 5; $i++ ) {
			$rating_html .= '<span class="star star-full" aria-hidden="true"></span>';
		}
		$rating_html .= '</span>';
		$rating_html .= '<span class="screen-reader-text">Rate this plugin</span>';
		$rating_html .= '</a>';
		$rating_html .= '</span>';
		$links[]      = $rating_html;
	}
	return $links;
}

/**
 * Enqueue rating styles for plugin meta row.
 */
add_action( 'admin_enqueue_scripts', 'suretriggers_enqueue_rating_styles' );

/**
 * Enqueue CSS styles for 5-star rating display.
 * Following modular CSS organization best practices.
 *
 * @return void
 */
function suretriggers_enqueue_rating_styles() {
	// Only enqueue on plugins page where rating is displayed.
	$screen = get_current_screen();
	if ( $screen && 'plugins' === $screen->id ) {
		wp_enqueue_style(
			'suretriggers-rating',
			plugin_dir_url( SURE_TRIGGERS_FILE ) . 'assets/css/st-rating.css',
			[],
			defined( 'SURE_TRIGGERS_VER' ) ? SURE_TRIGGERS_VER : '1.0.0'
		);
		
		wp_enqueue_script(
			'suretriggers-rating-js',
			plugin_dir_url( SURE_TRIGGERS_FILE ) . 'assets/js/st-rating.js',
			[ 'jquery' ],
			defined( 'SURE_TRIGGERS_VER' ) ? SURE_TRIGGERS_VER : '1.0.0',
			true
		);
		
		// Localize script with AJAX URL and nonce.
		wp_localize_script(
			'suretriggers-rating-js',
			'suretriggers_rating_ajax',
			[
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'suretriggers_rating_nonce' ),
			]
		);
	}
}

/**
 * Handle AJAX request to mark rating as clicked.
 */
add_action( 'wp_ajax_suretriggers_rating_clicked', 'suretriggers_handle_rating_clicked' );

/**
 * Mark rating as clicked for current user.
 *
 * @return void
 */
function suretriggers_handle_rating_clicked() {
	// Check if nonce is set and verify it.
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'suretriggers_rating_nonce' ) ) {
		wp_die( 'Security check failed' );
	}
	
	// Mark rating as clicked for current user.
	$user_id = get_current_user_id();
	if ( $user_id ) {
		update_user_meta( $user_id, 'suretriggers_rating_clicked', true );
		wp_send_json_success( 'Rating marked as clicked' );
	} else {
		wp_send_json_error( 'User not logged in' );
	}
}

/**
 * SureTrigger Trigger Button shortcode.
 *
 * @param array $atts Attributes.
 * @param null  $content Content.
 * @return string|bool
 */
function suretrigger_button( $atts, $content = null ) {
	$atts = shortcode_atts(
		[
			'id'                   => 0,
			'button_label'         => __( 'Click here', 'suretriggers' ),
			'user_redirect_url'    => '',
			'visitor_redirect_url' => '',
			'button_class'         => 'suretrigger_button',
			'button_id'            => 'suretrigger_button',
			'click_loading_label'  => __( 'Clicking...', 'suretriggers' ),
			'after_clicked_label'  => __( 'Clicked!!', 'suretriggers' ),
			'click_once'           => 'true',
			'cookie_duration'      => '15',
		],
		$atts,
		'trigger_button' 
	);
	ob_start();
	$user_id = get_current_user_id();
	?>

	<form method="post" class="suretrigger_button_form" id="suretrigger_button_form_<?php echo esc_attr( (string) $atts['id'] ); ?>">
		<input type="hidden" name="st_trigger_id" value="<?php echo esc_attr( (string) $atts['id'] ); ?>" />
		<input type="hidden" name="st_nonce" value="<?php echo esc_attr( wp_create_nonce( 'suretrigger_form' ) ); ?>"/>
		<input type="hidden" name="st_login_url" value="<?php echo esc_attr( $atts['user_redirect_url'] ); ?>"/>
		<input type="hidden" name="st_non_login_url" value="<?php echo esc_attr( $atts['visitor_redirect_url'] ); ?>"/>
		<input type="hidden" name="st_click" value="<?php echo esc_attr( $atts['click_once'] ); ?>"/>
		<input type="hidden" name="st_button_label" value="<?php echo esc_attr( $atts['button_label'] ); ?>"/>
		<input type="hidden" name="st_loading_label" value="<?php echo esc_attr( $atts['click_loading_label'] ); ?>"/>
		<input type="hidden" name="st_clicked_label" value="<?php echo esc_attr( $atts['after_clicked_label'] ); ?>"/>
		<input type="hidden" name="action" value="handle_trigger_button_click"/>
		<input type="hidden" name="st_cookie_duration" value="<?php echo esc_attr( $atts['cookie_duration'] ); ?>"/>
		<input type="hidden" name="st_user_id" value="<?php echo esc_attr( (string) $user_id ); ?>"/>
		<?php
		global $post;
		$button_post_id = 0;
		if ( ! empty( $post ) && is_object( $post ) && isset( $post->ID ) && isset( $post->post_title ) ) {
			$button_post_id = absint( $post->ID );
			?>
			<input type="hidden" name="st_button_post_id" value="<?php echo esc_attr( $post->ID ); ?>"/>
			<input type="hidden" name="st_button_post_title" value="<?php echo esc_attr( $post->post_title ); ?>"/>
			<?php
		}
		$signature = st_trigger_button_signature(
			sanitize_text_field( (string) $atts['id'] ),
			$user_id,
			sanitize_text_field( (string) $atts['click_once'] ),
			sanitize_text_field( (string) $atts['cookie_duration'] ),
			$button_post_id
		);
		?>
		<input type="hidden" name="st_signature" value="<?php echo esc_attr( $signature ); ?>"/>
		<?php
		$cookie_name     = 'st_trigger_button_clicked_' . esc_attr( (string) $atts['id'] );
		$already_clicked = isset( $_COOKIE[ $cookie_name ] ) && 'yes_' . $user_id == $_COOKIE[ $cookie_name ];
		if ( ! $already_clicked && 'true' === $atts['click_once'] ) {
			$already_clicked = st_trigger_button_is_clicked( (string) $atts['id'], $user_id );
		}
		if ( $already_clicked ) {
			?>
			<button type="button" class="<?php echo esc_attr( $atts['button_class'] ); ?>" id="<?php echo esc_attr( $atts['button_id'] ); ?>"><?php echo esc_html( $atts['after_clicked_label'] ); ?></button>
			<?php
		} else {
			?>
			<button type="button" class="<?php echo esc_attr( $atts['button_class'] ); ?>" id="<?php echo esc_attr( $atts['button_id'] ); ?>" onclick="st_trigger_ajax(this);return false;"><?php echo esc_html( $atts['button_label'] ); ?></button>
			<?php
		}
		?>
	</form>

	<?php
	return ob_get_clean();
}
add_shortcode( 'st_trigger_button', 'suretrigger_button' );

/**
 * SureTrigger Trigger Button custom style.
 *
 * @return void
 */
function suretrigger_button_custom_style() {
	wp_enqueue_style( 'st-trigger-button-style', SURE_TRIGGERS_URL . 'assets/css/st-trigger-button.css', [], SURE_TRIGGERS_VER );
	wp_enqueue_script( 'st-trigger-button-script', SURE_TRIGGERS_URL . 'assets/js/st-trigger-button.js', [], SURE_TRIGGERS_VER, true );
	wp_localize_script( 'st-trigger-button-script', 'st_ajax_object', [ 'ajax_url' => admin_url( 'admin-ajax.php' ) ] );
}
add_action( 'wp_enqueue_scripts', 'suretrigger_button_custom_style' );

/**
 * SureTrigger Trigger Button action.
 * 
 * @return void
 */
function suretrigger_trigger_button_action() {

	// Trigger the custom hook before ajax response.
	do_action( 'st_trigger_button_before_click_hook' );

	if ( ! isset( $_POST['st_nonce'] ) || ! wp_verify_nonce( wp_strip_all_tags( $_POST['st_nonce'] ), 'suretrigger_form' ) ) {
		wp_send_json_error( [ 'error' => 'Invalid nonce' ] );
	}

	if ( is_user_logged_in() ) {
		$user_id = get_current_user_id();

		if ( isset( $_POST['st_trigger_id'] ) && ! empty( $_POST['st_trigger_id'] ) ) {

			$st_trigger_id = sanitize_text_field( wp_unslash( $_POST['st_trigger_id'] ) );

			$cookie_duration = isset( $_POST['st_cookie_duration'] ) ? sanitize_text_field( wp_unslash( $_POST['st_cookie_duration'] ) ) : '';
			$st_click        = isset( $_POST['st_click'] ) ? sanitize_text_field( wp_unslash( $_POST['st_click'] ) ) : '';
			$button_post_id  = isset( $_POST['st_button_post_id'] ) ? absint( wp_unslash( $_POST['st_button_post_id'] ) ) : 0;
			$signature       = isset( $_POST['st_signature'] ) ? sanitize_text_field( wp_unslash( $_POST['st_signature'] ) ) : '';

			// The button's settings come from the rendered shortcode, so they must match what was signed for this user.
			$expected = st_trigger_button_signature( $st_trigger_id, $user_id, $st_click, $cookie_duration, $button_post_id );
			if ( '' === $signature || ! hash_equals( $expected, $signature ) ) {
				wp_send_json_error( [ 'error' => 'Invalid button' ] );
			}

			// Enforce "click once" on the server; the browser cookie alone can be skipped.
			// The click is claimed before the trigger fires, so a double-click or replay can't fire it twice.
			$claim = '';
			if ( 'true' === $st_click ) {
				$claim = st_trigger_button_claim_click( $st_trigger_id, $user_id );
				if ( '' === $claim ) {
					wp_send_json_error( [ 'error' => 'Already clicked' ] );
				}
			}

			$post_data = [];

			if ( $button_post_id ) {
				$post_data['parent_post_id']    = (string) $button_post_id;
				$post_data['parent_post_title'] = (string) get_post_field( 'post_title', $button_post_id );
			}
			do_action( 'st_trigger_button_action', $st_trigger_id, $user_id, sanitize_text_field( $cookie_duration ), $st_click, $post_data );

			// The trigger records the click when an automation ran; if nothing ran, release the claim.
			if ( '' !== $claim ) {
				st_trigger_button_release_claim( $st_trigger_id, $user_id, $claim );
			}
			
			if ( isset( $_POST['st_login_url'] ) && ! empty( $_POST['st_login_url'] ) ) {
				wp_send_json_success( esc_url_raw( $_POST['st_login_url'] ) );
			}
		}
	} else {
		if ( isset( $_POST['st_non_login_url'] ) && ! empty( $_POST['st_non_login_url'] ) ) {
			wp_send_json_success( esc_url_raw( $_POST['st_non_login_url'] ) );
		} else {
			wp_send_json_success( wp_login_url() );
		}
	}

	// Trigger the custom hook after ajax response.
	do_action( 'st_trigger_button_after_click_hook' );

	wp_die();
}
add_action( 'wp_ajax_handle_trigger_button_click', 'suretrigger_trigger_button_action' );
add_action( 'wp_ajax_nopriv_handle_trigger_button_click', 'suretrigger_trigger_button_action' );

/**
 * SureTrigger Trigger Button set cookie.
 * 
 * @param int $st_trigger_id Trigger ID.
 * @param int $user_id User ID.
 * @param int $cookie_duration Cookie Duration.
 * 
 * @return void
 */
function st_trigger_button_set_cookie( $st_trigger_id, $user_id, $cookie_duration ) {
	// Set the cookie.
	$cookie_name  = 'st_trigger_button_clicked_' . $st_trigger_id;
	$cookie_value = 'yes_' . $user_id;
	if ( isset( $cookie_duration ) ) {
		$expiration = time() + 60 * 60 * 24 * intval( $cookie_duration ); // Set the expiration time as per user requested.
	} else {
		$expiration = time() + 60 * 60 * 24 * 15;
	}

	if ( ! defined( 'COOKIEPATH' ) ) {
		define( 'COOKIEPATH', '/' );
	}

	if ( ! defined( 'COOKIE_DOMAIN' ) ) {
		define( 'COOKIE_DOMAIN', false );
	}

	$secure = is_ssl();
	setcookie( $cookie_name, $cookie_value, $expiration, COOKIEPATH, COOKIE_DOMAIN, $secure, true ); // phpcs:ignore

	// Keep a server-side record too, so "click once" can't be skipped by dropping the cookie.
	// An empty or zero duration makes the cookie expire at once (no restriction), so nothing is stored for it.
	if ( $user_id && intval( $cookie_duration ) > 0 ) {
		update_user_meta( (int) $user_id, st_trigger_button_meta_key( (string) $st_trigger_id ), $expiration );
	}
}
add_action( 'st_trigger_button_set_cookie', 'st_trigger_button_set_cookie', 10, 3 );

/**
 * User meta key that records a Trigger Button click.
 *
 * The ID is hashed rather than passed through sanitize_key(), so IDs such as
 * "Promo.1" and "promo1" get separate records.
 *
 * @param string $st_trigger_id Trigger ID.
 *
 * @return string
 */
function st_trigger_button_meta_key( $st_trigger_id ) {
	return 'st_trigger_button_clicked_' . md5( sanitize_text_field( (string) $st_trigger_id ) );
}

/**
 * Whether the user already clicked this Trigger Button and the click has not expired.
 *
 * @param string $st_trigger_id Trigger ID.
 * @param int    $user_id User ID.
 *
 * @return bool
 */
function st_trigger_button_is_clicked( $st_trigger_id, $user_id ) {
	if ( ! $user_id ) {
		return false;
	}

	$expires = (int) get_user_meta( (int) $user_id, st_trigger_button_meta_key( $st_trigger_id ), true );

	return $expires > time();
}

/**
 * Claim a "click once" Trigger Button click for the user before the trigger fires.
 *
 * Only one request can hold the claim, so parallel or replayed requests are
 * rejected. The claim is short-lived, so a request that dies mid-way does not
 * lock the user out.
 *
 * @param string $st_trigger_id Trigger ID.
 * @param int    $user_id User ID.
 *
 * @return string Claim value, or an empty string if the button was already clicked.
 */
function st_trigger_button_claim_click( $st_trigger_id, $user_id ) {
	$user_id = (int) $user_id;
	if ( ! $user_id ) {
		return '';
	}

	$meta_key = st_trigger_button_meta_key( $st_trigger_id );
	$existing = get_user_meta( $user_id, $meta_key, true );
	if ( '' !== $existing && false !== $existing ) {
		if ( (int) $existing > time() ) {
			return '';
		}
		// The earlier click has expired; clear it so it can be claimed again.
		delete_user_meta( $user_id, $meta_key, $existing );
	}

	$claim = ( time() + 5 * MINUTE_IN_SECONDS ) . '|' . wp_generate_password( 12, false );
	if ( ! add_user_meta( $user_id, $meta_key, $claim, true ) ) {
		return '';
	}

	// Two requests can both pass the unique check; the oldest row wins.
	$values = get_user_meta( $user_id, $meta_key, false );
	if ( ! is_array( $values ) || empty( $values ) || (string) reset( $values ) !== $claim ) {
		delete_user_meta( $user_id, $meta_key, $claim );
		return '';
	}

	return $claim;
}

/**
 * Release a click claim that no automation turned into a recorded click.
 *
 * @param string $st_trigger_id Trigger ID.
 * @param int    $user_id User ID.
 * @param string $claim Claim value from st_trigger_button_claim_click().
 *
 * @return void
 */
function st_trigger_button_release_claim( $st_trigger_id, $user_id, $claim ) {
	$meta_key = st_trigger_button_meta_key( $st_trigger_id );
	if ( (string) get_user_meta( (int) $user_id, $meta_key, true ) === $claim ) {
		delete_user_meta( (int) $user_id, $meta_key, $claim );
	}
}

/**
 * Signature over a rendered Trigger Button's settings, bound to the viewing user.
 *
 * The button's trigger ID, click-once flag, cookie duration and page are sent
 * back as hidden fields; the signature stops a user from changing them or
 * firing a button that was never shown to them.
 *
 * @param string $st_trigger_id Trigger ID.
 * @param int    $user_id User ID.
 * @param string $click_once Click-once flag.
 * @param string $cookie_duration Cookie duration in days.
 * @param int    $post_id Page the button was rendered on, 0 if none.
 *
 * @return string
 */
function st_trigger_button_signature( $st_trigger_id, $user_id, $click_once, $cookie_duration, $post_id ) {
	$data = implode( '|', [ 'st_trigger_button', (string) $st_trigger_id, (string) absint( $user_id ), (string) $click_once, (string) $cookie_duration, (string) absint( $post_id ) ] );

	return wp_hash( $data, 'nonce' );
}

/**
 * Detect the image type of downloaded file contents.
 *
 * Used by actions that save an image fetched from a URL, so only real
 * images are stored and the file extension comes from the content, not the
 * URL. Falls back to the file signature for WebP (PHP < 7.1) and AVIF
 * (PHP < 8.1), which getimagesizefromstring() does not recognise there.
 *
 * @param string $data File contents.
 * @return string|null File extension (jpg, png, gif, webp, avif, bmp, ico), or null if not an image.
 */
function st_detect_image_extension( $data ) {
	if ( ! is_string( $data ) || strlen( $data ) < 12 ) {
		return null;
	}

	$extensions = [
		'image/jpeg'               => 'jpg',
		'image/png'                => 'png',
		'image/gif'                => 'gif',
		'image/webp'               => 'webp',
		'image/avif'               => 'avif',
		'image/bmp'                => 'bmp',
		'image/x-ms-bmp'           => 'bmp',
		'image/vnd.microsoft.icon' => 'ico',
		'image/x-icon'             => 'ico',
	];

	$info = @getimagesizefromstring( $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged
	if ( is_array( $info ) && ! empty( $info['mime'] ) && isset( $extensions[ $info['mime'] ] ) ) {
		return $extensions[ $info['mime'] ];
	}

	if ( 'RIFF' === substr( $data, 0, 4 ) && 'WEBP' === substr( $data, 8, 4 ) ) {
		return 'webp';
	}

	if ( 'ftyp' === substr( $data, 4, 4 ) && in_array( substr( $data, 8, 4 ), [ 'avif', 'avis' ], true ) ) {
		return 'avif';
	}

	return null;
}
