<?php
/**
 * Callout promoting Shelf Life, the wasmormon.org game.
 *
 * @package wasmo
 */

// The game uses `from` to identify where a visitor came from.
$shelf_life_url = add_query_arg( 'from', 'directory', 'https://shelflife.wasmormon.org/' );
?>
<aside class="callout shelf-life-callout" aria-labelledby="shelf-life-callout-title">
	<a class="shelf-life-callout__image" href="<?php echo esc_url( $shelf_life_url ); ?>" tabindex="-1" aria-hidden="true">
		<img src="<?php echo esc_url( get_stylesheet_directory_uri() . '/img/shelf-life.webp' ); ?>" alt="" width="800" height="420" loading="lazy" decoding="async" />
	</a>
	<div class="shelf-life-callout__content">
		<h3 id="shelf-life-callout-title" class="shelf-life-callout__title">How much can your shelf hold?</h3>
		<p>Play <strong>Shelf Life</strong>, a game about faith crisis, funeral potatoes, and a very heavy shelf. It’s free, needs no account, and runs in your browser on desktop or phone.</p>
		<div class="is-layout-flex wp-block-buttons">
			<div class="wp-block-button">
				<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $shelf_life_url ); ?>" style="border-radius:100px">Play Shelf Life</a>
			</div>
		</div>
	</div>
</aside>
