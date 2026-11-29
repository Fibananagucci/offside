/* Native WP 2FA verifies the setup code. A fresh MFA login is then required. */
(function () {
    'use strict';
    if (window.wp && wp.hooks && window.offsideMfaLogin) {
        wp.hooks.addAction('wp2fa_wizard_method_validated', 'offside/require-mfa-login', function () {
            window.location.assign(window.offsideMfaLogin);
        });
    }
}());
