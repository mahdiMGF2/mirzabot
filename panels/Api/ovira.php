<?php
// Ovira panel (https://github.com/Erfan-XRay/Ovira). The panel address is the URL with its
// secret path, for example https://panel.example.com/ovira-7f3c, and the password is an
// API token created on Settings -> API with clients.view, clients.create, clients.edit,
// clients.reset and clients.delete.
function ovira_api_base($url_panel)
{
    $base = rtrim((string) $url_panel, '/');
    if (substr($base, -4) !== '/api') {
        $base .= '/api';
    }
    return $base;
}
// The oldest Ovira release this driver was built and tested against.
if (!defined('OVIRA_MIN_VERSION')) {
    define('OVIRA_MIN_VERSION', '2.4.0');
}
// ovira_version_error checks the panel's version (GET /api/meta, no token needed) once
// per panel address and process. It returns null when the panel is new enough, else
// the message to show.
function ovira_version_error($url_panel)
{
    static $checked = array();
    $base = ovira_api_base($url_panel);
    if (array_key_exists($base, $checked)) {
        return $checked[$base];
    }
    $ch = curl_init($base . '/meta');
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => array('Accept: application/json'),
    ));
    $body = curl_exec($ch);
    if ($body === false) {
        // Not cached: the panel may be back on the next call.
        return curl_error($ch);
    }
    $version = (string) (json_decode($body, true)['version'] ?? '');
    $plain = ltrim($version, 'vV');
    if (preg_match('/^\d+\.\d+\.\d+/', $plain) && version_compare($plain, OVIRA_MIN_VERSION, '>=')) {
        return $checked[$base] = null;
    }
    return $checked[$base] = 'Ovira ' . OVIRA_MIN_VERSION . ' or newer is required (this panel runs ' . ($version !== '' ? $version : 'an unknown version') . '). Update the panel with: ovira update';
}
function request_ovira($location, $method, $path, $body = null)
{
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    if (!$panel) {
        return array('status' => null, 'body' => null, 'error' => 'Panel Not Found');
    }
    $versionError = ovira_version_error($panel['url_panel']);
    if ($versionError !== null) {
        return array('status' => null, 'body' => null, 'error' => $versionError);
    }
    $req = new CurlRequest(ovira_api_base($panel['url_panel']) . $path);
    $req->setHeaders(array(
        'Accept: application/json',
        'Content-Type: application/json'
    ));
    $req->setBearerToken($panel['password_panel']);
    $payload = $body === null ? null : json_encode($body);
    if ($method == "GET") {
        return $req->get();
    } elseif ($method == "POST") {
        return $req->post($payload);
    } elseif ($method == "PUT") {
        return $req->put($payload);
    }
    return $req->delete($payload);
}
// ovira_error_msg turns a failed response into a short message for the admin.
function ovira_error_msg(array $response)
{
    if (!empty($response['error'])) {
        return $response['error'];
    }
    $body = json_decode($response['body'] ?? '', true);
    if (is_array($body) && !empty($body['error'])) {
        $msg = $body['error'];
        if (!empty($body['field'])) {
            $msg .= ' (' . $body['field'] . ')';
        }
        return $msg;
    }
    return 'error code : ' . $response['status'];
}
function ovira_failed(array $response)
{
    return !empty($response['error']) || empty($response['status']) || $response['status'] >= 400;
}
// Ovira client names: 2-48 ASCII letters, digits, dot, dash, underscore or @, starting
// with a letter or digit.
function ovira_valid_name($name)
{
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{1,47}$/', (string) $name) === 1;
}
// getuser_ovira finds a client by its exact name. The API searches by substring, so the
// result pages are walked and compared by name.
function getuser_ovira($username_account, $location)
{
    $page = 1;
    $size = 500;
    do {
        $response = request_ovira($location, "GET", '/clients?size=' . $size . '&page=' . $page . '&q=' . rawurlencode($username_account));
        $response['user'] = null;
        if (ovira_failed($response)) {
            return $response;
        }
        $list = json_decode($response['body'] ?? '', true);
        foreach ($list['items'] ?? [] as $item) {
            if (strcasecmp($item['name'], $username_account) == 0) {
                $response['user'] = $item;
                return $response;
            }
        }
        $total = (int) ($list['total'] ?? 0);
        $page++;
    } while (($page - 1) * $size < $total && $page <= 20);
    $response['status'] = 404;
    $response['body'] = json_encode(array('error' => 'User not found'));
    return $response;
}
function status_ovira(array $user)
{
    $status = $user['status'] ?? 'active';
    if ($status == "active" && !empty($user['pending'])) {
        return "on_hold";
    }
    return $status;
}
function reset_strategy_ovira($strategy)
{
    $map = array(
        'daily' => 'day',
        'weekly' => 'week',
        'monthly' => 'month',
        'yearly' => 'year',
    );
    return $map[$strategy] ?? 'no_reset';
}
// links_ovira reads the share links (Xray and other proxy-app links) of a subscription.
// OpenVPN and other profile-based protocols are only on the subscription page.
function links_ovira($sub_url)
{
    if (empty($sub_url)) {
        return [];
    }
    $url = $sub_url . (strpos($sub_url, '?') === false ? '?' : '&') . 'format=base64';
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT_MS => ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT => 'v2rayN/7.0',
        CURLOPT_HTTPHEADER => array('Accept: text/plain'),
    ));
    $links = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($links === false || $status >= 400) {
        return [];
    }
    $links = trim((string) $links);
    $decoded = base64_decode($links, true);
    if ($decoded !== false) {
        $links = $decoded;
    }
    // Skip the feed's header lines (#profile-title, #profile-web-page-url and so on).
    return array_values(array_filter(array_map('trim', explode("\n", $links)), fn($link) => $link !== '' && $link[0] !== '#' && strpos($link, '://') !== false));
}
// ovira_template returns the groups and inbounds a new client gets: the product's
// template, else the panel's.
function ovira_template($location, $name_product)
{
    $stmt = $GLOBALS['pdo']->prepare("SELECT * FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all') ORDER BY Location = '/all' LIMIT 1");
    $stmt->execute([$name_product, $location]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    foreach (array($product['inbounds'] ?? null, $panel['proxies'] ?? null) as $raw) {
        $template = json_decode((string) $raw, true);
        if (is_array($template) && (!empty($template['groups']) || !empty($template['instances']))) {
            return array(
                'groups' => array_map('intval', $template['groups'] ?? []),
                'instances' => array_map('intval', $template['instances'] ?? []),
            );
        }
    }
    return array('groups' => [], 'instances' => []);
}
// $limitip is the product's limit_ip (0 = no device cap).
function adduser_ovira($location, $data_limit, $username_ac, $timestamp, $name_product, $note = '', $limitip = 0)
{
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    $template = ovira_template($location, $name_product);
    $data = array(
        'name' => $username_ac,
        'note' => mb_strcut((string) $note, 0, 500, 'UTF-8'),
        'enabled' => true,
        'trafficLimit' => (int) $data_limit,
        'expireAt' => (int) $timestamp,
        'expireAfterDays' => 0,
    );
    if (!empty($template['groups'])) {
        $data['groups'] = $template['groups'];
    }
    if (!empty($template['instances'])) {
        $data['instances'] = $template['instances'];
    }
    if (intval($limitip) > 0) {
        $data['maxDevices'] = intval($limitip);
    }
    $on_hold = $name_product == "usertest" ? $panel['on_hold_test'] != "0" : $panel['conecton'] != "offconecton";
    if ($on_hold && $timestamp != 0 && $timestamp - time() >= 86400) {
        $data['expireAt'] = 0;
        $data['expireAfterDays'] = min(3650, max(1, (int) round(($timestamp - time()) / 86400)));
    }
    return request_ovira($location, "POST", '/clients', $data);
}
// ovira_client_body is the full update body of a client: PUT replaces every field it
// names, so the current values are sent back with the changes. Password, groups, speed
// and subscription settings are left out, which keeps them as they are.
function ovira_client_body(array $user)
{
    return array(
        'name' => $user['name'],
        'note' => $user['note'] ?? '',
        'contact' => $user['contact'] ?? '',
        'enabled' => (bool) ($user['enabled'] ?? true),
        'trafficLimit' => (int) ($user['trafficLimit'] ?? 0),
        'expireAt' => (int) ($user['expireAt'] ?? 0),
        'expireAfterDays' => (int) ($user['expireAfterDays'] ?? 0),
        'maxDevices' => (int) ($user['maxDevices'] ?? 0),
        'resetStrategy' => $user['resetStrategy'] ?? '',
        'resetEveryDays' => (int) ($user['resetEveryDays'] ?? 0),
        'resetAnchor' => (int) ($user['resetAnchor'] ?? 0),
        'staticIp' => $user['staticIp'] ?? '',
        'instances' => array_map('intval', $user['instances'] ?? []),
    );
}
function Modifyuser_ovira($location, $username_account, array $data)
{
    $response = getuser_ovira($username_account, $location);
    if ($response['user'] === null) {
        return $response;
    }
    $body = array_merge(ovira_client_body($response['user']), $data);
    return request_ovira($location, "PUT", '/clients/' . $response['user']['id'], $body);
}
function action_ovira($location, $username_account, $action, $body = null)
{
    $response = getuser_ovira($username_account, $location);
    if ($response['user'] === null) {
        return $response;
    }
    return request_ovira($location, "POST", '/clients/' . $response['user']['id'] . '/' . $action, $body);
}
function removeuser_ovira($location, $username_account)
{
    $response = getuser_ovira($username_account, $location);
    if ($response['user'] === null) {
        return $response;
    }
    return request_ovira($location, "DELETE", '/clients/' . $response['user']['id']);
}
