<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../request.php';
ini_set('error_log', 'error_log');

function get_clinets($username, $panel)
{
    $url = $panel['url_panel'] . "/panel/api/clients/get/" . rawurlencode($username);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->get();
    return $response;
}
function xui_existing_inbound_ids($panel)
{
    $req = new CurlRequest(rtrim($panel['url_panel'], '/') . '/panel/api/inbounds/list');
    $req->setHeaders(array('Accept: application/json', 'Content-Type: application/json'));
    $req->setBearerToken($panel['password_panel']);
    $res = $req->get();
    if (!empty($res['error']) || ($res['status'] ?? 0) != 200) {
        return null;
    }
    $json = json_decode((string) ($res['body'] ?? ''), true);
    if (!is_array($json) || empty($json['success']) || !is_array($json['obj'] ?? null)) {
        return null;
    }
    $ids = array();
    foreach ($json['obj'] as $inbound) {
        if (isset($inbound['id'])) {
            $ids[] = intval($inbound['id']);
        }
    }
    return $ids;
}
function xui_notify_missing_inbounds($panel, array $missing)
{
    try {
        $group = config_get('setting', 'Channel_Report', '');
        if (!$group) {
            return;
        }
        $file = __DIR__ . '/../../storage/missing_inbounds.json';
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return;
        }
        try {
            $seen = json_decode((string) stream_get_contents($fh), true) ?: array();
            $today = date('Y-m-d');
            $fresh = array();
            foreach ($missing as $id) {
                if (($seen[$panel['name_panel'] . '#' . $id] ?? '') !== $today) {
                    $fresh[] = $id;
                }
            }
            if (!$fresh) {
                return;
            }
            $textbotlang = languagechange();
            $res = telegram('sendmessage', array(
                'chat_id' => $group,
                'message_thread_id' => config_get('topic', 'errorreport'),
                'text' => sprintf($textbotlang['Admin']['reportgroup']['xuiMissingInbound'], htmlspecialchars((string) $panel['name_panel']), implode(', ', $fresh)),
                'parse_mode' => 'HTML',
            ));
            if (is_array($res) && !empty($res['ok'])) {
                foreach ($fresh as $id) {
                    $seen[$panel['name_panel'] . '#' . $id] = $today;
                }
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, json_encode($seen));
                fflush($fh);
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    } catch (Throwable $e) {
        error_log('xui missing inbound notice failed: ' . $e->getMessage());
    }
}
function addClient($panel, $usernameac, $Expire, $subId, $Total, $inboundid, $name_product, $note = "", $limitIp = 0)
{
    if ($name_product == "usertest") {
        if ($panel['on_hold_test'] == "1") {
            if ($Expire == 0) {
                $timeservice = 0;
            } else {
                $timelast = $Expire - time();
                $timeservice = -intval(($timelast / 86400) * 86400000);
            }
        } else {
            $timeservice = $Expire * 1000;
        }
    } else {
        if ($panel['conecton'] == "onconecton") {
            if ($Expire == 0) {
                $timeservice = 0;
            } else {
                $timelast = $Expire - time();
                $timeservice = -intval(($timelast / 86400) * 86400000);
            }
        } else {
            $timeservice = $Expire * 1000;
        }
    }
    $data = [
        "email" => $usernameac,
        "totalGB" => $Total,
        "expiryTime" => $timeservice,
        "tgId" => 0,
        "comment" => $note,
        "enable" => true,
        "subId" => $subId
    ];
    if (intval($limitIp) > 0) {
        $data["limitIp"] = intval($limitIp);
    }
    $inboundIds = json_decode($inboundid, true);
    $url = $panel['url_panel'] . '/panel/api/clients/add';
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $send = function ($ids) use ($url, $headers, $panel, $data) {
        $req = new CurlRequest($url);
        $req->setHeaders($headers);
        $req->setBearerToken($panel['password_panel']);
        return $req->post(json_encode(array("inboundIds" => $ids, 'client' => $data), true));
    };
    $response = $send($inboundIds);
    $body = json_decode((string) ($response['body'] ?? ''), true);
    $failed = !empty($response['error']) || ($response['status'] ?? 0) != 200 || !is_array($body) || empty($body['success']);
    if ($failed && is_array($inboundIds) && $inboundIds) {
        $alive = xui_existing_inbound_ids($panel);
        if ($alive !== null) {
            $kept = array();
            $missing = array();
            foreach ($inboundIds as $id) {
                if (in_array(intval($id), $alive, true)) {
                    $kept[] = $id;
                } else {
                    $missing[] = $id;
                }
            }
            if ($missing) {
                error_log("x-ui {$panel['name_panel']}: missing inbounds " . implode(',', $missing));
                xui_notify_missing_inbounds($panel, $missing);
                if ($kept) {
                    $response = $send($kept);
                }
            }
        }
    }
    return $response;
}
function updateClient($panel, $uuid, array $config)
{

    $configpanel = json_encode($config, true);
    $url = $panel['url_panel'] . '/panel/api/clients/update/' . $uuid;
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post($configpanel);
    return $response;
}
function ResetUserDataUsagex_uisin($usernamepanel, $panel)
{
    $url = $panel['url_panel'] . "/panel/api/clients/resetTraffic/" . $usernamepanel;
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post(array());
    return $response;
}
function removeClient($panel, $username)
{
    $url = $panel['url_panel'] . "/panel/api/clients/del/" . rawurlencode($username);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post(array());
    return $response;
}
function status_server_xui($panel)
{
    $url = $panel['url_panel'] . "/panel/api/server/status";
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->get();
    return $response;
}
function attach_service($panel, $username, $configpanel)
{
    $url = $panel['url_panel'] . "/panel/api/clients/" . rawurlencode($username) . "/attach";
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post($configpanel);
    return $response;
}

function used_data_3xui($panel, $username)
{
    $url = $panel['url_panel'] . "/panel/api/clients/traffic/" . rawurlencode($username);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->get();
    return $response;
}
