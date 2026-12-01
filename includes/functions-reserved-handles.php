<?php
/**
 * Reserved handles.
 *
 * Profiles are reachable at {handle}.wasmormon.org via a Cloudflare wildcard
 * redirect to /profile/{handle}. Some subdomains are used for other things
 * (apps served by Cloudflare Workers, www, etc.), so those names must never
 * become user handles.
 *
 * Keep this list in sync with the exclusion list in the Cloudflare redirect rule.
 *
 * @package wasmo
 */

/**
 * Get the list of reserved handles (lowercase).
 *
 * @return string[]
 */
function wasmo_get_reserved_handles() {
	$reserved = array(
		// Subdomains currently in use.
		'www',
		'play',
		'shelflife',

		// Likely future subdomains / infrastructure.
		'api',
		'app',
		'apps',
		'admin',
		'administrator',
		'assets',
		'blog',
		'cdn',
		'dev',
		'docs',
		'help',
		'mail',
		'email',
		'news',
		'shop',
		'staging',
		'static',
		'status',
		'store',
		'support',
		'test',

		// Site sections that would be confusing as handles.
		'profile',
		'profiles',
		'login',
		'register',
		'random',
		'wasmormon',
	);

	/**
	 * Filter the reserved handles.
	 *
	 * @param string[] $reserved Lowercase reserved handles.
	 */
	$reserved = apply_filters( 'wasmo_reserved_handles', $reserved );

	return array_values( array_unique( array_map( 'strtolower', (array) $reserved ) ) );
}

/**
 * Whether a username (or the profile slug derived from it) is reserved.
 *
 * WordPress builds the profile slug (user_nicename) with sanitize_title(), so
 * "Play." becomes "play". Check both the raw lowercase login and that slug.
 *
 * @param string $handle Username or slug.
 * @return bool
 */
function wasmo_is_reserved_handle( $handle ) {
	$handle = strtolower( trim( (string) $handle ) );
	if ( '' === $handle ) {
		return false;
	}

	$reserved   = wasmo_get_reserved_handles();
	$candidates = array( $handle, sanitize_title( $handle ) );

	foreach ( $candidates as $candidate ) {
		if ( in_array( $candidate, $reserved, true ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Add reserved handles to WordPress's core disallowed usernames.
 *
 * Core enforces this in register_new_user(), wp_insert_user() and the
 * wp-admin user screens, so it covers every way an account gets created.
 *
 * @param string[] $logins Disallowed usernames.
 * @return string[]
 */
function wasmo_illegal_user_logins( $logins ) {
	return array_merge( (array) $logins, wasmo_get_reserved_handles() );
}
add_filter( 'illegal_user_logins', 'wasmo_illegal_user_logins' );

/**
 * Error message shown for a reserved handle.
 *
 * @return string
 */
function wasmo_reserved_handle_message() {
	return __( '<strong>Error:</strong> That username is reserved. Please choose another.', 'wasmo' );
}

/**
 * Block registration of near-matches such as "Play." that slugify to a reserved handle.
 *
 * Used by wp-login.php and Login With Ajax (both call register_new_user()).
 *
 * @param WP_Error $errors               Registration errors.
 * @param string   $sanitized_user_login Sanitized username.
 * @return WP_Error
 */
function wasmo_registration_errors_reserved( $errors, $sanitized_user_login ) {
	if ( wasmo_is_reserved_handle( $sanitized_user_login ) && ! $errors->get_error_message( 'invalid_username' ) ) {
		$errors->add( 'reserved_username', wasmo_reserved_handle_message() );
	}
	return $errors;
}
add_filter( 'registration_errors', 'wasmo_registration_errors_reserved', 10, 2 );

/**
 * Same check when an admin creates a user in wp-admin.
 *
 * @param WP_Error $errors Errors.
 * @param bool     $update Whether this is an update of an existing user.
 * @param stdClass $user   User data.
 */
function wasmo_user_profile_update_errors_reserved( $errors, $update, $user ) {
	if ( ! $update && isset( $user->user_login ) && wasmo_is_reserved_handle( $user->user_login ) ) {
		$errors->add( 'reserved_username', wasmo_reserved_handle_message() );
	}
}
add_action( 'user_profile_update_errors', 'wasmo_user_profile_update_errors_reserved', 10, 3 );

/**
 * Safety net for other account-creation paths (e.g. social login plugins):
 * never give a new user a reserved profile slug.
 *
 * Only applies to new users so existing profile URLs never change.
 *
 * @param array $data   User data about to be inserted.
 * @param bool  $update Whether this is an update.
 * @return array
 */
function wasmo_pre_insert_user_data_reserved( $data, $update ) {
	if ( ! $update && ! empty( $data['user_nicename'] ) && wasmo_is_reserved_handle( $data['user_nicename'] ) ) {
		$data['user_nicename'] = $data['user_nicename'] . '-user';
	}
	return $data;
}
add_filter( 'wp_pre_insert_user_data', 'wasmo_pre_insert_user_data_reserved', 10, 2 );
