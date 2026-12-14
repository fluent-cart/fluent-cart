#!/usr/bin/env bash
# For an authorized local test installation only. Creates a four-hour session
# for the explicitly named existing user; never falls back to another account.
# Usage: bash wp-auth-cookie.sh USER_LOGIN WORDPRESS_ROOT OUTPUT_JSON
# OUTPUT_JSON must not already exist. Never print/upload its secret contents.
set -euo pipefail
if [[ $# -ne 3 ]]; then
  echo 'Usage: wp-auth-cookie.sh USER_LOGIN WORDPRESS_ROOT OUTPUT_JSON' >&2
  exit 2
fi
if [[ ! -f "$2/wp-load.php" ]]; then
  echo 'WORDPRESS_ROOT must contain wp-load.php.' >&2
  exit 2
fi
umask 077
set -o noclobber
FCT_PARITY_LOGIN="$1" wp eval --path="$2" '
$user = get_user_by("login", getenv("FCT_PARITY_LOGIN"));
if (!$user) {
    WP_CLI::error("The specified test user does not exist.");
}
$host = wp_parse_url(home_url(), PHP_URL_HOST);
if ($host !== wp_parse_url(site_url(), PHP_URL_HOST)) {
    WP_CLI::error("Different home/site hosts require the normal browser login flow.");
}
$expires = time() + 4 * HOUR_IN_SECONDS;
$token = WP_Session_Tokens::get_instance($user->ID)->create($expires);
$secureAuth = is_ssl() || force_ssl_admin();
$secureLogin = $secureAuth && wp_parse_url(home_url(), PHP_URL_SCHEME) === "https";
$domain = COOKIE_DOMAIN ? COOKIE_DOMAIN : $host;
$cookies = [];
$loggedIn = wp_generate_auth_cookie($user->ID, $expires, "logged_in", $token);
foreach (array_unique([COOKIEPATH, SITECOOKIEPATH]) as $path) {
    $cookies[] = ["name" => LOGGED_IN_COOKIE, "value" => $loggedIn,
        "domain" => $domain, "path" => $path ?: "/", "expires" => $expires,
        "httpOnly" => true, "secure" => $secureLogin, "sameSite" => "Lax"];
}
$auth = wp_generate_auth_cookie($user->ID, $expires, $secureAuth ? "secure_auth" : "auth", $token);
foreach (array_unique([ADMIN_COOKIE_PATH, PLUGINS_COOKIE_PATH]) as $path) {
    $cookies[] = ["name" => $secureAuth ? SECURE_AUTH_COOKIE : AUTH_COOKIE, "value" => $auth,
        "domain" => $domain, "path" => $path ?: "/", "expires" => $expires,
        "httpOnly" => true, "secure" => $secureAuth, "sameSite" => "Lax"];
}
echo wp_json_encode($cookies);
' > "$3"
