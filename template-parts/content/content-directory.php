<?php
// Get vars from query
$context           = get_query_var( 'context' );
$max_profiles      = get_query_var( 'max_profiles' );
$directory_tax     = get_query_var( 'tax' );
$termid            = get_query_var( 'termid' );
$directory_paged   = get_query_var( 'paged' );
$lazy              = get_query_var( 'lazy' );
$showall           = get_query_var( 'showall' );
$video_only        = get_query_var( 'video_only', false );
$exclude_user_ids  = get_query_var( 'exclude_user_ids', array() );
$featured_user_ids = get_query_var( 'featured_user_ids', array() );

// Initialize the remaining vars
$offset = 0;
$max    = 48;

if ( empty( $lazy ) ) {
	$lazy = false;
}
if ( empty( $context ) ) {
	$context      = 'full';
	$max_profiles = $max;
	$lazy         = true;
	$offset       = $directory_paged ? ( $directory_paged - 1 ) * $max_profiles : 0;
}
if ( 'widget' === $context && empty( $max_profiles ) ) {
	$max_profiles = 9;
}
if ( empty( $max_profiles ) ) {
	$max_profiles = $max;
}

$directory_filter_state = null;
$show_directory_filters = ( 'full' === $context );
$directory_total        = 0;
$filtered_total         = 0;

if ( $show_directory_filters ) {
	$directory_filter_state = wasmo_get_directory_filter_state();
}

if ( $context === 'tax' ) {
	$context = 'tax-' . $directory_tax . '_term-' . $termid;
	$showall = true;
}
// define transient name - taxid + user state.
if ( is_user_logged_in() ) {
	$state = 'private';
} else {
	$state = 'public';
}

// only add to directory if user includes themself and has filled out the first two fields
if ( ! function_exists( 'wasmo_filter_directory' ) ) {
	function wasmo_filter_directory( $user_id ) {
		$user_id = wasmo_normalize_user_id( $user_id );
		// global $context, $state;
		$context = get_query_var( 'context' );
		if ( empty( $context ) ) {
			$context = 'full';
		}

		if ( is_user_logged_in() ) {
			$state = 'private';
		} else {
			$state = 'public';
		}
		$userid = (int) $user_id;

		// require both hi and tagline content, bail early if not present
		if ( ! get_field( 'hi', 'user_' . $userid ) || ! get_field( 'tagline', 'user_' . $userid ) ) {
			return false;
		}

		// require image based on setting (defaults to true for non-full contexts)
		$userimg       = get_field( 'photo', 'user_' . $userid );
		$has_image     = $userimg ? true : false;
		$require_image = get_query_var( 'require_image', 'full' !== $context );
		if ( $require_image && ! $has_image ) {
			return false;
		}

		$in_directory = get_field( 'in_directory', 'user_' . $userid );
		// true = public
		// private = only to a logged in user
		// website = show on web but not on social
		// false = don't show anywhere

		// is privacy setting set to false
		if ( 'false' === $in_directory ) {
			return false;
		}

		// is privacy setting set to private and user is logged in?
		if ( 'private' === $in_directory && 'private' !== $state ) {
			return false;
		}

		// not bailed yet?
		return true;
	}}
if ( ! function_exists( 'wasmo_filter_directory_for_tax' ) ) {
	function wasmo_filter_directory_for_tax( $user_id ) {
		// global $directory_tax, $termid;
		$directory_tax = get_query_var( 'tax' );
		$termid        = get_query_var( 'termid' );
		$userid        = wasmo_normalize_user_id( $user_id );

		// skip if $context doesn't start with `taxonomy`
		// if ( strpos( $context, 'taxonomy' ) !== 0 ) {
		//  return true;
		// }
		// echo $directory_tax;

		// determine if user has term selected
		$userterms = null;
		if ( $directory_tax === 'spectrum' ) {
			$userterms = get_field( 'mormon_spectrum', 'user_' . $userid );
		} elseif ( $directory_tax === 'shelf' ) {
			$userterms = get_field( 'my_shelf', 'user_' . $userid );
		} else {
			return false;
		}

		// bail early if no terms
		if ( empty( $userterms ) ) {
			return false;
		}

		// check each userterm for termid match
		foreach ( $userterms as $userterm ) {
			if ( $userterm->term_id === $termid ) {
				return true;
			}
		}

		// false if no match found
		return false;
	}}
if ( ! function_exists( 'wasmo_filter_directory_has_video' ) ) {
	function wasmo_filter_directory_has_video( $user_id ) {
		return (bool) get_field( 'video', 'user_' . wasmo_normalize_user_id( $user_id ) );
	}}


$exclude_user_ids  = array_values( array_filter( array_map( 'intval', (array) $exclude_user_ids ) ) );
$featured_user_ids = array_slice( array_values( array_filter( array_map( 'intval', (array) $featured_user_ids ) ) ), 0, 3 );

$transient_name = implode(
	'-',
	array(
		'wasmo_directory',
		$state,
		$context,
		$lazy,
		$showall,
		$max_profiles,
		'page_' . $directory_paged,
		$video_only ? 'video' : '',
		$directory_tax && $termid ? $directory_tax . '-' . $termid : '',
		! empty( $exclude_user_ids ) ? 'ex-' . implode( '_', $exclude_user_ids ) : '',
		! empty( $featured_user_ids ) ? 'feat-' . implode( '_', $featured_user_ids ) : '',
		$show_directory_filters && $directory_filter_state ? wasmo_directory_filter_transient_suffix( $directory_filter_state ) : '',
	)
);
$transient_exp  = WEEK_IN_SECONDS;

// Only skip cache for admin users in debug mode
if ( current_user_can( 'manage_options' ) && WP_DEBUG ) {
	$transient_name = time();
}
// use transient to cache data
$cached_directory = get_transient( $transient_name );
$the_directory    = '';
$directory_html   = '';

if ( false !== $cached_directory ) {
	if ( is_array( $cached_directory ) ) {
		$directory_html  = $cached_directory['html'];
		$directory_total = (int) $cached_directory['directory_total'];
		$filtered_total  = (int) $cached_directory['filtered_total'];
	} else {
		$directory_html = $cached_directory;
	}
}

if ( '' === $directory_html ) {
	$the_directory = '';

	/* Start the Loop */
	$args = array(
		'fields' => 'ID',
	);

	if ( $show_directory_filters && $directory_filter_state && 'name' === $directory_filter_state['sort'] ) {
		$args['orderby'] = 'display_name';
		$args['order']   = 'ASC';
	} else {
		$args['orderby']  = 'meta_value';
		$args['meta_key'] = 'last_save';
		$args['order']    = 'DESC';
	}

	// Fetch only IDs; individual user data is loaded on demand via get_userdata().
	$user_ids = get_users( $args );
	// filter out users we don't want
	$filtered_users = array_filter( $user_ids, 'wasmo_filter_directory' );
	// maybe additional filter for taxonomy
	if ( ! empty( $directory_tax ) ) {
		$tax_filtered_users = array_filter( $filtered_users, 'wasmo_filter_directory_for_tax' );
		$filtered_users     = $tax_filtered_users;
	}
	// filter to only profiles with video if requested by block
	if ( $video_only ) {
		$filtered_users = array_filter( $filtered_users, 'wasmo_filter_directory_has_video' );
	}
	// exclude selected profiles
	if ( ! empty( $exclude_user_ids ) ) {
		$filtered_users = array_filter(
			$filtered_users,
			function ( $user_id ) use ( $exclude_user_ids ) {
				return ! in_array( (int) $user_id, $exclude_user_ids, true );
			}
		);
	}

	// pin featured profiles to the top while preserving default order for the rest
	if ( ! empty( $featured_user_ids ) ) {
		$featured_users  = array();
		$remaining_users = array();
		$users_by_id     = array();

		foreach ( $filtered_users as $user_id ) {
			$users_by_id[ (int) $user_id ] = (int) $user_id;
		}

		foreach ( $featured_user_ids as $featured_user_id ) {
			if ( isset( $users_by_id[ $featured_user_id ] ) ) {
				$featured_users[] = $users_by_id[ $featured_user_id ];
				unset( $users_by_id[ $featured_user_id ] );
			}
		}

		foreach ( $filtered_users as $user_id ) {
			if ( isset( $users_by_id[ (int) $user_id ] ) ) {
				$remaining_users[] = (int) $user_id;
			}
		}

		$filtered_users = array_merge( $featured_users, $remaining_users );
	}

	$directory_total = count( $filtered_users );

	if ( $show_directory_filters && $directory_filter_state ) {
		// wasmo_apply_directory_url_filters expects WP_User objects; hydrate the filtered subset.
		$hydrated_for_filter = array_filter( array_map( 'get_userdata', $filtered_users ) );
		$hydrated_for_filter = wasmo_apply_directory_url_filters( $hydrated_for_filter, $directory_filter_state );
		$filtered_users      = array_map(
			function ( $u ) {
				return $u->ID;
			},
			$hydrated_for_filter
		);
	}

	$filtered_total = count( $filtered_users );
	$total_users    = $filtered_total;
	$counter        = 0;
	$the_directory .= '<section class="entry-content the-directory directory-' . $context . ' directory-' . $state . ' directory-' . $max_profiles . '">';
	$the_directory .= '<div class="directory directory-' . $context . ' ' . ( $lazy === true ? 'is-lazy' : 'not-lazy' ) . '" data-offset="' . $offset . '" data-total="' . $total_users . '" data-lazy="' . $lazy . '" data-lazy="' . $lazy . '">';


	foreach ( $filtered_users as $user_id ) {
		$user_id = wasmo_normalize_user_id( $user_id );
		$user    = get_userdata( $user_id );
		if ( ! $user ) {
			continue;
		}

		$userid      = $user->ID;
		$userimg     = get_field( 'photo', 'user_' . $userid );
		$has_image   = $userimg ? true : false;
		$has_video   = (bool) get_field( 'video', 'user_' . $userid );
		$video_class = $has_video ? 'has-video' : '';
		$tagline     = get_field( 'tagline', 'user_' . $userid );
		++$counter;
		if ( $offset >= $counter ) { // if offsetting, skip ahead
			continue;
		}
		$username   = esc_html( $user->display_name );
		$registered = $user->user_registered;
		// echo $registered;
		$user_class = '';
		$diff       = (int) abs( time() - strtotime( $registered ) );
		if ( $diff < WEEK_IN_SECONDS ) {
			$user_class .= ' user-week';
		} elseif ( $diff < MONTH_IN_SECONDS ) {
			$user_class .= ' user-month';
		}

		$fresh_class = '';
		$last_save   = intval( get_user_meta( $userid, 'last_save', true ) );
		$diff        = (int) abs( time() - $last_save );
		if ( $diff < WEEK_IN_SECONDS ) {
			$fresh_class .= ' updated-week';
		} elseif ( $diff < MONTH_IN_SECONDS ) {
			$fresh_class .= ' updated-month';
		}

		$lazy_class = '';
		if ( $lazy && ! $showall ) {
			if ( $counter > $max_profiles ) {
				$lazy_class = 'lazy-load-profile';
			}
		}
		$image_class = 'no-image';
		if ( wasmo_user_has_image( $userid ) ) {
			$image_class = 'has-image';
		}

		$the_directory     .= '<a title="' . $username . '" class="';
		$the_directory     .= ' person person-' . $counter;
		$the_directory     .= ' person-id-' . $userid . ' ' . $user_class . ' ' . $fresh_class . ' ' . $lazy_class . ' ' . $image_class . ' ' . $video_class;
		$the_directory     .= '" href="' . get_author_posts_url( $userid ) . '" id="profile-' . $userid . '">';
			$the_directory .= '<span class="directory-img">';
			$the_directory .= wasmo_get_user_image( $userid );
			$the_directory .= '</span>';
			$the_directory .= '<span class="directory-name">' . $username . '</span>';
		if ( $tagline ) {
			$the_directory .= '<span class="directory-tagline">' . esc_html( wp_strip_all_tags( $tagline ) ) . '</span>';
		}
		if ( $has_video ) {
			$the_directory .= '<span class="video-indicator" aria-label="Includes video">';
			$the_directory .= wasmo_get_icon_svg( 'video', 16 );
			$the_directory .= '</span>';
		}
		$the_directory .= '</a>';


		// check counter against limit
		if ( ! $lazy && $max_profiles > 0 && $counter >= $max_profiles + $offset ) {
			break;
		}
	}
	if ( $total_users === 0 ) {
		if ( $show_directory_filters && $directory_filter_state && wasmo_directory_filter_is_active( $directory_filter_state ) ) {
			$the_directory .= '<p>' . esc_html__( 'No profiles match these filters.', 'wasmo-theme' ) . ' <a href="' . esc_url( wasmo_get_directory_base_url() ) . '">' . esc_html__( 'Clear filters', 'wasmo-theme' ) . '</a></p>';
		} else {
			$the_directory .= '<p>' . esc_html__( 'No profiles found here', 'wasmo-theme' ) . '</p>';
		}
	}
	$the_directory .= '</div>';
	if ( ! $lazy && 'full' === $context && $total_users > $max_profiles ) {
		$filter_query_args = $show_directory_filters && $directory_filter_state
			? wasmo_get_directory_filter_query_args( $directory_filter_state )
			: array();
		$the_directory    .= wasmo_pagination( $directory_paged, ceil( $total_users / $max_profiles ), true, $filter_query_args );
	}
	if ( $lazy && ! $showall ) {
		$the_directory .= '<div class="directory-load-more" data-offset="' . $max_profiles . '" data-total="' . $total_users . '">';
		$the_directory .= '<button class="load-more-button">Load More</button>';
		$the_directory .= '<svg class="spinner" viewBox="0 0 50 50"><circle class="path" cx="25" cy="25" r="20" fill="none" stroke-width="5"></circle></svg>';
		$the_directory .= '</div>';
	}
	$the_directory .= '</section>';

	$directory_html = $the_directory;

	if ( ! current_user_can( 'manage_options' ) ) { // only save transient if non admin user
		set_transient(
			$transient_name,
			array(
				'html'            => $directory_html,
				'directory_total' => $directory_total,
				'filtered_total'  => $filtered_total,
			),
			$transient_exp
		);
	}
}

if ( $show_directory_filters && $directory_filter_state ) {
	set_query_var( 'directory_filter_state', $directory_filter_state );
	set_query_var( 'directory_total', $directory_total );
	set_query_var( 'filtered_total', $filtered_total );
	get_template_part( 'template-parts/content/content', 'directory-filters' );
}

echo $directory_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

// Check if buttons should be shown (can be suppressed by blocks)
$show_buttons = get_query_var( 'show_buttons', true );

// directory buttons etc depending on context
if ( $show_buttons && $context === 'full' ) { // main directory
	?>
		<section class="entry-content alignwide">
			<p><a href="/login/">Create an account</a> to share your own story.</p>
			<div class="is-layout-flex wp-block-buttons">
				<div class="wp-block-button has-custom-font-size" style="font-size:20px">
					<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( home_url( '/login/' ) ); ?>" style="border-radius:100px">Share Your Story</a>
				</div>
				<div class="wp-block-button has-custom-font-size is-style-outline" style="font-size:20px">
					<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( wasmo_get_random_profile_url() ); ?>" style="border-radius:100px">Random Story</a>
				</div>
			</div>
			<?php get_template_part( 'template-parts/content/content', 'shelf-life-callout' ); ?>
		</section>
	<?php
	get_template_part( 'template-parts/content/content', 'taxonomies' );
}
if ( $show_buttons && strpos( $context, 'tax-' ) === 0 ) { // taxonomy directory page
	?>
	<section class="entry-content alignwide">
		<p><a href="/login/">Create an account</a> to share your own story.</p>
		<div class="is-layout-flex wp-block-buttons">
			<div class="wp-block-button has-custom-font-size" style="font-size:20px">
				<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( home_url( '/login/' ) ); ?>" style="border-radius:100px">Share Your Story</a>
			</div>
			<div class="wp-block-button has-custom-font-size is-style-outline" style="font-size:20px">
				<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( wasmo_get_random_profile_url() ); ?>" style="border-radius:100px">Random Story</a>
			</div>
		</div>
		<?php get_template_part( 'template-parts/content/content', 'shelf-life-callout' ); ?>
	</section>
	<?php
}
if ( $show_buttons && ( is_front_page() || $context === 'widget' ) ) { // for widgets (front-page and sidebar)
	?>
	<div class="is-layout-flex wp-block-buttons is-content-justification-center">
		<?php if ( is_front_page() ) { ?>
		<div class="wp-block-button has-custom-font-size is-style-outline" style="font-size:20px">
			<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( home_url( '/profiles/' ) ); ?>" style="border-radius:100px">Browse Stories</a>
		</div>
		<?php } ?>
		<div class="wp-block-button has-custom-font-size is-style-outline" style="font-size:20px">
			<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( wasmo_get_random_profile_url() ); ?>" style="border-radius:100px">Random Story</a>
		</div>
	</div>
<?php } ?>