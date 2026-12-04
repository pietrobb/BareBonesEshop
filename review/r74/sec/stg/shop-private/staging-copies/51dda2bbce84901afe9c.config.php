<?php
// The staging copy in /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/www/shop/test as the live shop made it (StagingRegistry). Not the copy's own config.php.
return array (
  'db_driver' => 'sqlite',
  'db_sqlite_path' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/db/shop.sqlite',
  'private_runtime_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging',
  'app_url' => 'https://shop.example/test',
  'jobs_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/jobs',
  'admin_identity_key' => 'abababababababababababababababababababababababababababababababab',
  'invoice_storage_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/invoices',
  'backup_storage_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/backups',
  'backup_log_file' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/logs/backup.log',
  'backup_recovery_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/restore-recovery',
  'structured_log_file' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/logs/application.jsonl',
  'metrics_log_file' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/logs/metrics.jsonl',
  'update_storage_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/updates',
  'private_cache_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/cache',
  'digital_assets_base_dir' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/downloads',
  'gdpr_salt_file' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/shop-private-staging/secrets/gdpr_salt',
  'extensions' => 
  array (
  ),
  'outbound_webhooks' => 
  array (
  ),
  'providers' => 
  array (
    'payment' => 
    array (
    ),
    'shipping' => 
    array (
    ),
    'mail' => 
    array (
    ),
    'tax' => 
    array (
    ),
    'erp' => 
    array (
    ),
  ),
  'integrations' => 
  array (
    'http_shipping' => 
    array (
      'base_url' => '',
      'api_key' => '',
      'carrier_code' => 'http-carrier',
      'supports_cod' => false,
      'timeout' => 15,
      'rates_timeout' => 5,
    ),
    'http_erp' => 
    array (
      'base_url' => '',
      'api_key' => '',
      'timeout' => 15,
    ),
  ),
  'merchant_notifications' => 
  array (
    'enabled' => true,
    'recipients' => 
    array (
    ),
    'locale' => '',
    'events' => 
    array (
      'created' => true,
      'paid' => true,
    ),
    'templates' => 
    array (
      'created' => 'merchant_order_created',
      'paid' => 'merchant_order_paid',
    ),
  ),
  'incident_alerts' => 
  array (
    'enabled' => false,
    'recipients' => 
    array (
    ),
    'locale' => '',
    'window_seconds' => 900,
    'checkout_failures' => 3,
    'browser_errors' => 5,
    'cooldown_seconds' => 900,
    'browser_cooldown_seconds' => 21600,
    'retention_days' => 90,
    'lease_seconds' => 300,
    'heartbeat_max_age_seconds' => 300,
    'telegram' => 
    array (
      'bot_token' => '',
      'chat_id' => '',
    ),
  ),
  'drift_guard' => 
  array (
    'recipients' => 
    array (
    ),
    'exclude' => 
    array (
    ),
  ),
  'stock_alerts' => 
  array (
    'enabled' => true,
    'low' => 5,
    'critical' => 2,
    'recipients' => 
    array (
    ),
    'digest_hour' => NULL,
    'locale' => '',
  ),
  'cart_reminder' => 
  array (
    'enabled' => false,
    'delay_hours' => 24,
    'max_age_hours' => 72,
    'email_window_hours' => 168,
  ),
  'stripe_secret_key' => '',
  'stripe_publishable_key' => '',
  'stripe_webhook_secret' => '',
  'gopay_goid' => '',
  'gopay_client_id' => '',
  'gopay_client_secret' => '',
  'gopay_env' => 'sandbox',
  'comgate_merchant' => '',
  'comgate_secret' => '',
  'comgate_test' => false,
  'thepay_merchant_id' => '',
  'thepay_project_id' => '',
  'thepay_password' => '',
  'thepay_env' => 'demo',
  'payu_client_id' => '',
  'payu_client_secret' => '',
  'payu_second_key' => '',
  'payu_pos_id' => '',
  'payu_env' => 'sandbox',
  'payu_signature_algorithm' => '',
  'shipping_webhook_secrets' => 
  array (
    'packeta' => '',
    'gls' => '',
  ),
  'operations' => 
  array (
    'scheduled_backup' => false,
    'scheduled_gdpr_retention' => false,
  ),
  'allow_mock_webhook' => false,
  'mock_webhook_secret' => '',
  'provider_defaults' => 
  array (
    'mail' => 'log',
  ),
  'staging' => 
  array (
    'enabled' => true,
    'user' => 'staging',
    'password_hash' => '$2y$12$vnflR92Joky/.ghocOf02.4y7gtcEfLTjNBIaPuT/hzUetVt5ldpW',
    'source' => '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r74/sec/stg/www/shop',
    'cloned_at' => '2026-12-04T17:16:18+00:00',
    'expires_at' => '2027-01-03T17:16:18+00:00',
  ),
);
