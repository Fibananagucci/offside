<?php
/**
 * Plugin Name: Offside Core
 * Description: Investigation content model, multilingual integration and editorial approvals for Offside.
 * Version: 0.8.1
 * Requires PHP: 8.3
 * Text Domain: offside-core
 * License: GPL-2.0-or-later
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/workflow-model.php';
require_once __DIR__ . '/includes/query-loop.php';
require_once __DIR__ . '/includes/content.php';
require_once __DIR__ . '/includes/languages.php';
require_once __DIR__ . '/includes/public-topics.php';
require_once __DIR__ . '/includes/workflow-guards.php';
require_once __DIR__ . '/includes/editorial-lists.php';
require_once __DIR__ . '/includes/workflow-actions.php';
require_once __DIR__ . '/includes/account-ownership.php';
require_once __DIR__ . '/includes/media-paths.php';
require_once __DIR__ . '/includes/private-media.php';
require_once __DIR__ . '/includes/media-oembed.php';
require_once __DIR__ . '/includes/media-gallery.php';
require_once __DIR__ . '/includes/editorial-embeds.php';
require_once __DIR__ . '/includes/page-media.php';
require_once __DIR__ . '/includes/media-editing.php';
require_once __DIR__ . '/includes/presentation.php';
require_once __DIR__ . '/includes/service-urls.php';
require_once __DIR__ . '/includes/editorial-ui.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/seo-indexing.php';
require_once __DIR__ . '/includes/seo-admin.php';
require_once __DIR__ . '/includes/media-sanitization.php';
require_once __DIR__ . '/includes/mfa-access.php';
require_once __DIR__ . '/includes/mfa-recovery.php';

register_activation_hook( __FILE__, function () {
    offside_wf_register_content();
    offside_register_content();
    offside_service_register_rewrites();
    flush_rewrite_rules( false );
} );
