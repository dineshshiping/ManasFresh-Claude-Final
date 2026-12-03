-- Adds settings introduced after the base seed. INSERT IGNORE never overwrites operator values.
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_type`, `autoload`) VALUES
('sms_webhook_url',             '',      'text',     0),
('sms_webhook_token',           '',      'password', 0),
('sms_sender_id',               '',      'text',     0),
('firebase_web_api_key',        '',      'text',     1),
('firebase_app_id',             '',      'text',     1),
('retention_otp_days',          '30',    'number',   0),
('retention_token_days',        '90',    'number',   0),
('retention_temp_upload_hours', '24',    'number',   0),
('retention_proof_days',        '180',   'number',   0),
('retention_audit_days',        '365',   'number',   0);
