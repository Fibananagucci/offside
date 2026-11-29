<?php
/** Minimal local copy corrections to existing demo pages; preserve IDs, slugs and user additions. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); require __DIR__ . '/load-local-wordpress.php';
$local = dirname( __DIR__ ) . '/.local'; $saved = get_option( 'offside_presentation', array() );
$backup = array( 'created_at' => gmdate( DATE_ATOM ), 'presentation' => $saved, 'pages' => array() );
foreach ( array( 'uk', 'en' ) as $lang ) { foreach ( array( 'about_page', 'contact_page', 'editorial_page', 'corrections_page', 'privacy_page' ) as $key ) {
    $id = (int) ( $saved[ $lang ][ $key ] ?? 0 ); $p = get_post( $id );
    if ( $p ) { $backup['pages'][ $id ] = (array) $p; }
} }
wp_mkdir_p( $local . '/backups' );
$path = $local . '/backups/information-pages-before-' . gmdate( 'YmdHis' ) . '.json';
if ( file_put_contents( $path, wp_json_encode( $backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ) === false ) { throw new RuntimeException( 'Could not save page backup; no changes made.' ); }
$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) ); wp_set_current_user( $admins[0] );
$changed = array();
foreach ( array( 'uk', 'en' ) as $lang ) {
    $old_notice = $lang === 'uk' ? 'ДЕМОНСТРАЦІЙНА СТОРІНКА. Текст підготовлено лише для перегляду дизайну.' : 'DEMONSTRATION PAGE. This copy is provided only for design review.';
    $notice = $lang === 'uk' ? 'Тимчасовий матеріал для погодження. Остаточний текст ще не затверджений замовником.' : 'Temporary copy for review. The final text has not yet been approved by the client.';
    foreach ( array( 'about_page', 'contact_page', 'editorial_page', 'corrections_page', 'privacy_page' ) as $key ) {
        $id = (int) ( $saved[ $lang ][ $key ] ?? 0 ); $p = get_post( $id );
        if ( ! $p || $p->post_type !== 'page' || get_post_meta( $id, '_offside_design_demo', true ) !== '1' ) { continue; }
        $content = str_replace( '<!-- wp:paragraph --><p>' . $old_notice . '</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"className":"offside-placeholder-notice"} --><p class="offside-placeholder-notice">' . $notice . '</p><!-- /wp:paragraph -->', $p->post_content );
        if ( $key === 'contact_page' ) {
            $old = $lang === 'uk' ? 'Демонстраційна адреса: demo@offside.invalid. Вона не приймає повідомлень. Не надсилайте через цей локальний сайт документи, необроблені докази або дані джерел.' : 'Demonstration address: demo@offside.invalid. It does not receive messages. Do not submit documents, raw evidence or source identities through this local site.';
            $new = $lang === 'uk' ? 'Контактні дані ще не надані замовником. Ця тимчасова сторінка не є каналом зв’язку; робочі адреси буде додано після погодження. Локальне середовище призначене лише для синтетичних тестових матеріалів.' : 'Contact details have not yet been provided by the client. This temporary page is not a contact channel; working addresses will be added after approval. The local environment is for synthetic test material only.';
            $content = str_replace( $old, $new, $content );
        }
        if ( $key === 'corrections_page' ) {
            $old = $lang === 'uk' ? 'Демонстраційна сторінка. Суттєві уточнення майбутніх матеріалів мають пояснювати, що змінено й коли. Правила та контакт для звернень буде погоджено окремо.' : 'Demonstration page. Meaningful changes to future stories should explain what was altered and when. The policy and contact for enquiries will be approved separately.';
            $new = $lang === 'uk' ? 'Затверджену політику виправлень ще не надано. Замовник має погодити порядок подання звернень, відповідальних за розгляд і спосіб позначення змін.' : 'An approved corrections policy has not yet been provided. The client needs to approve how requests are submitted, who reviews them and how changes are labelled.';
            $content = str_replace( $old, $new, $content );
        }
        $title = $p->post_title;
        if ( $key === 'privacy_page' && in_array( $title, array( 'Приватність', 'Privacy' ), true ) ) { $title = $lang === 'uk' ? 'Політика приватності' : 'Privacy policy'; }
        if ( $content !== $p->post_content || $title !== $p->post_title ) {
            $r = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content, 'post_title' => $title ) ), true );
            if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_message() ); } $changed[] = $id;
        }
    }
    if ( ( $saved[ $lang ]['contact_email'] ?? '' ) === 'demo@offside.invalid' ) { $saved[ $lang ]['contact_email'] = ''; }
}
offside_wf_internal( function () use ( $saved ) { update_option( 'offside_presentation', $saved, false ); } );
echo 'Updated existing demo page IDs: ' . implode( ', ', $changed ) . ". IDs/slugs/translations preserved; previous copy backed up under .local/backups/.\n";
