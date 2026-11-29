<?php
/** Editorial homepage copy and public page references. Rendering belongs to the theme. */
defined( 'ABSPATH' ) || exit;

function offside_presentation_language( $lang = '' ) {
    $lang = $lang ?: ( function_exists( 'pll_current_language' ) ? pll_current_language( 'slug' ) : 'uk' );
    return in_array( $lang, array( 'uk', 'en' ), true ) ? $lang : 'uk';
}

function offside_presentation_defaults( $lang ) {
    $english = $lang === 'en';
    return array(
        'featured_id' => 0,
        'eyebrow' => $english ? 'Independent investigations' : 'Незалежні розслідування',
        'intro_title' => $english ? 'Sport. Power. Influence.' : 'Спорт. Влада. Вплив.',
        'intro_text' => $english ? 'We investigate the interests behind international sport. Documents, connections and facts that deserve attention.' : 'Досліджуємо інтереси за лаштунками міжнародного спорту. Документи, зв’язки та факти, які заслуговують на увагу.',
        'about_title' => $english ? 'Look beyond the game.' : 'Дивитися за межі гри.',
        'about_text' => $english ? 'Offside is an independent investigative journalism platform about sport, power and accountability. We follow documents, explain connections and give facts their context.' : 'Offside — незалежна платформа журналістських розслідувань про спорт, владу та відповідальність. Працюємо з документами, пояснюємо зв’язки й повертаємо фактам контекст.',
        'contact_email' => '',
        'about_page' => 0,
        'contact_page' => 0,
        'editorial_page' => 0,
        'corrections_page' => 0,
        'privacy_page' => 0,
    );
}

function offside_presentation_can_manage() {
    $user = wp_get_current_user();
    return current_user_can( 'edit_others_investigations' ) && (bool) array_intersect( array( 'administrator', 'offside_editor', 'offside_publisher' ), $user->roles );
}

function offside_presentation_valid_post( $id, $type, $lang ) {
    $post = get_post( absint( $id ) );
    if ( ! $post || $post->post_type !== $type || $post->post_status !== 'publish' || $post->post_password !== '' || ! is_post_publicly_viewable( $post ) ) { return false; }
    if ( ! function_exists( 'pll_get_post_language' ) || pll_get_post_language( $post->ID, 'slug' ) !== $lang ) { return false; }
    if ( $type === 'investigation' && offside_wf_enabled() && ! offside_wf_publication( $post->ID ) ) { return false; }
    return true;
}

function offside_presentation_settings( $lang = '' ) {
    $lang = offside_presentation_language( $lang );
    $saved = get_option( 'offside_presentation', array() );
    $defaults = offside_presentation_defaults( $lang );
    $settings = array_replace( $defaults, array_intersect_key( (array) ( $saved[ $lang ] ?? array() ), $defaults ) );
    foreach ( $settings as $key => &$value ) {
        if ( $key === 'featured_id' || str_ends_with( $key, '_page' ) ) {
            $type = $key === 'featured_id' ? 'investigation' : 'page';
            $value = offside_presentation_valid_post( $value, $type, $lang ) ? absint( $value ) : 0;
        } elseif ( $key === 'contact_email' ) { $value = sanitize_email( (string) $value ); }
        else { $value = sanitize_textarea_field( (string) $value ); }
    }
    unset( $value );
    return $settings;
}

function offside_presentation_page_url( $key, $lang = '' ) {
    if ( ! in_array( $key, array( 'about_page', 'contact_page', 'editorial_page', 'corrections_page', 'privacy_page' ), true ) ) { return ''; }
    $settings = offside_presentation_settings( $lang );
    return $settings[ $key ] ? get_permalink( $settings[ $key ] ) : '';
}

function offside_presentation_featured( $lang = '' ) {
    $settings = offside_presentation_settings( $lang );
    return $settings['featured_id'] ? get_post( $settings['featured_id'] ) : null;
}

function offside_presentation_sanitize( $input ) {
    $old = get_option( 'offside_presentation', array() );
    if ( ! offside_wf_trusted() && ! offside_presentation_can_manage() ) { return $old; }
    $clean = array();
    foreach ( array( 'uk', 'en' ) as $lang ) {
        $values = (array) ( is_array( $input ) ? ( $input[ $lang ] ?? array() ) : array() );
        $previous = array_replace( offside_presentation_defaults( $lang ), (array) ( $old[ $lang ] ?? array() ) );
        foreach ( offside_presentation_defaults( $lang ) as $key => $default ) {
            if ( ! array_key_exists( $key, $values ) ) { $clean[ $lang ][ $key ] = $previous[ $key ]; continue; }
            if ( $key === 'featured_id' || str_ends_with( $key, '_page' ) ) {
                $id = absint( $values[ $key ] ); $type = $key === 'featured_id' ? 'investigation' : 'page';
                if ( $id && ! offside_presentation_valid_post( $id, $type, $lang ) ) {
                    $clean[ $lang ][ $key ] = offside_presentation_valid_post( $previous[ $key ], $type, $lang ) ? absint( $previous[ $key ] ) : 0;
                    if ( function_exists( 'add_settings_error' ) ) { add_settings_error( 'offside_presentation', 'offside_invalid_' . $lang . '_' . $key, 'Не збережено закритий, захищений паролем або іншомовний матеріал (' . $lang . ', ' . $key . '). Виберіть опубліковану версію потрібної мови.' ); }
                } else { $clean[ $lang ][ $key ] = $id; }
            } elseif ( $key === 'contact_email' ) { $clean[ $lang ][ $key ] = sanitize_email( is_scalar( $values[ $key ] ) ? (string) $values[ $key ] : '' ); }
            else { $clean[ $lang ][ $key ] = sanitize_textarea_field( is_scalar( $values[ $key ] ) ? (string) $values[ $key ] : '' ); }
        }
    }
    return $clean;
}

add_action( 'admin_init', function () {
    register_setting( 'offside_presentation', 'offside_presentation', array( 'type' => 'array', 'show_in_rest' => false, 'default' => array() ) );
} );
add_filter( 'sanitize_option_offside_presentation', 'offside_presentation_sanitize' );
add_filter( 'option_page_capability_offside_presentation', function () { return offside_presentation_can_manage() ? 'edit_others_investigations' : 'do_not_allow'; } );
add_filter( 'pre_update_option_offside_presentation', function ( $value, $old ) { return offside_wf_trusted() || offside_presentation_can_manage() ? offside_presentation_sanitize( $value ) : $old; }, 10, 2 );
add_action( 'admin_menu', function () {
    if ( offside_presentation_can_manage() ) { add_submenu_page( 'edit.php?post_type=investigation', 'Головна й навігація / Homepage', 'Головна й навігація', 'edit_others_investigations', 'offside-presentation', 'offside_presentation_admin_page' ); }
} );

function offside_presentation_choices( $type, $lang ) {
    $choices = array();
    foreach ( get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'has_password' => false, 'numberposts' => -1, 'suppress_filters' => true, 'orderby' => 'date', 'order' => 'DESC' ) ) as $post ) {
        if ( offside_presentation_valid_post( $post->ID, $type, $lang ) ) { $choices[] = $post; }
    }
    return $choices;
}

function offside_presentation_admin_page() {
    if ( ! offside_presentation_can_manage() ) { wp_die( 'Редагування головної доступне лише Editor, Publisher та Administrator.', 'Offside', array( 'response' => 403 ) ); }
    $labels = array( 'featured_id' => 'Головне розслідування / Featured investigation', 'eyebrow' => 'Верхній підпис / Eyebrow', 'intro_title' => 'Заголовок вступу / Intro title', 'intro_text' => 'Текст вступу / Intro text', 'about_title' => 'Заголовок про проєкт / About title', 'about_text' => 'Опис проєкту / About text', 'contact_email' => 'Контактний email', 'about_page' => 'Про проєкт / About page', 'contact_page' => 'Контакти / Contact page', 'editorial_page' => 'Редакційна політика / Editorial policy', 'corrections_page' => 'Політика виправлень / Corrections policy', 'privacy_page' => 'Приватність / Privacy policy' );
    echo '<div class="wrap"><h1>Offside — головна й навігація</h1><p>Налаштування двох мов незалежні. Тут не редагується текст розслідувань і не обходиться погодження. Для головного матеріалу та посилань доступні лише опубліковані версії потрібної мови без пароля.</p>';
    settings_errors( 'offside_presentation' );
    echo '<form action="options.php" method="post">'; settings_fields( 'offside_presentation' );
    foreach ( array( 'uk' => 'Українська', 'en' => 'English' ) as $lang => $title ) {
        $settings = offside_presentation_settings( $lang ); $posts = offside_presentation_choices( 'investigation', $lang ); $pages = offside_presentation_choices( 'page', $lang );
        echo '<h2>' . esc_html( $title ) . '</h2><table class="form-table" role="presentation"><tbody>';
        foreach ( $labels as $key => $label ) {
            $id = 'offside-presentation-' . $lang . '-' . $key; $name = 'offside_presentation[' . $lang . '][' . $key . ']';
            echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
            if ( $key === 'featured_id' || str_ends_with( $key, '_page' ) ) {
                echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="0">— Не вибрано / Not selected —</option>';
                foreach ( $key === 'featured_id' ? $posts : $pages as $post ) { echo '<option value="' . esc_attr( $post->ID ) . '" ' . selected( $settings[ $key ], $post->ID, false ) . '>' . esc_html( $post->post_title . ' (#' . $post->ID . ')' ) . '</option>'; }
                echo '</select>';
            } elseif ( in_array( $key, array( 'intro_text', 'about_text' ), true ) ) {
                echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( $settings[ $key ] ) . '</textarea>';
            } else {
                echo '<input class="regular-text" type="' . ( $key === 'contact_email' ? 'email' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $settings[ $key ] ) . '">';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    submit_button( 'Зберегти обидві мовні версії' );
    echo '</form><p>Меню, зареєстровані темою, додатково редагуються в Appearance → Menus технічним Administrator. Journalist не отримує доступу до глобальних стилів, шаблонів або цих налаштувань.</p></div>';
}
