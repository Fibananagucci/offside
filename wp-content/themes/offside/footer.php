<?php defined( 'ABSPATH' ) || exit; $settings = offside_home_settings(); ?>
</main>
<footer class="site-footer">
    <div class="container"><div class="footer-main">
        <div><a class="site-brand footer-brand" href="<?php echo esc_url( offside_home_url() ); ?>">Offside<span class="brand-stroke" aria-hidden="true"></span></a><p class="footer-description"><?php echo esc_html( $settings['about_text'] ); ?></p></div>
        <div class="footer-column"><h2><?php echo esc_html( offside_text( 'Редакція', 'The newsroom' ) ); ?></h2><?php if ( has_nav_menu( 'footer' ) ) { wp_nav_menu( array( 'theme_location' => 'footer', 'container' => false, 'depth' => 1 ) ); } else { offside_primary_fallback(); } ?><?php if ( $settings['contact_email'] ) : ?><a class="footer-email" href="mailto:<?php echo esc_attr( $settings['contact_email'] ); ?>"><?php echo esc_html( $settings['contact_email'] ); ?></a><?php endif; ?></div>
        <div class="footer-column"><h2><?php echo esc_html( offside_text( 'Наші принципи', 'Our principles' ) ); ?></h2><ul class="menu"><?php foreach ( array( 'editorial_page' => offside_text( 'Редакційна політика', 'Editorial policy' ), 'corrections_page' => offside_text( 'Політика виправлень', 'Corrections policy' ), 'privacy_page' => offside_text( 'Приватність', 'Privacy' ) ) as $key => $label ) { $url = offside_page_link( $key ); if ( $url ) { echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>'; } } ?></ul></div>
    </div><div class="footer-bottom"><span>© <?php echo esc_html( wp_date( 'Y' ) ); ?> Offside</span><span><?php echo esc_html( offside_demo_notice() ? offside_text( 'Дизайн для погодження. Не фінальна публікація.', 'Design for review. Not a final publication.' ) : offside_text( 'Незалежна журналістика. Відкриті факти.', 'Independent journalism. Facts in the open.' ) ); ?></span><a href="#content"><?php echo esc_html( offside_text( 'Нагору ↑', 'Back to top ↑' ) ); ?></a></div></div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
