<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Base Domain
    |--------------------------------------------------------------------------
    */
    'base_domain' => env('BASE_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Path Configuration
    |--------------------------------------------------------------------------
    */
    'caddy_main_config' => env('PANEL_CADDY_MAIN_CONFIG', '/etc/frankenphp-container/Caddyfile'),
    'caddy_reload_config' => env('PANEL_CADDY_RELOAD_CONFIG', '/etc/frankenphp/Caddyfile'),
    'caddy_sites_base' => env('PANEL_CADDY_SITES_BASE', '/etc/frankenphp-container/sites-enabled'),
    'apache_sites_base' => env('PANEL_APACHE_SITES_BASE', '/etc/apache2/sites-enabled'),
    'letsencrypt_base' => env('PANEL_LETSENCRYPT_BASE', '/etc/letsencrypt/live'),
    'letsencrypt_selfsigned_base' => env('PANEL_LETSENCRYPT_SELFSIGNED_BASE', '/etc/letsencrypt/selfsigned'),
    'letsencrypt_custom_base' => env('PANEL_LETSENCRYPT_CUSTOM_BASE', '/etc/letsencrypt/custom'),
    'letsencrypt_csr_base' => env('PANEL_LETSENCRYPT_CSR_BASE', '/etc/letsencrypt/csr'),
    'panel_default_cert_dir' => env('PANEL_DEFAULT_CERT_DIR', '/etc/letsencrypt/selfsigned/_panel_default'),

    /*
    |--------------------------------------------------------------------------
    | Docker Configuration
    |--------------------------------------------------------------------------
    */
    'docker_timeout' => env('PANEL_DOCKER_TIMEOUT', 15),
    'frankenphp_container' => env('PANEL_FRANKENPHP_CONTAINER', 'frankenphp'),
    'frankenphp_restart_timeout' => (int) env('PANEL_FRANKENPHP_RESTART_TIMEOUT', 5),
    'caddy_reload_timeout' => (int) env('PANEL_CADDY_RELOAD_TIMEOUT', 300),
    // Ask Caddy to validate the configuration on disk before the container is
    // restarted; an invalid one would keep every site down after the restart.
    'caddy_validate_before_restart' => (bool) env('PANEL_CADDY_VALIDATE_BEFORE_RESTART', true),
    'php_code_server_container' => env('PANEL_PHP_CODE_SERVER_CONTAINER', 'php-code-server'),

    /*
    |--------------------------------------------------------------------------
    | Portainer Configuration
    |--------------------------------------------------------------------------
    */
    'portainer_url' => env('PORTAINER_URL'),
    'docker_socket_proxy_url' => env('DOCKER_SOCKET_PROXY_URL', 'http://docker-socket-proxy:2375'),
    // docker-socket-proxy serves the Docker API on this Unix socket (the docker_api
    // volume) and on no TCP port. Direct Docker calls go through it whenever the
    // panel container has it; the URL above then only supplies the Host header.
    // Empty: always connect to the URL.
    'docker_socket_proxy_socket' => env('DOCKER_SOCKET_PROXY_SOCKET', '/run/docker-api/docker.sock'),
    'portainer_api_key' => env('PORTAINER_API_KEY'),
    'portainer_endpoint_id' => env('PORTAINER_ENDPOINT_ID', 1),
    'compose_project_root' => env('COMPOSE_PROJECT_ROOT', '/docker_compose_project_root'),
    'compose_project_root_host' => env('COMPOSE_PROJECT_ROOT_HOST', '/opt/alphapanel'),
    'portainer_certbot_image' => env('PORTAINER_CERTBOT_IMAGE', 'certbot/dns-cloudflare:v5.4.0'),

    /*
    |--------------------------------------------------------------------------
    | FTP Configuration
    |--------------------------------------------------------------------------
    */
    'ftp_users_env_path' => env('PANEL_FTP_USERS_ENV', '/docker_compose_project_root/ftp-config/users.env'),
    'ftp_container' => env('PANEL_FTP_CONTAINER', 'ftp-server'),
    'ftp_host' => env('PANEL_FTP_HOST', 'ftp'),
    'ftp_port' => (int) env('PANEL_FTP_PORT', 21),
    'ftp_ssl' => (bool) env('PANEL_FTP_SSL', true),
    // Where docker-compose.yaml publishes SFTP on the host. Shown to the users only.
    'sftp_bind_ip' => env('SFTP_BIND_IP'),
    'sftp_port' => (int) env('SFTP_PORT', 2222),

    /*
    |--------------------------------------------------------------------------
    | Cloudflare DNS
    |--------------------------------------------------------------------------
    */
    'cloudflare_api_token' => env('CLOUDFLARE_API_TOKEN'),
    'cloudflare_email' => env('CLOUDFLARE_EMAIL'),
    'cloudflare_api_key' => env('CLOUDFLARE_APIKEY'),
    'cloudflare_account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
    'server_ip' => env('PANEL_SERVER_IP', '127.0.0.1'),
    'server_public_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('PUBLIC_NETWORK_IP', env('PANEL_SERVER_PUBLIC_IPS', env('PANEL_SERVER_IP', ''))))
    ))),
    'server_private_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('PRIVATE_NETWORK_IP', env('PANEL_SERVER_PRIVATE_IPS', '')))
    ))),

    /*
    |--------------------------------------------------------------------------
    | MySQL Admin (for managed databases)
    |--------------------------------------------------------------------------
    */
    'db_admin_host' => env('DB_HOST', '127.0.0.1'),
    'db_admin_port' => env('DB_PORT', 3306),
    'db_admin_user' => env('DB_USERNAME', 'root'),
    'db_admin_pass' => env('DB_PASSWORD', ''),

    /*
    |--------------------------------------------------------------------------
    | PostgreSQL Admin (for managed PostgreSQL databases)
    |--------------------------------------------------------------------------
    */
    'pg_admin_host' => env('POSTGRESQL_HOST', 'postgres'),
    'pg_admin_port' => (int) env('POSTGRESQL_PORT', 5432),
    'pg_admin_user' => env('POSTGRESQL_USER', 'admin'),
    'pg_admin_pass' => env('POSTGRESQL_PASSWORD', ''),

    /*
    |--------------------------------------------------------------------------
    | Certbot
    |--------------------------------------------------------------------------
    */
    'certbot_email' => env('PANEL_CERTBOT_EMAIL', env('PANEL_ADMIN_EMAIL')),
    'certbot_staging' => (bool) env('PANEL_CERTBOT_STAGING', false),

    /*
    |--------------------------------------------------------------------------
    | Default Admin User (for seeding)
    |--------------------------------------------------------------------------
    */
    'admin_name' => env('PANEL_ADMIN_NAME', 'Admin User'),
    'admin_username' => env('PANEL_ADMIN_USERNAME', 'admin'),
    'admin_email' => env('PANEL_ADMIN_EMAIL', 'admin@example.com'),
    'admin_password' => env('PANEL_ADMIN_PASSWORD', 'change-me-now'),

    /*
    |--------------------------------------------------------------------------
    | Legacy Domain Settings
    |--------------------------------------------------------------------------
    */
    'legacy_derive_unix_user' => env('PANEL_LEGACY_DERIVE_UNIX_USER', false),
    'legacy_default_unix_user' => env('PANEL_LEGACY_DEFAULT_UNIX_USER', 'www-data'),
    'legacy_default_unix_group' => env('PANEL_LEGACY_DEFAULT_UNIX_GROUP', 'www-data'),

    /*
    |--------------------------------------------------------------------------
    | Terminal WebSocket Proxy
    |--------------------------------------------------------------------------
    | Port that `php artisan terminal:serve` listens on.
    | In local dev the browser connects directly: ws://127.0.0.1:{port}
    | In production Caddy proxies /terminal/ws → localhost:{port}
    */
    'terminal_ws_port' => (int) env('TERMINAL_WS_PORT', 2999),

    /*
    |--------------------------------------------------------------------------
    | Per-Site Reverb Port Range
    |--------------------------------------------------------------------------
    | Range of ports allocated to hosted sites when Reverb is enabled.
    | Each site binds its own port inside the frankenphp container and the
    | per-site Caddyfile proxies /app/* and /apps/* to 127.0.0.1:{port}.
    */
    'reverb_port_range' => [
        'min' => (int) env('PANEL_REVERB_PORT_MIN', 8000),
        'max' => (int) env('PANEL_REVERB_PORT_MAX', 8999),
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-Site SSR Port Range
    |--------------------------------------------------------------------------
    | Range of ports allocated to hosted sites when Inertia SSR is enabled.
    | Each site's Node.js SSR process binds its own port inside the frankenphp
    | container. Laravel connects to it internally via INERTIA_SSR_URL.
    */
    'ssr_port_range' => [
        'min' => (int) env('PANEL_SSR_PORT_MIN', 13700),
        'max' => (int) env('PANEL_SSR_PORT_MAX', 14699),
    ],

    /*
    |--------------------------------------------------------------------------
    | SSH Terminal (Host Machine Access)
    |--------------------------------------------------------------------------
    | SSH connection from the container to the host machine.
    | The container connects via SSH key authentication.
    */
    'ssh_host' => env('PANEL_SSH_HOST', 'host.docker.internal'),
    'ssh_port' => (int) env('PANEL_SSH_PORT', 22),
    'ssh_user' => env('PANEL_SSH_USER', 'root'),
    'ssh_key_path' => env('PANEL_SSH_KEY_PATH', '/root/.ssh/alphapanel_ed25519'),

    /*
    |--------------------------------------------------------------------------
    | WebAuthn
    |--------------------------------------------------------------------------
    */
    'webauthn_required_for_admin' => env('PANEL_WEBAUTHN_REQUIRED_FOR_ADMIN', false),

    /*
    |--------------------------------------------------------------------------
    | OAuth (AlphaCenter SSO)
    |--------------------------------------------------------------------------
    | Server-side allowlist of permitted `redirect_uri` values for the OAuth
    | authorization flow. The authorization endpoint rejects any request whose
    | `redirect_uri` is not an exact match in this list, preventing open-redirect
    | based account takeover. Set PANEL_OAUTH_REDIRECT_URIS to a comma-separated
    | list of fully-qualified callback URLs.
    */
    'oauth' => [
        // Abilities an OAuth client may request via `scope` (mirrors the
        // `ability:` middleware in routes/api.php). No scope = `*`.
        'abilities' => [
            'account:read', 'account:write',
            'backups:read', 'backups:write', 'databases:read', 'databases:write',
            'dns:read', 'dns:write', 'docker:read', 'docker:write',
            'domains:read', 'domains:write', 'files:read', 'files:write',
            'mail:read', 'mail:write', 'notifications:write', 'panel:sso', 'security:read', 'security:write',
            'settings:read', 'settings:write', 'system:read', 'system:write',
            'terminal:access', 'users:read', 'users:write',
        ],

        // AlphaCenter (confidential) + AlphaPanel app (public, PKCE-enforced) callbacks.
        // The app callbacks are on by default so the mobile/desktop client works
        // out of the box; set PANEL_APP_OAUTH_REDIRECT_URIS="" to disable them.
        'redirect_uris' => array_values(array_unique(array_filter(array_map(
            'trim',
            [
                ...explode(',', (string) env('PANEL_OAUTH_REDIRECT_URIS', '')),
                ...explode(',', (string) env('PANEL_APP_OAUTH_REDIRECT_URIS', 'alphapanel://oauth/callback,http://localhost:47823/callback')),
                // AlphaCenter SaaS: one URL enables its server-connect callback.
                env('ALPHACENTER_URL') ? rtrim((string) env('ALPHACENTER_URL'), '/').'/servers/oauth/callback' : '',
            ]
        )))),
    ],

    /*
    |--------------------------------------------------------------------------
    | System Updates
    |--------------------------------------------------------------------------
    */
    'update' => [
        'github_repo' => env('PANEL_GITHUB_REPO', 'Alpha-Panel/AlphaPanel'),
        'agent_url' => env('UPDATE_AGENT_URL', 'http://update-agent:8100'),
        'agent_secret' => env('UPDATE_AGENT_SECRET'),
        'check_interval' => (int) env('UPDATE_CHECK_INTERVAL', 86400),
        'auto_check' => (bool) env('UPDATE_AUTO_CHECK', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Docker Services
    |--------------------------------------------------------------------------
    */
    'docker_services' => [
        'compose_dir' => env('DOCKER_SERVICES_COMPOSE_DIR', '/docker_compose_project_root/external-services/docker-services'),
        'local_services_path' => env('LOCAL_SERVICES_COMPOSE_PATH', '/docker_compose_project_root/external-services/local-services.yaml'),
        'volume_base_path' => env('DOCKER_SERVICES_VOLUME_BASE', '/docker_compose_project_root/external-services'),
        'projects_dir' => env('DOCKER_PROJECTS_DIR', '/docker_compose_project_root/external-services/projects'),
        'projects_dir_host' => env('DOCKER_PROJECTS_DIR_HOST', '/opt/alphapanel/external-services/projects'),
    ],

    /*
    |--------------------------------------------------------------------------
    | System Reserved Domains
    |--------------------------------------------------------------------------
    | These domains are used by system services and cannot be registered
    | as customer domains or subdomains in the panel. BASE_DOMAIN (the apex)
    | is never reserved — a misconfigured MAIL_DOMAIN=<apex> must not lock
    | the customer's main site.
    */
    'system_reserved_domains' => array_values(array_filter(array_map(
        fn ($v) => is_string($v) && strcasecmp(trim($v), trim((string) env('BASE_DOMAIN'))) !== 0 ? trim($v) : null,
        [
            env('PANEL_DOMAIN'),
            env('PMA_DOMAIN'),
            env('CODE_SERVER_DOMAIN'),
            env('VAULTWARDEN_DOMAIN'),
            env('N8N_DOMAIN'),
            env('PORTAINER_DOMAIN'),
            env('JENKINS_DOMAIN'),
            env('MAIL_DOMAIN'),
        ],
    ))),

    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    | Toggles for opt-in panel subsystems. Driven by root `.env` so a feature
    | is enabled only when the supporting service is actually deployed.
    */
    'features' => [
        'mailu' => filter_var(env('MAIL_ENABLED', false), FILTER_VALIDATE_BOOL),
        'zimbra' => filter_var(env('ZIMBRA_ENABLED', false), FILTER_VALIDATE_BOOL),
        'mail' => filter_var(env('MAIL_ENABLED', false), FILTER_VALIDATE_BOOL)
            || filter_var(env('ZIMBRA_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mail Subsystem
    |--------------------------------------------------------------------------
    */
    'mail' => [
        'domain' => env('MAIL_DOMAIN'),
        'hostname' => env('MAIL_HOSTNAME', env('MAIL_DOMAIN')),
        'data_path' => env('MAIL_DATA_PATH', './mail-data'),
        'webmail' => env('MAIL_WEBMAIL', 'snappymail'),
        'antivirus' => env('MAIL_ANTIVIRUS', 'none'),
        'message_size_limit' => env('MAIL_MESSAGE_SIZE_LIMIT', '50000000'),
        'mailu_admin_url' => env('MAILU_ADMIN_URL', 'http://mailu-admin:8080'),
        'webmail_panel_url' => env('MAIL_WEBMAIL_PANEL_URL'),
        'admin_panel_url' => env('MAIL_ADMIN_PANEL_URL'),
        'mailu_api_base' => env('MAILU_API_BASE', 'http://mailu-admin:8080/api/v1'),
        'relay' => [
            'host' => env('MAIL_RELAY_HOST'),
            'port' => (int) env('MAIL_RELAY_PORT', 587),
            'username' => env('MAIL_RELAY_USERNAME'),
            'password' => env('MAIL_RELAY_PASSWORD'),
        ],
        'zimbra' => [
            'enabled' => filter_var(env('ZIMBRA_ENABLED', false), FILTER_VALIDATE_BOOL),
            'admin_url' => env('ZIMBRA_ADMIN_URL'),
            'admin_user' => env('ZIMBRA_ADMIN_USER'),
            'admin_password' => env('ZIMBRA_ADMIN_PASSWORD'),
            'default_mx_host' => env('ZIMBRA_DEFAULT_MX_HOST'),
            'default_mx_priority' => (int) env('ZIMBRA_DEFAULT_MX_PRIORITY', 10),
            'default_spf_include' => env('ZIMBRA_DEFAULT_SPF_INCLUDE'),
            'inbound_smtp_host' => env('ZIMBRA_INBOUND_SMTP_HOST'),
            'default_timezone' => env('ZIMBRA_DEFAULT_TIMEZONE', 'Europe/Istanbul'),
            'verify_tls' => filter_var(env('ZIMBRA_VERIFY_TLS', true), FILTER_VALIDATE_BOOL),
            'timeout_seconds' => (int) env('ZIMBRA_TIMEOUT_SECONDS', 15),
        ],
    ],
];
