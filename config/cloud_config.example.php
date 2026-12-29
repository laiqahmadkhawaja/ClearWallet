<?php
// Copy this file to config/cloud_config.php on your Cloud PHP/MySQL server.
// Leave it absent on Android so the app runs offline with SQLite3.

define('MYSQL_HOST', '127.0.0.1');
define('MYSQL_PORT', 3306);
define('MYSQL_USER', 'your_db_user');
define('MYSQL_PASS', 'your_db_password');
define('MYSQL_DB',   'personal_finance');

// Legacy single-user sync token (maps to 'default' tenant).
define('CLOUD_API_TOKEN', 'change-this-secret-token');

// Admin token for admin.php to generate/manage per-user multi-tenant tokens.
define('CLOUD_ADMIN_TOKEN', 'change-this-admin-token');
