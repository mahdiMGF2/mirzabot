<?php
/**
 * Zagros panel API — fully standalone.
 *
 * Contract: https://zagrosgm.github.io/zagros-docs/docs/api
 *
 * This file owns the complete Zagros HTTP surface (admin token, system,
 * inbounds, user CRUD, reset, revoke_sub and the node compatibility routes)
 * and deliberately does NOT include or call anything from Api/Marzban.php:
 * every Zagros panel row goes through the transport below and nothing else.
 *
 * Zagros-specific rules implemented here:
 *
 *  - The admin JWT lifetime is configurable (JWT_ACCESS_TOKEN_EXPIRE_MINUTES),
 *    so the token cache window is short: ZAGROS_TOKEN_TTL seconds.
 *  - A request that still answers HTTP 401 gets one forced token refresh and
 *    exactly one retry (zagros_request()).
 *  - Success is recognised from the HTTP status, never from Marzban's exact
 *    `detail` wording, because Zagros phrases its messages itself.
 *
 * Panels are stored with type = "zagros" and version_panel = "0" — the
 * "current" API generation (proxies/inbounds payloads, Unix expiry values)
 * that the Zagros documentation prescribes for MirzaBot. Only that generation
 * is implemented here; the legacy "1" (pasarguard) payload shapes belong to
 * Api/Marzban.php and are never used for Zagros rows.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../request.php';
date_default_timezone_set('Asia/Tehran');

/**
 * Seconds a Zagros admin token may be reused from the datelogin cache.
 */
const ZAGROS_TOKEN_TTL = 120;

/**
 * Fetch (or reuse the cached) admin JWT for a panel row.
 *
 * @param string $code_panel code_panel column of the marzban_panel row
 * @param bool   $verify     false bypasses the cache and persists a fresh token
 * @return array{access_token?: string, error?: string}|null
 */
function zagros_token_panel($code_panel, $verify = true)
{
    $panel = select("marzban_panel", "*", "code_panel", $code_panel, "select");
    if ($panel === null) {
        return null;
    }

    if ($panel['datelogin'] != null && $verify) {
        $date = json_decode($panel['datelogin'], true);
        if (isset($date['time'])) {
            $start_date = time() - strtotime($date['time']);
            if ($start_date <= ZAGROS_TOKEN_TTL) {
                return $date;
            }
        }
    }

    $req = new CurlRequest($panel['url_panel'] . '/api/admin/token');
    $req->setHeaders(array(
        'Content-Type: application/x-www-form-urlencoded',
        'accept: application/json'
    ));
    $response = $req->post(array(
        'username' => $panel['username_panel'],
        'password' => $panel['password_panel']
    ));
    if (!empty($response['error'])) {
        return array("error" => $response['error']);
    }
    $body = json_decode($response['body'], true);
    if (isset($body['access_token'])) {
        update("marzban_panel", "datelogin", json_encode(array(
            'time' => date('Y/m/d H:i:s'),
            'access_token' => $body['access_token']
        )), 'name_panel', $panel['name_panel']);
    }
    return $body;
}

/**
 * Run $op — a callable returning a CurlRequest response array — and, when the
 * panel answers HTTP 401, refresh the admin token once and retry exactly once.
 *
 * @param string   $code_panel code_panel column of the marzban_panel row
 * @param callable $op
 * @return array
 */
function zagros_request($code_panel, callable $op)
{
    $response = $op();
    if (is_array($response) && (int) ($response['status'] ?? 0) === 401) {
        // verify = false bypasses the cached token and persists a fresh one.
        zagros_token_panel($code_panel, false);
        $response = $op();
    }
    return $response;
}

/**
 * Load the panel row for $location and return ['error' => ...] when missing,
 * so endpoint functions can bail out the same way their callers expect.
 *
 * @param string $location name_panel of the panel row
 * @return array|null
 */
function zagros_panel_row($location)
{
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    if (!$panel) {
        return array('error' => 'Panel Not Found');
    }
    return $panel;
}

/**
 * Authenticated JSON request against a Zagros panel.
 *
 * @param array       $panel   panel row (needs code_panel, url_panel)
 * @param string      $method  HTTP method (GET/POST/PUT/DELETE)
 * @param string      $path    path below the panel origin, e.g. "/api/user/x"
 * @param string|null $payload raw JSON body for POST/PUT
 * @return array{status?: int, body?: string, error?: string}
 */
function zagros_http(array $panel, $method, $path, $payload = null)
{
    $token = zagros_token_panel($panel['code_panel']);
    if (!empty($token['error'])) {
        return $token;
    }
    $headers = array('accept: application/json');
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    return zagros_request($panel['code_panel'], function () use ($panel, $method, $path, $payload, $token, $headers) {
        $req = new CurlRequest($panel['url_panel'] . $path);
        $req->setHeaders($headers);
        $req->setBearerToken($token['access_token']);
        switch ($method) {
            case 'POST':
                return $payload === null ? $req->post(array()) : $req->post($payload);
            case 'PUT':
                return $req->put($payload);
            case 'DELETE':
                return $req->delete();
            default:
                return $req->get();
        }
    });
}

/**
 * GET /api/user/{username} — CurlRequest response array.
 *
 * @param string $username account to fetch
 * @param string $location name_panel of the panel row
 * @return array
 */
function zagros_get_user($username, $location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'GET', '/api/user/' . $username);
}

/**
 * GET /api/system — decoded JSON (or null), matching the raw-curl shape the
 * admin stats screen expects.
 *
 * @param string $location name_panel of the panel row
 * @return array|null
 */
function zagros_get_system($location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error']) || !isset($panel['url_panel'])) {
        return null;
    }
    $token = zagros_token_panel($panel['code_panel']);
    if (!isset($token['access_token'])) {
        return null;
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $panel['url_panel'] . '/api/system');
    curl_setopt($ch, CURLOPT_HTTPGET, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token['access_token']
    ));
    $output = curl_exec($ch);
    return json_decode($output, true);
}

/**
 * GET /api/inbounds — decoded JSON (or null), the shape
 * admin.php's inbound-deactivate flow indexes by protocol.
 *
 * @param string $location name_panel of the panel row
 * @return array|null
 */
function zagros_get_inbounds($location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error']) || !isset($panel['url_panel'])) {
        return null;
    }
    $token = zagros_token_panel($panel['code_panel']);
    if (!isset($token['access_token'])) {
        return null;
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $panel['url_panel'] . '/api/inbounds');
    curl_setopt($ch, CURLOPT_HTTPGET, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token['access_token']
    ));
    $output = curl_exec($ch);
    return json_decode($output, true);
}

/**
 * GET /api/nodes — CurlRequest response array; body is a bare JSON array.
 *
 * @param string $location name_panel of the panel row
 * @return array
 */
function zagros_get_nodes($location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'GET', '/api/nodes');
}

/**
 * GET /api/node/{id} — CurlRequest response array.
 *
 * @param string $location name_panel of the panel row
 * @param int    $nodeid
 * @return array
 */
function zagros_get_node($location, $nodeid)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'GET', '/api/node/' . $nodeid);
}

/**
 * GET /api/nodes/usage — CurlRequest response array.
 *
 * @param string $location name_panel of the panel row
 * @return array
 */
function zagros_get_nodes_usage($location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'GET', '/api/nodes/usage');
}

/**
 * POST /api/user/{username}/reset — CurlRequest response array.
 *
 * @param string $username account to reset
 * @param string $location name_panel of the panel row
 * @return array
 */
function zagros_reset_usage($username, $location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'POST', '/api/user/' . $username . '/reset');
}

/**
 * POST /api/user/{username}/revoke_sub — CurlRequest response array.
 *
 * @param string $username account
 * @param string $location name_panel of the panel row
 * @return array
 */
function zagros_revoke_sub($username, $location)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'POST', '/api/user/' . $username . '/revoke_sub');
}

/**
 * POST /api/user — create an account (current-API payload only: proxies,
 * inbounds, Unix-second expiry, on_hold via status + duration).
 *
 * @param string      $location          name_panel of the panel row
 * @param int         $data_limit        bytes;0 = unlimited
 * @param string      $username_ac
 * @param int         $timestamp         unix expiry;0 = never
 * @param string      $note
 * @param string      $data_limit_reset  reset strategy
 * @param string|bool $name_product      product row to take inbounds/proxies from
 * @return array
 */
function zagros_add_user($location, $data_limit, $username_ac, $timestamp, $note = '', $data_limit_reset = 'no_reset', $name_product = false)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }

    $inbounds = null;
    if ($panel['inbounds'] != null && $panel['inbounds'] != "null") {
        if ($name_product != false && $name_product != "usertest") {
            $stmt = $GLOBALS['pdo']->prepare("SELECT * FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all') ORDER BY Location = '/all' LIMIT 1");
            $stmt->execute([$name_product, $location]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($product == false || $product['inbounds'] == false) {
                $inbounds = json_decode($panel['inbounds'], true);
            } else {
                $inbounds = json_decode($product['inbounds'], true);
                $panel['proxies'] = $product['proxies'];
            }
        } else {
            $inbounds = json_decode($panel['inbounds'], true);
        }
    }
    if (!panelProtocolsConfigured($panel['proxies'])) {
        return panelProtocolsMissingError($panel['name_panel']);
    }

    $data = array(
        "proxies" => json_decode($panel['proxies']),
        "data_limit" => $data_limit,
        "username" => $username_ac,
        "note" => $note,
        "data_limit_reset_strategy" => $data_limit_reset
    );
    if (isset($inbounds)) {
        $data['inbounds'] = $inbounds;
    }
    $startOnHold = $name_product == "usertest"
        ? ($panel['on_hold_test'] != "0")
        : ($panel['conecton'] != "offconecton");
    if ($timestamp == 0) {
        $data["expire"] = 0;
    } elseif ($startOnHold) {
        // First connection starts the service: hold it until the user connects.
        $data["expire"] = 0;
        $data["status"] = "on_hold";
        $data["on_hold_expire_duration"] = $timestamp - time();
    } else {
        $data["expire"] = $timestamp;
    }

    return zagros_http($panel, 'POST', '/api/user', json_encode($data));
}

/**
 * DELETE /api/user/{username} with one token-refresh retry.
 *
 * Success is any 2xx response: Zagros documents the result as a "success
 * detail" without promising any exact wording.
 *
 * @param string $location name_panel of the panel row
 * @param string $username account to delete
 * @return array{ok: bool, status?: int, detail?: mixed, error?: string}
 */
function zagros_remove_user($location, $username)
{
    $panel = select("marzban_panel", "*", "name_panel", $location, "select");
    if (!$panel) {
        return array('ok' => false, 'error' => 'Panel Not Found');
    }
    $response = zagros_http($panel, 'DELETE', '/api/user/' . $username);
    if (!empty($response['error'])) {
        return array('ok' => false, 'error' => $response['error']);
    }
    $status = (int) ($response['status'] ?? 0);
    $body = json_decode($response['body'] ?? '', true);
    $detail = is_array($body) ? ($body['detail'] ?? null) : null;
    if ($status < 200 || $status >= 300) {
        return array('ok' => false, 'status' => $status, 'detail' => $detail);
    }
    return array('ok' => true, 'status' => $status, 'detail' => $detail);
}

/**
 * PUT /api/user/{username} — CurlRequest response array.
 *
 * @param string $location name_panel of the panel row
 * @param string $username account to modify
 * @param array  $data     JSON payload
 * @return array
 */
function zagros_modify_user($location, $username, array $data)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'PUT', '/api/user/' . $username, json_encode($data));
}

/**
 * PUT /api/node/{id} — decoded JSON (the admin node screens ignore the
 * return value; the shape matches Modifyuser_node()).
 *
 * @param string $location name_panel of the panel row
 * @param int    $id_node
 * @param array  $data
 * @return array|null
 */
function zagros_modify_node($location, $id_node, array $data)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return null;
    }
    $current = json_decode(zagros_get_node($location, $id_node)['body'] ?? '', true);
    if (isset($current['api_port'])) {
        $data += ['api_port' => $current['api_port']];
    }
    $token = zagros_token_panel($panel['code_panel']);
    if (!isset($token['access_token'])) {
        return null;
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $panel['url_panel'] . '/api/node/' . $id_node);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token['access_token'],
        'Content-Type: application/json'
    ));
    $result = curl_exec($ch);
    return json_decode($result, true);
}

/**
 * POST /api/node/{id}/reconnect — CurlRequest response array.
 *
 * @param string $location name_panel of the panel row
 * @param int    $id_node
 * @return array
 */
function zagros_reconnect_node($location, $id_node)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'POST', '/api/node/' . $id_node . '/reconnect');
}

/**
 * DELETE /api/node/{id} — CurlRequest response array.
 *
 * @param string $location name_panel of the panel row
 * @param int    $nodeid
 * @return array
 */
function zagros_remove_node($location, $nodeid)
{
    $panel = zagros_panel_row($location);
    if (isset($panel['error'])) {
        return $panel;
    }
    return zagros_http($panel, 'DELETE', '/api/node/' . $nodeid);
}
