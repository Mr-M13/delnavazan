<?php
/**
 * Site header.
 *
 * @package DelnavazanTheme
 */
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link screen-reader-text" href="#main-content"><?php esc_html_e( 'رفتن به محتوای اصلی', 'delnavazan-theme' ); ?></a>
<header class="site-header" role="banner">
	<div class="site-header__accent" aria-hidden="true"></div>
	<div class="dzn-container site-header__inner">
		<div class="site-branding">
			<div class="site-branding__identity">
				<?php if ( has_custom_logo() ) : ?>
					<?php
					$custom_logo = get_custom_logo();
					if ( false === strpos( $custom_logo, 'aria-label=' ) ) {
						$custom_logo = str_replace(
							'<a ',
							'<a aria-label="' . esc_attr__( 'خانهٔ دلنوازان', 'delnavazan-theme' ) . '" ',
							$custom_logo
						);
					}
					echo $custom_logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-generated logo HTML with one escaped attribute.
					?>
				<?php elseif ( file_exists( get_theme_file_path( 'assets/images/delnavazan-logo.png' ) ) ) : ?>
					<a class="custom-logo-link" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home" aria-label="<?php esc_attr_e( 'خانهٔ دلنوازان', 'delnavazan-theme' ); ?>">
						<img class="custom-logo" src="<?php echo esc_url( get_theme_file_uri( 'assets/images/delnavazan-logo.png' ) ); ?>" alt="<?php esc_attr_e( 'دلنوازان', 'delnavazan-theme' ); ?>">
					</a>
				<?php else : ?>
					<?php $dzn_brand = dzn_theme_brand_identity(); ?>
					<a class="site-branding__name" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home" aria-label="<?php echo esc_attr( sprintf( __( 'خانهٔ %s', 'delnavazan-theme' ), $dzn_brand['name'] ) ); ?>">
						<span class="site-branding__title"><?php echo esc_html( $dzn_brand['name'] ); ?></span>
						<span class="site-branding__tagline"><?php echo esc_html( $dzn_brand['tagline'] ); ?></span>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<div class="site-header__actions">
			<button class="site-header__install" type="button" data-dzn-install-app aria-label="<?php esc_attr_e( 'نصب برنامه', 'delnavazan-theme' ); ?>" hidden>
				<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="18" height="18">
					<path d="M12 3v11m0 0 4-4m-4 4-4-4M5 20h14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
				</svg>
				<span data-dzn-install-label><?php esc_html_e( 'نصب برنامه', 'delnavazan-theme' ); ?></span>
			</button>
			<?php $dzn_login_cta = dzn_theme_login_cta(); ?>
			<a class="site-header__login" href="<?php echo esc_url( $dzn_login_cta['url'] ); ?>"><?php echo esc_html( $dzn_login_cta['label'] ); ?></a>
			<button class="menu-toggle" type="button" aria-expanded="false" aria-controls="primary-navigation" hidden>
				<span class="menu-toggle__label"><?php esc_html_e( 'فهرست اصلی', 'delnavazan-theme' ); ?></span>
				<svg class="menu-toggle__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
					<path class="menu-toggle__line menu-toggle__line--top" d="M4 7h16"></path>
					<path class="menu-toggle__line menu-toggle__line--middle" d="M4 12h16"></path>
					<path class="menu-toggle__line menu-toggle__line--bottom" d="M4 17h16"></path>
				</svg>
			</button>
		</div>
		<nav id="primary-navigation" class="primary-navigation" aria-label="<?php esc_attr_e( 'فهرست اصلی', 'delnavazan-theme' ); ?>">
			<?php
			wp_nav_menu( array(
				'theme_location' => 'primary',
				'container'      => false,
				'menu_class'     => 'primary-navigation__list',
				'fallback_cb'    => 'dzn_theme_primary_menu_fallback',
			) );
			?>
		</nav>
	</div>
</header>
