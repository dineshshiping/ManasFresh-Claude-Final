-- DEFAULT NON-SENSITIVE DATA
-- Do not seed a fixed administrator. The installer must create it with
-- user-entered values and password_hash(PASSWORD_DEFAULT).
-- The installer must replace the empty app_secret_key with a random secret.

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_type`, `autoload`) VALUES
('site_name',                   'ManasFresh',                  'text',     1),
('site_tagline',                'Pure Organic, Pure Life',     'text',     1),
('site_email',                  '',                            'text',     1),
('site_phone',                  '',                            'text',     1),
('site_address',                'India',                       'text',     1),
('about_us_content',            'Welcome to ManasFresh.',      'text',     1),
('currency',                    'INR',                         'text',     1),
('currency_symbol',             '₹',                           'text',     1),
('app_secret_key',              '',                            'password', 0),
('base_url',                    '',                            'text',     1),
('customer_panel_enabled',      '1',                           'boolean',  1),
('maintenance_mode',            '0',                           'boolean',  1),
('wallet_enabled',              '1',                           'boolean',  1),
('bank_enabled',                '0',                           'boolean',  1),
('upi_enabled',                 '0',                           'boolean',  1),
('cod_enabled',                 '0',                           'boolean',  1),
('gst_enabled',                 '1',                           'boolean',  1),
('wallet_min_addition',         '100',                         'number',   1),
('wallet_max_addition',         '100000',                      'number',   1),
('bank_name',                   '',                            'text',     1),
('bank_account_name',           '',                            'text',     1),
('bank_account_number',         '',                            'text',     1),
('bank_ifsc',                   '',                            'text',     1),
('upi_id',                      '',                            'text',     1),
('upi_number',                  '',                            'text',     1),
('otp_mode',                    'disabled',                       'text',     1),
('dummy_otp',                   '',                            'password', 0),
('otp_expiry_minutes',          '5',                           'number',   1),
('otp_resend_cooldown_seconds', '60',                          'number',   1),
('otp_max_per_phone_per_hour',  '5',                           'number',   1),
('otp_max_per_ip_per_hour',     '20',                          'number',   1),
('otp_max_verify_attempts',     '5',                           'number',   1),
('firebase_api_key',            '',                            'password', 0),
('firebase_auth_domain',        '',                            'text',     0),
('firebase_project_id',         '',                            'text',     0),
('smtp_enabled',                '0',                           'boolean',  1),
('smtp_host',                   '',                            'text',     0),
('smtp_port',                   '587',                         'number',   0),
('smtp_username',               '',                            'text',     0),
('smtp_password',               '',                            'password', 0),
('smtp_encryption',             'tls',                         'text',     0),
('smtp_from_email',             '',                            'text',     0),
('smtp_from_name',              'ManasFresh',                  'text',     0),
('volumetric_divisor',          '5000',                        'number',   1),
('weight_rounding_mode',        'next_0_5kg',                  'text',     1),
('low_stock_threshold',         '5',                           'number',   1),
('timezone',                    'UTC',                         'text',     1),
('schema_version',              '1',                           'number',   0),
('seller_legal_name',           '',                            'text',     0),
('seller_gstin',                '',                            'text',     0),
('seller_state',                '',                            'text',     0),
('app_env',                     'production',                  'text',     0);

INSERT INTO `categories`
(`id`, `name`, `slug`, `description`, `status`, `display_order`) VALUES
(1, 'Organic Products', 'organic-products',
 'Default organic products category.', 'active', 1);

INSERT INTO `shipping_zones`
(`id`, `zone_name`, `courier_name`, `estimated_delivery_days`, `is_fallback`, `status`) VALUES
(1, 'Local Zone',    'Default Courier', '1-3 days', 0, 'active'),
(2, 'Regional Zone', 'Default Courier', '3-5 days', 0, 'active'),
(3, 'Fallback Zone', 'Default Courier', '5-8 days', 1, 'active');

INSERT INTO `shipping_rates`
(`zone_id`, `slab_kg`, `prepaid_rate`, `cod_rate`,
 `prepaid_extra_per_kg`, `cod_extra_per_kg`, `cod_handling_fee`,
 `minimum_shipping_charge`, `status`) VALUES
(1,  2.00,  60.00,   90.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(1,  5.00, 120.00,  160.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(1, 10.00, 220.00,  280.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(1, 20.00, 400.00,  500.00, 25.00, 35.00, 30.00,  60.00, 'active'),
(2,  2.00,  90.00,  130.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(2,  5.00, 180.00,  240.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(2, 10.00, 340.00,  430.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(2, 20.00, 650.00,  820.00, 35.00, 45.00, 40.00,  90.00, 'active'),
(3,  2.00, 120.00,  180.00, 45.00, 60.00, 50.00, 120.00, 'active'),
(3,  5.00, 240.00,  340.00, 45.00, 60.00, 50.00, 120.00, 'active'),
(3, 10.00, 460.00,  620.00, 45.00, 60.00, 50.00, 120.00, 'active'),
(3, 20.00, 900.00, 1200.00, 45.00, 60.00, 50.00, 120.00, 'active');
