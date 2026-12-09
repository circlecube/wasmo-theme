<?php
/**
 * Spam profile handling.
 *
 * WordPress has no trash for users, so this adds a reversible "spam trash":
 *
 * Admin action ("Trash as spam" on the profile's admin box):
 * - Flags the user with `wasmo_spam` meta (timestamp) and who did it.
 * - Saves and removes the user's roles, logs them out and blocks login.
 * - Moves their uploads (incl. profile photo) and posts to the WP trash.
 * - Marks their comments as spam.
 * - Hides the profile (404 for everyone but admins) and clears directory caches.
 * - Everything is undone by "Restore" (from the profile or Users > Spam Trash).
 * - After WASMO_SPAM_PURGE_DAYS, a daily cron permanently deletes the user
 *   (and their trashed content) with wp_delete_user().
 *
 * Member reports ("Report as spam" for logged-in members):
 * - Only established members can report (account age, completed profile).
 * - One report per member per profile, and a per-member daily cap.
 * - Admin is emailed on the first report only, and once more when the report
 *   count reaches a threshold. Nothing is ever removed automatically.
 * - "Dismiss" marks a profile as reviewed: later reports are still recorded
 *   but no longer email the admin, so real profiles can't be used to spam you.
 *
 * @package wasmo
 */

if ( ! defined( 'WASMO_SPAM_PURGE_DAYS' ) ) {
	define( 'WASMO_SPAM_PURGE_DAYS', 30 );
}

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Is the user in the spam trash?
 *
 * @param int $user_id User ID.
 * @return bool
 */
function wasmo_is_spam_user( $user_id ) {
	return (bool) get_user_meta( (int) $user_id, 'wasmo_spam', true );
}

/**
 * Can the current user moderate spam?
 *
 * @return bool
 */
function wasmo_can_moderate_spam() {
	return current_user_can( 'delete_users' );
}

/**
 * Can this user be trashed as spam? Never yourself or another admin/editor.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function wasmo_user_is_spam_protected( $user_id ) {
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return true;
	}
	if ( (int) $user_id === get_current_user_id() ) {
		return true;
	}
	if ( is_multisite() && is_super_admin( $user_id ) ) {
		return true;
	}
	return user_can( $user, 'edit_others_posts' ) || user_can( $user, 'manage_options' );
}

/**
 * Clear caches that list profiles.
 */
function wasmo_spam_clear_profile_caches() {
	if ( function_exists( 'wasmo_delete_transients_with_prefix' ) ) {
		wasmo_delete_transients_with_prefix( 'wasmo_directory-' );
	}
	delete_transient( 'wasmo_random_profile_pool' );
	delete_transient( 'wasmo_profile_count' );
	do_action( 'swcfpc_purge_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- external plugin hook
}

/**
 * All post IDs (any type/status except already-trashed) authored by a user,
 * plus their profile photo attachment.
 *
 * @param int $user_id User ID.
 * @return int[]
 */
function wasmo_spam_get_user_content_ids( $user_id ) {
	$ids = get_posts(
		array(
			'author'         => $user_id,
			'post_type'      => 'any',
			'post_status'    => array( 'publish', 'pending', 'draft', 'future', 'private', 'inherit' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);
	// 'any' excludes types with exclude_from_search (e.g. attachments in some setups), so query them explicitly.
	$attachments = get_posts(
		array(
			'author'         => $user_id,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);

	$ids = array_merge( $ids, $attachments );

	$photo_id = (int) get_user_meta( $user_id, 'photo', true );
	if ( $photo_id && 'attachment' === get_post_type( $photo_id ) ) {
		$ids[] = $photo_id;
	}

	// Leave the profile-comments shadow post alone; it's tied to the profile, not authored content.
	$ids = array_filter(
		array_map( 'intval', $ids ),
		function ( $id ) {
			return 'profile_comment' !== get_post_type( $id );
		}
	);

	return array_values( array_unique( $ids ) );
}

/*
|--------------------------------------------------------------------------
| Trash / restore / purge
|--------------------------------------------------------------------------
*/

/**
 * Move a user to the spam trash.
 *
 * @param int $user_id User ID.
 * @return true|WP_Error
 */
function wasmo_trash_spam_user( $user_id ) {
	$user_id = (int) $user_id;
	$user    = get_userdata( $user_id );
	if ( ! $user ) {
		return new WP_Error( 'wasmo_spam_no_user', 'User not found.' );
	}
	if ( wasmo_user_is_spam_protected( $user_id ) ) {
		return new WP_Error( 'wasmo_spam_protected', 'This account cannot be trashed as spam.' );
	}
	if ( wasmo_is_spam_user( $user_id ) ) {
		return true;
	}

	// Save and remove roles so the account has no capabilities.
	update_user_meta( $user_id, 'wasmo_spam_prev_roles', array_values( $user->roles ) );
	$user->set_role( '' );

	// Trash content (posts + uploads). Remember exactly what we trashed so restore is precise.
	$trashed = array();
	foreach ( wasmo_spam_get_user_content_ids( $user_id ) as $post_id ) {
		if ( wasmo_spam_trash_post( $post_id ) ) {
			$trashed[] = $post_id;
		}
	}
	update_user_meta( $user_id, 'wasmo_spam_trashed_posts', $trashed );

	// Mark their comments as spam.
	$comment_ids = get_comments(
		array(
			'user_id' => $user_id,
			'status'  => 'all',
			'fields'  => 'ids',
		)
	);
	$spammed     = array();
	foreach ( $comment_ids as $comment_id ) {
		if ( wp_spam_comment( $comment_id ) ) {
			$spammed[] = (int) $comment_id;
		}
	}
	update_user_meta( $user_id, 'wasmo_spam_comments', $spammed );

	update_user_meta( $user_id, 'wasmo_spam', time() );
	update_user_meta( $user_id, 'wasmo_spam_by', get_current_user_id() );

	// Multisite has a native spam flag; set it too.
	if ( is_multisite() ) {
		wp_update_user(
			array(
				'ID'   => $user_id,
				'spam' => 1,
			)
		);
	}

	// Log them out everywhere.
	WP_Session_Tokens::get_instance( $user_id )->destroy_all();

	wasmo_spam_clear_profile_caches();

	do_action( 'wasmo_user_trashed_as_spam', $user_id );

	return true;
}

/**
 * Trash a single post/attachment. wp_trash_post() handles attachments fine
 * (status -> trash, files kept on disk) regardless of MEDIA_TRASH.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function wasmo_spam_trash_post( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || 'trash' === $post->post_status ) {
		return false;
	}
	// Bypass EMPTY_TRASH_DAYS=0 permanent deletion: we always want reversible.
	add_post_meta( $post_id, '_wp_trash_meta_status', $post->post_status, true );
	add_post_meta( $post_id, '_wp_trash_meta_time', time(), true );
	// Our own purge handles final deletion; don't let wp_scheduled_delete beat it.
	add_post_meta( $post_id, '_wasmo_spam_trashed', 1, true );
	$result = wp_update_post(
		array(
			'ID'          => $post_id,
			'post_status' => 'trash',
		),
		true
	);
	return ! is_wp_error( $result ) && $result;
}

/**
 * Restore a user from the spam trash.
 *
 * @param int $user_id User ID.
 * @return true|WP_Error
 */
function wasmo_restore_spam_user( $user_id ) {
	$user_id = (int) $user_id;
	$user    = get_userdata( $user_id );
	if ( ! $user ) {
		return new WP_Error( 'wasmo_spam_no_user', 'User not found.' );
	}
	if ( ! wasmo_is_spam_user( $user_id ) ) {
		return true;
	}

	$roles = (array) get_user_meta( $user_id, 'wasmo_spam_prev_roles', true );
	$roles = array_filter( $roles );
	if ( empty( $roles ) ) {
		$roles = array( get_option( 'default_role', 'subscriber' ) );
	}
	$user->set_role( array_shift( $roles ) );
	foreach ( $roles as $role ) {
		$user->add_role( $role );
	}

	foreach ( (array) get_user_meta( $user_id, 'wasmo_spam_trashed_posts', true ) as $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || 'trash' !== get_post_status( $post_id ) ) {
			continue;
		}
		$status = get_post_meta( $post_id, '_wp_trash_meta_status', true );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status ? $status : ( 'attachment' === get_post_type( $post_id ) ? 'inherit' : 'draft' ),
			)
		);
		delete_post_meta( $post_id, '_wp_trash_meta_status' );
		delete_post_meta( $post_id, '_wp_trash_meta_time' );
		delete_post_meta( $post_id, '_wasmo_spam_trashed' );
	}

	foreach ( (array) get_user_meta( $user_id, 'wasmo_spam_comments', true ) as $comment_id ) {
		if ( $comment_id ) {
			wp_unspam_comment( (int) $comment_id );
		}
	}

	if ( is_multisite() ) {
		wp_update_user(
			array(
				'ID'   => $user_id,
				'spam' => 0,
			)
		);
	}

	foreach ( array( 'wasmo_spam', 'wasmo_spam_by', 'wasmo_spam_prev_roles', 'wasmo_spam_trashed_posts', 'wasmo_spam_comments' ) as $key ) {
		delete_user_meta( $user_id, $key );
	}
	// A restored profile was reviewed by an admin; don't email about further reports.
	update_user_meta( $user_id, 'wasmo_spam_reviewed', time() );

	wasmo_spam_clear_profile_caches();

	do_action( 'wasmo_user_restored_from_spam', $user_id );

	return true;
}

/**
 * Permanently delete a spam-trashed user and everything they authored.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function wasmo_purge_spam_user( $user_id ) {
	$user_id = (int) $user_id;
	if ( ! wasmo_is_spam_user( $user_id ) ) {
		return false;
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';

	// Remove the profile comments shadow post too.
	$shadow = get_posts(
		array(
			'post_type'      => 'profile_comment',
			'post_status'    => 'any',
			'meta_key'       => '_profile_user_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	);
	foreach ( $shadow as $shadow_id ) {
		wp_delete_post( $shadow_id, true );
	}

	// No reassign: wp_delete_user() deletes their posts and attachments (incl. files).
	$deleted = wp_delete_user( $user_id );
	wasmo_spam_clear_profile_caches();
	return (bool) $deleted;
}

/**
 * Don't let core's trash cleanup delete spam-trashed content before the user is purged.
 * Core deletes items whose _wp_trash_meta_time is old; we refresh it for our items
 * just before core runs (priority 9 vs. core's 10).
 */
function wasmo_spam_protect_trashed_content() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->postmeta} t
			INNER JOIN {$wpdb->postmeta} s ON s.post_id = t.post_id AND s.meta_key = '_wasmo_spam_trashed'
			SET t.meta_value = %d
			WHERE t.meta_key = '_wp_trash_meta_time'",
			time()
		)
	);
}
add_action( 'wp_scheduled_delete', 'wasmo_spam_protect_trashed_content', 9 );

/**
 * Daily: purge users that have been in the spam trash longer than WASMO_SPAM_PURGE_DAYS.
 */
function wasmo_spam_purge_expired() {
	$cutoff = time() - ( WASMO_SPAM_PURGE_DAYS * DAY_IN_SECONDS );
	$users  = get_users(
		array(
			'meta_key'     => 'wasmo_spam', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'   => $cutoff, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_compare' => '<',
			'meta_type'    => 'NUMERIC',
			'fields'       => 'ID',
			'number'       => 50,
		)
	);
	foreach ( $users as $user_id ) {
		wasmo_purge_spam_user( $user_id );
	}
}
add_action( 'wasmo_spam_purge_expired', 'wasmo_spam_purge_expired' );

/**
 * Schedule the daily purge.
 */
function wasmo_spam_schedule_purge() {
	if ( ! wp_next_scheduled( 'wasmo_spam_purge_expired' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wasmo_spam_purge_expired' );
	}
}
add_action( 'init', 'wasmo_spam_schedule_purge' );

/*
|--------------------------------------------------------------------------
| Enforcement: block login, hide profile, hide from directory
|--------------------------------------------------------------------------
*/

/**
 * Block login for spam-trashed users.
 *
 * @param WP_User|WP_Error $user User or error.
 * @return WP_User|WP_Error
 */
function wasmo_spam_block_login( $user ) {
	if ( $user instanceof WP_User && wasmo_is_spam_user( $user->ID ) ) {
		return new WP_Error( 'wasmo_spam', 'This account has been disabled.' );
	}
	return $user;
}
add_filter( 'wp_authenticate_user', 'wasmo_spam_block_login', 99 );

/**
 * Also reject existing auth cookies (e.g. social login paths that skip wp_authenticate_user).
 *
 * @param int|false $user_id Determined user ID.
 * @return int|false
 */
function wasmo_spam_block_session( $user_id ) {
	if ( $user_id && wasmo_is_spam_user( $user_id ) ) {
		return false;
	}
	return $user_id;
}
add_filter( 'determine_current_user', 'wasmo_spam_block_session', 99 );

/**
 * 404 spam profiles for everyone except moderators.
 */
function wasmo_spam_hide_profile() {
	if ( ! is_author() ) {
		return;
	}
	$author = get_queried_object();
	if ( ! $author instanceof WP_User || ! wasmo_is_spam_user( $author->ID ) ) {
		return;
	}
	if ( wasmo_can_moderate_spam() ) {
		return;
	}
	global $wp_query;
	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
}
add_action( 'template_redirect', 'wasmo_spam_hide_profile', 1 );

/**
 * Keep spam users out of every front-end user query (directory, random, widgets).
 *
 * @param WP_User_Query $query Query.
 */
function wasmo_spam_exclude_from_user_queries( $query ) {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return;
	}
	if ( ! empty( $query->query_vars['wasmo_include_spam'] ) ) {
		return;
	}
	// Don't interfere with queries looking up the spam flag itself.
	if ( isset( $query->query_vars['meta_key'] ) && 'wasmo_spam' === $query->query_vars['meta_key'] ) {
		return;
	}
	$meta_query = $query->get( 'meta_query' );
	if ( ! is_array( $meta_query ) ) {
		$meta_query = array();
	}
	$meta_query[] = array(
		'key'     => 'wasmo_spam',
		'compare' => 'NOT EXISTS',
	);
	$query->set( 'meta_query', $meta_query );
}
add_action( 'pre_get_users', 'wasmo_spam_exclude_from_user_queries' );

/*
|--------------------------------------------------------------------------
| Admin action handlers (front-end buttons post here)
|--------------------------------------------------------------------------
*/

/**
 * Build an admin-post action URL for a user.
 *
 * @param string $action  trash|restore|purge|dismiss.
 * @param int    $user_id User ID.
 * @param string $return_url Where to go afterwards.
 * @return string
 */
function wasmo_spam_action_url( $action, $user_id, $return_url = '' ) {
	$args = array(
		'action'  => 'wasmo_spam_' . $action,
		'user_id' => (int) $user_id,
	);
	if ( $return_url ) {
		$args['return'] = rawurlencode( $return_url );
	}
	return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'wasmo_spam_' . $action . '_' . (int) $user_id );
}

/**
 * Common checks for admin spam actions. Dies on failure.
 *
 * @param string $action Action name.
 * @return int User ID.
 */
function wasmo_spam_verify_admin_request( $action ) {
	$user_id = isset( $_REQUEST['user_id'] ) ? absint( $_REQUEST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
	check_admin_referer( 'wasmo_spam_' . $action . '_' . $user_id );
	if ( ! wasmo_can_moderate_spam() ) {
		wp_die( 'You do not have permission to do that.', 'Error', array( 'response' => 403 ) );
	}
	if ( ! $user_id || ! get_userdata( $user_id ) ) {
		wp_die( 'User not found.', 'Error', array( 'back_link' => true ) );
	}
	return $user_id;
}

/**
 * Where to send the admin after an action.
 *
 * @param string $fallback Default URL.
 * @param array  $args     Extra query args.
 */
function wasmo_spam_redirect( $fallback, $args = array() ) {
	$return_url = isset( $_REQUEST['return'] ) ? esc_url_raw( wp_unslash( $_REQUEST['return'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$url        = $return_url ? $return_url : $fallback;
	wp_safe_redirect( add_query_arg( $args, $url ) );
	exit;
}

/**
 * Handle "Trash as spam".
 */
function wasmo_spam_handle_trash() {
	$user_id = wasmo_spam_verify_admin_request( 'trash' );
	$result  = wasmo_trash_spam_user( $user_id );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), 'Error', array( 'back_link' => true ) );
	}
	// Stay on the (now hidden-to-public) profile so the admin can see the result / undo.
	wasmo_spam_redirect( get_author_posts_url( $user_id ), array( 'wasmo_spam_notice' => 'trashed' ) );
}
add_action( 'admin_post_wasmo_spam_trash', 'wasmo_spam_handle_trash' );

/**
 * Handle "Restore".
 */
function wasmo_spam_handle_restore() {
	$user_id = wasmo_spam_verify_admin_request( 'restore' );
	$result  = wasmo_restore_spam_user( $user_id );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), 'Error', array( 'back_link' => true ) );
	}
	wasmo_spam_redirect( get_author_posts_url( $user_id ), array( 'wasmo_spam_notice' => 'restored' ) );
}
add_action( 'admin_post_wasmo_spam_restore', 'wasmo_spam_handle_restore' );

/**
 * Handle "Delete permanently".
 */
function wasmo_spam_handle_purge() {
	$user_id = wasmo_spam_verify_admin_request( 'purge' );
	if ( ! wasmo_is_spam_user( $user_id ) ) {
		wp_die( 'Only accounts in the spam trash can be permanently deleted here.', 'Error', array( 'back_link' => true ) );
	}
	wasmo_purge_spam_user( $user_id );
	wp_safe_redirect( add_query_arg( 'wasmo_spam_notice', 'purged', admin_url( 'users.php?page=wasmo-spam' ) ) );
	exit;
}
add_action( 'admin_post_wasmo_spam_purge', 'wasmo_spam_handle_purge' );

/**
 * Handle "Dismiss reports" (profile is legit).
 */
function wasmo_spam_handle_dismiss() {
	$user_id = wasmo_spam_verify_admin_request( 'dismiss' );
	delete_user_meta( $user_id, 'wasmo_spam_flags' );
	update_user_meta( $user_id, 'wasmo_spam_reviewed', time() );
	wasmo_spam_redirect( get_author_posts_url( $user_id ), array( 'wasmo_spam_notice' => 'dismissed' ) );
}
add_action( 'admin_post_wasmo_spam_dismiss', 'wasmo_spam_handle_dismiss' );

/*
|--------------------------------------------------------------------------
| Member reports
|--------------------------------------------------------------------------
*/

/**
 * Rules for who may report, filterable.
 *
 * @return array
 */
function wasmo_spam_report_rules() {
	return apply_filters(
		'wasmo_spam_report_rules',
		array(
			'min_account_age_days'  => 7,    // Reporter's account must be at least this old.
			'require_saved_profile' => true, // Reporter must have saved their own profile at least once.
			'max_reports_per_day'   => 3,    // Per reporter.
			'email_threshold'       => 3,    // Email again when a profile reaches this many reports.
		)
	);
}

/**
 * Why the current user can't report this profile, or '' if they can.
 *
 * @param int $profile_user_id Profile being reported.
 * @return string
 */
function wasmo_spam_report_blocker( $profile_user_id ) {
	if ( ! is_user_logged_in() ) {
		return 'not_logged_in';
	}
	$reporter_id = get_current_user_id();
	if ( $reporter_id === (int) $profile_user_id ) {
		return 'self';
	}
	if ( wasmo_is_spam_user( $profile_user_id ) || wasmo_user_is_spam_protected( $profile_user_id ) ) {
		return 'not_reportable';
	}
	if ( wasmo_can_moderate_spam() ) {
		return 'is_admin'; // Admins use the admin box instead.
	}

	$rules    = wasmo_spam_report_rules();
	$reporter = wp_get_current_user();
	$age_days = ( time() - strtotime( $reporter->user_registered ) ) / DAY_IN_SECONDS;
	if ( $age_days < $rules['min_account_age_days'] ) {
		return 'too_new';
	}
	if ( $rules['require_saved_profile'] && intval( get_user_meta( $reporter_id, 'save_count', true ) ) < 1 ) {
		return 'no_profile';
	}
	$flags = (array) get_user_meta( $profile_user_id, 'wasmo_spam_flags', true );
	if ( isset( $flags[ $reporter_id ] ) ) {
		return 'already_reported';
	}
	return '';
}

/**
 * Handle a member's spam report.
 */
function wasmo_spam_handle_report() {
	$profile_user_id = isset( $_POST['profile_user_id'] ) ? absint( $_POST['profile_user_id'] ) : 0;
	check_admin_referer( 'wasmo_spam_report_' . $profile_user_id );

	$back = get_author_posts_url( $profile_user_id );

	$blocker = wasmo_spam_report_blocker( $profile_user_id );
	if ( 'already_reported' === $blocker ) {
		wp_safe_redirect( add_query_arg( 'wasmo_spam_notice', 'reported', $back ) );
		exit;
	}
	if ( $blocker ) {
		wp_die( 'You can\'t report this profile.', 'Error', array( 'back_link' => true ) );
	}

	$reporter_id = get_current_user_id();
	$rules       = wasmo_spam_report_rules();

	// Per-reporter daily cap.
	$rate_key = 'wasmo_spam_reports_' . $reporter_id;
	$count    = (int) get_transient( $rate_key );
	if ( $count >= $rules['max_reports_per_day'] ) {
		wp_die( 'You\'ve reached the daily limit for reports. Thanks for helping, we\'ll take it from here.', 'Slow down', array( 'back_link' => true ) );
	}
	set_transient( $rate_key, $count + 1, DAY_IN_SECONDS );

	$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
	$reason = mb_substr( $reason, 0, 300 );

	$flags                 = array_filter( (array) get_user_meta( $profile_user_id, 'wasmo_spam_flags', true ) );
	$flags[ $reporter_id ] = array(
		'time'   => time(),
		'reason' => $reason,
	);
	update_user_meta( $profile_user_id, 'wasmo_spam_flags', $flags );

	// Only email on the first report, and again at the threshold; never for reviewed profiles.
	$total    = count( $flags );
	$reviewed = get_user_meta( $profile_user_id, 'wasmo_spam_reviewed', true );
	if ( ! $reviewed && ( 1 === $total || (int) $rules['email_threshold'] === $total ) ) {
		wasmo_spam_send_report_email( $profile_user_id, $reporter_id, $reason, $total );
	}

	wp_safe_redirect( add_query_arg( 'wasmo_spam_notice', 'reported', $back ) );
	exit;
}
add_action( 'admin_post_wasmo_spam_report', 'wasmo_spam_handle_report' );

/**
 * Email the admin about a reported profile.
 *
 * @param int    $profile_user_id Reported profile.
 * @param int    $reporter_id     Reporter.
 * @param string $reason          Optional reason.
 * @param int    $total           Number of reports so far.
 */
function wasmo_spam_send_report_email( $profile_user_id, $reporter_id, $reason, $total ) {
	$profile  = get_userdata( $profile_user_id );
	$reporter = get_userdata( $reporter_id );
	if ( ! $profile || ! $reporter ) {
		return;
	}
	$to      = get_bloginfo( 'admin_email' );
	$subject = sprintf( '[%s] Profile reported as spam: %s (%d report%s)', get_bloginfo( 'name' ), $profile->user_login, $total, 1 === $total ? '' : 's' );
	$message = 'A member reported a profile as spam.' . "\n\n"
		. 'Profile: ' . $profile->display_name . ' (' . $profile->user_login . ')' . "\n"
		. get_author_posts_url( $profile_user_id ) . "\n"
		. 'Registered: ' . $profile->user_registered . "\n\n"
		. 'Reported by: ' . $reporter->display_name . ' (' . $reporter->user_login . ')' . "\n"
		. get_author_posts_url( $reporter_id ) . "\n"
		. ( $reason ? 'Reason: ' . $reason . "\n" : '' )
		. "\n" . 'Total reports: ' . $total . "\n\n"
		. 'Open the profile and use the admin box at the bottom to trash it as spam or dismiss the reports.' . "\n"
		. 'All reported profiles: ' . admin_url( 'users.php?page=wasmo-spam' ) . "\n";
	wp_mail( $to, $subject, $message, array( 'From: ' . get_bloginfo( 'admin_email' ) ) );
}

/*
|--------------------------------------------------------------------------
| Front-end UI
|--------------------------------------------------------------------------
*/

/**
 * Notices shown at the top of a profile after an action.
 *
 * @param int $user_id Profile user ID.
 */
function wasmo_spam_render_profile_notice( $user_id ) {
	$notice = isset( $_GET['wasmo_spam_notice'] ) ? sanitize_key( $_GET['wasmo_spam_notice'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$text   = '';
	switch ( $notice ) {
		case 'trashed':
			$text = 'Moved to the spam trash. The profile is hidden, login is blocked, and their uploads are trashed. It will be permanently deleted in ' . WASMO_SPAM_PURGE_DAYS . ' days unless restored.';
			break;
		case 'restored':
			$text = 'Profile restored.';
			break;
		case 'dismissed':
			$text = 'Reports dismissed. Future reports on this profile will be recorded but won\'t email you.';
			break;
		case 'reported':
			$text = 'Thanks, this profile has been reported to the site admin for review.';
			break;
	}

	if ( wasmo_can_moderate_spam() && wasmo_is_spam_user( $user_id ) && 'trashed' !== $notice ) {
		$text = 'This profile is in the spam trash and hidden from the public.';
	}

	if ( ! $text ) {
		return;
	}
	echo '<div class="wasmo-spam-notice" role="status">' . esc_html( $text );
	if ( wasmo_can_moderate_spam() && wasmo_is_spam_user( $user_id ) ) {
		echo ' <a href="' . esc_url( wasmo_spam_action_url( 'restore', $user_id ) ) . '">Undo / Restore</a>';
	}
	echo '</div>';
}

/**
 * Admin controls inside the profile's admin box.
 *
 * @param int $user_id Profile user ID.
 */
function wasmo_spam_render_admin_controls( $user_id ) {
	if ( ! wasmo_can_moderate_spam() ) {
		return;
	}
	$flags = array_filter( (array) get_user_meta( $user_id, 'wasmo_spam_flags', true ) );
	?>
	<div class="wasmo-spam-admin">
		<?php if ( $flags ) { ?>
			<p class="wasmo-spam-flags">
				<strong>Reported as spam <?php echo esc_html( count( $flags ) ); ?>×</strong>
				<?php
				$parts = array();
				foreach ( $flags as $reporter_id => $flag ) {
					$reporter = get_userdata( $reporter_id );
					$label    = $reporter ? $reporter->user_login : '#' . $reporter_id;
					if ( ! empty( $flag['reason'] ) ) {
						$label .= ': “' . $flag['reason'] . '”';
					}
					$parts[] = $label;
				}
				echo ' (' . esc_html( implode( '; ', $parts ) ) . ')';
				?>
			</p>
		<?php } ?>

		<?php if ( wasmo_is_spam_user( $user_id ) ) { ?>
			<?php $since = (int) get_user_meta( $user_id, 'wasmo_spam', true ); ?>
			<p>In spam trash since <?php echo esc_html( wasmo_human_time_diff( $since ) ); ?> ago. Auto-deletes after <?php echo esc_html( WASMO_SPAM_PURGE_DAYS ); ?> days.</p>
			<a class="wasmo-spam-button" href="<?php echo esc_url( wasmo_spam_action_url( 'restore', $user_id ) ); ?>">Restore profile</a>
			<a class="wasmo-spam-button is-danger" href="<?php echo esc_url( wasmo_spam_action_url( 'purge', $user_id ) ); ?>" onclick="return confirm('Permanently delete this user and all their uploads? This cannot be undone.');">Delete permanently</a>
		<?php } elseif ( wasmo_user_is_spam_protected( $user_id ) ) { ?>
			<p><em>Admin/editor accounts can't be trashed as spam.</em></p>
		<?php } else { ?>
			<a class="wasmo-spam-button is-danger" href="<?php echo esc_url( wasmo_spam_action_url( 'trash', $user_id ) ); ?>" onclick="return confirm('Trash this profile as spam? It will be hidden, login blocked, and uploads trashed. You can restore it for <?php echo esc_attr( WASMO_SPAM_PURGE_DAYS ); ?> days.');">🗑 Trash as spam</a>
			<?php if ( $flags ) { ?>
				<a class="wasmo-spam-button" href="<?php echo esc_url( wasmo_spam_action_url( 'dismiss', $user_id ) ); ?>">Not spam: dismiss reports</a>
			<?php } ?>
		<?php } ?>
	</div>
	<?php
}

/**
 * "Report as spam" link/form for eligible members.
 *
 * @param int $user_id Profile user ID.
 */
function wasmo_spam_render_report_form( $user_id ) {
	$blocker = wasmo_spam_report_blocker( $user_id );
	if ( 'already_reported' === $blocker ) {
		echo '<p class="wasmo-spam-report is-done">You reported this profile. Thanks!</p>';
		return;
	}
	if ( $blocker ) {
		return;
	}
	?>
	<details class="wasmo-spam-report">
		<summary>Report this profile as spam</summary>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wasmo_spam_report" />
			<input type="hidden" name="profile_user_id" value="<?php echo esc_attr( $user_id ); ?>" />
			<?php wp_nonce_field( 'wasmo_spam_report_' . $user_id ); ?>
			<label for="wasmo-spam-reason">Why? (optional)</label>
			<input type="text" id="wasmo-spam-reason" name="reason" maxlength="300" placeholder="e.g. bot account, advertising, fake story" />
			<button type="submit">Send report</button>
			<small>Reports go privately to the site admin. Nothing is removed automatically.</small>
		</form>
	</details>
	<?php
}

/*
|--------------------------------------------------------------------------
| Admin page: Users > Spam Trash
|--------------------------------------------------------------------------
*/

/**
 * Register the admin page.
 */
function wasmo_spam_register_admin_page() {
	add_users_page( 'Spam Trash', 'Spam Trash', 'delete_users', 'wasmo-spam', 'wasmo_spam_render_admin_page' );
}
add_action( 'admin_menu', 'wasmo_spam_register_admin_page' );

/**
 * Render the admin page.
 */
function wasmo_spam_render_admin_page() {
	$return_url = admin_url( 'users.php?page=wasmo-spam' );
	$trashed    = get_users(
		array(
			'meta_key'           => 'wasmo_spam', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'orderby'            => 'meta_value_num',
			'order'              => 'DESC',
			'wasmo_include_spam' => true,
		)
	);
	$flagged    = get_users(
		array(
			'meta_key' => 'wasmo_spam_flags', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		)
	);
	$notice     = isset( $_GET['wasmo_spam_notice'] ) ? sanitize_key( $_GET['wasmo_spam_notice'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	?>
	<div class="wrap">
		<h1>Spam Trash</h1>
		<?php if ( 'purged' === $notice ) { ?>
			<div class="notice notice-success"><p>User permanently deleted.</p></div>
		<?php } ?>
		<p>Profiles trashed as spam are hidden, can't log in, and have their uploads trashed. They are permanently deleted after <?php echo esc_html( WASMO_SPAM_PURGE_DAYS ); ?> days.</p>

		<h2>Reported by members (<?php echo esc_html( count( $flagged ) ); ?>)</h2>
		<?php wasmo_spam_admin_table( $flagged, 'flagged', $return_url ); ?>

		<h2>In spam trash (<?php echo esc_html( count( $trashed ) ); ?>)</h2>
		<?php wasmo_spam_admin_table( $trashed, 'trashed', $return_url ); ?>
	</div>
	<?php
}

/**
 * Render a table of users for the admin page.
 *
 * @param WP_User[] $users  Users.
 * @param string    $type   flagged|trashed.
 * @param string    $return_url Return URL.
 */
function wasmo_spam_admin_table( $users, $type, $return_url ) {
	if ( empty( $users ) ) {
		echo '<p><em>None.</em></p>';
		return;
	}
	?>
	<table class="widefat striped">
		<thead>
			<tr>
				<th>User</th>
				<th>Email</th>
				<th>Registered</th>
				<th><?php echo 'trashed' === $type ? 'Trashed' : 'Reports'; ?></th>
				<th>Actions</th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $users as $user ) { ?>
			<?php $flags = array_filter( (array) get_user_meta( $user->ID, 'wasmo_spam_flags', true ) ); ?>
			<tr>
				<td><a href="<?php echo esc_url( get_author_posts_url( $user->ID ) ); ?>"><?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?></a></td>
				<td><?php echo esc_html( $user->user_email ); ?></td>
				<td><?php echo esc_html( $user->user_registered ); ?></td>
				<td>
					<?php
					if ( 'trashed' === $type ) {
						echo esc_html( wasmo_human_time_diff( (int) get_user_meta( $user->ID, 'wasmo_spam', true ) ) . ' ago' );
					} else {
						echo esc_html( count( $flags ) );
						if ( get_user_meta( $user->ID, 'wasmo_spam_reviewed', true ) ) {
							echo ' <em>(previously reviewed)</em>';
						}
					}
					?>
				</td>
				<td>
					<?php if ( 'trashed' === $type ) { ?>
						<a class="button" href="<?php echo esc_url( wasmo_spam_action_url( 'restore', $user->ID, $return_url ) ); ?>">Restore</a>
						<a class="button button-link-delete" href="<?php echo esc_url( wasmo_spam_action_url( 'purge', $user->ID ) ); ?>" onclick="return confirm('Permanently delete this user and all their uploads?');">Delete permanently</a>
					<?php } else { ?>
						<a class="button button-link-delete" href="<?php echo esc_url( wasmo_spam_action_url( 'trash', $user->ID, $return_url ) ); ?>" onclick="return confirm('Trash this profile as spam?');">Trash as spam</a>
						<a class="button" href="<?php echo esc_url( wasmo_spam_action_url( 'dismiss', $user->ID, $return_url ) ); ?>">Dismiss</a>
					<?php } ?>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
	<?php
}

/**
 * Add "Trash as spam" to row actions on the core Users list too.
 *
 * @param array   $actions Row actions.
 * @param WP_User $user    User.
 * @return array
 */
function wasmo_spam_user_row_actions( $actions, $user ) {
	if ( ! wasmo_can_moderate_spam() || wasmo_user_is_spam_protected( $user->ID ) ) {
		return $actions;
	}
	$return_url = admin_url( 'users.php' );
	if ( wasmo_is_spam_user( $user->ID ) ) {
		$actions['wasmo_spam'] = '<a href="' . esc_url( wasmo_spam_action_url( 'restore', $user->ID, $return_url ) ) . '">Restore from spam</a>';
	} else {
		$actions['wasmo_spam'] = '<a class="submitdelete" href="' . esc_url( wasmo_spam_action_url( 'trash', $user->ID, $return_url ) ) . '" onclick="return confirm(\'Trash this profile as spam?\');">Trash as spam</a>';
	}
	return $actions;
}
add_filter( 'user_row_actions', 'wasmo_spam_user_row_actions', 10, 2 );
