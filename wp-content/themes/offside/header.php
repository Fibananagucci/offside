<?php defined( 'ABSPATH' ) || exit; $home_settings = offside_home_settings(); ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="screen-reader-text skip-link" href="#content"><?php echo esc_html( offside_text( 'До вмісту', 'Skip to content' ) ); ?></a>
<?php if ( offside_demo_notice() ) : ?><div class="demo-notice"><?php echo esc_html( offside_text( 'Демонстраційний випуск · усі сюжети й дані вигадані', 'Demonstration edition · all stories and data are fictional' ) ); ?></div><?php endif; ?>
<header class="site-header">
    <div class="container masthead">
        <a class="site-brand" href="<?php echo esc_url( offside_home_url() ); ?>" aria-label="<?php echo esc_attr( offside_text( 'Offside — головна', 'Offside — home' ) ); ?>">Offside<span class="brand-stroke" aria-hidden="true"></span></a>
        <span class="brand-description"><?php echo esc_html( $home_settings['eyebrow'] ); ?></span>
        <button class="menu-toggle" aria-expanded="false" aria-controls="primary-navigation"><span><?php echo esc_html( offside_text( 'Меню', 'Menu' ) ); ?></span><span class="menu-toggle-lines" aria-hidden="true"></span></button>
        <div class="header-actions" id="primary-navigation">
            <nav class="primary-navigation" aria-label="<?php echo esc_attr( offside_text( 'Основна навігація', 'Main navigation' ) ); ?>"><?php if ( has_nav_menu( 'primary' ) ) { wp_nav_menu( array( 'theme_location' => 'primary', 'container' => false, 'menu_class' => 'menu', 'fallback_cb' => false ) ); } else { offside_primary_fallback(); } ?></nav>
            <?php offside_language_navigation(); ?>
        </div>
    </div>
</header>
<main id="content">
