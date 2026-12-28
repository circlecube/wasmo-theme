<?php
/**
 * Slim footer strip promoting Shelf Life, the wasmormon.org game.
 *
 * @package wasmo
 */

// The game uses `from` to identify where a visitor came from.
$shelf_life_url = add_query_arg( 'from', 'footer', 'https://shelflife.wasmormon.org/' );
?>
<aside class="shelf-life-strip" aria-label="Shelf Life game">
	<a class="shelf-life-strip__link" href="<?php echo esc_url( $shelf_life_url ); ?>">
		<img class="shelf-life-strip__image" src="<?php echo esc_url( get_stylesheet_directory_uri() . '/img/shelf-life-icon.webp' ); ?>" alt="" width="208" height="124" loading="lazy" decoding="async" />
		<span><strong>Play Shelf Life</strong>, our free game about a very heavy shelf</span>
	</a>
</aside>
