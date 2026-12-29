<?php
update_option('woocommerce_currency', 'USD');
update_option('woocommerce_default_country', 'US:CA');
update_option('woocommerce_stripe_settings', [
    'enabled' => 'yes',
    'testmode' => 'yes',
    'test_secret_key' => getenv('STRIPE_SECRET_KEY') ?: 'sk_test_synthetic',
    'test_publishable_key' => 'pk_test_synthetic',
    'capture' => 'yes',
    'upe_checkout_experience_enabled' => 'yes',
]);
